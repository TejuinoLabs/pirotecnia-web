<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Commercial\CommercialAccess;
use App\Services\Commercial\OperationService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Validator;

class PosSeasonPaymentService
{
    public function current(User $actor): ?array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $row = \Illuminate\Support\Facades\DB::table('pos_season_payment_requests')->where('owner_id', $actor->id)->whereIn('status', ['pending', 'confirmed'])->latest('id')->first();
        if (! $row) {
            return null;
        }
        $body = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->body), true, flags: JSON_THROW_ON_ERROR);
        $season = Data::get('commercial_seasons', $body['season_id']);
        app(CommercialAccess::class)->authorize($actor, $season->account_id, 'finance');

        return ['status' => $row->status, 'body' => $body, 'receipt' => $row->receipt ? json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->receipt), true, flags: JSON_THROW_ON_ERROR) : null];
    }

    public function record(User $actor, array $input, bool $checkoutPayment = false): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'season_id' => ['required', 'integer', 'exists:commercial_seasons,id'], 'date' => ['required', 'date_format:Y-m-d'], 'amount' => ['required', 'string'], 'method' => ['required', $checkoutPayment ? 'in:cash,transfer,mixed' : 'in:cash,transfer'], 'cash_received_cents' => ['sometimes', 'integer', 'min:0'], 'transfer_received_cents' => ['sometimes', 'integer', 'min:0'], 'reference' => ['nullable', 'string', 'max:255']])->validate();

        if (app(PosAccess::class)->scoped($actor) && ! $checkoutPayment) return $this->recordForReview($actor, $data, $input);

        $season = Data::get('commercial_seasons', $data['season_id']);
        app(CommercialAccess::class)->authorize($actor, $season->account_id, 'finance');
        $intent = app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($actor, $data) {
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $old = \Illuminate\Support\Facades\DB::table('pos_season_payment_requests')->where('uuid', $data['request_id'])->lockForUpdate()->first();
            if ($old) {
                abort_unless($old->owner_id === $actor->id, 404);
                Data::assert($old->body_hash === $hash, 'La solicitud ya tiene otro abono.', 'IDEMPOTENCY_KEY_CONFLICT');

                return $old->id;
            }

            return Data::insert('pos_season_payment_requests', ['uuid' => $data['request_id'], 'owner_id' => $actor->id, 'body_hash' => $hash, 'body' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR))]);
        });
        try {
            return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'pos:season-payment', $data, function () use ($actor, $data, $intent, $checkoutPayment) {
                $season = Data::get('commercial_seasons', $data['season_id'], true);
                app(CommercialAccess::class)->authorize($actor, $season->account_id, 'finance');
                $ops = app(OperationService::class);
                $draft = $ops->create($season->account_id, $actor, ['request_id' => $data['request_id'], 'season_id' => $season->id, 'text' => 'Abono de temporada desde POS']);
                $saved = $ops->save($season->account_id, $draft['id'], $actor, $draft['version'], ['type' => 'payment', 'date' => $data['date'], 'currency' => 'MXN', 'amount' => $data['amount'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'cash_received_cents' => $data['cash_received_cents'] ?? null, 'transfer_received_cents' => $data['transfer_received_cents'] ?? null, 'document_reviewed' => false, 'items' => []]);
                $pending = $ops->submit($season->account_id, $draft['id'], $actor, $saved['version']);

                if ($checkoutPayment) {
                    $checkoutId = \Illuminate\Support\Facades\DB::table('pos_checkouts')->where('uuid', $data['request_id'])->where('owner_id', $actor->id)->value('id');
                    Data::update('commercial_operations', $draft['id'], ['pos_checkout_id' => $checkoutId]);
                }
                $result = $ops->confirm($season->account_id, $draft['id'], $actor, $pending['version']);
                Data::update('pos_season_payment_requests', $intent, ['status' => 'confirmed', 'receipt' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))]);

                return $result;
            });
        } catch (\App\Services\Inventory\InventoryException|\Illuminate\Validation\ValidationException $e) {
            Data::update('pos_season_payment_requests', $intent, ['status' => 'rejected']);
            throw $e;
        }
    }

    private function recordForReview(User $actor, array $data, array $input): array
    {
        $location = Validator::make($input, ['location_id' => 'required|integer|exists:inventory_locations,id'])->validate()['location_id'];
        abort_unless(app(PosAccess::class)->at($actor, 'sales.payment.record', $location), 403);
        $data['location_id'] = $location;
        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'pos:reported-payment', $data, function () use ($actor, $data, $location) {
            $season = Data::get('commercial_seasons', $data['season_id'], true);
            app(CommercialAccess::class)->authorize($actor, $season->account_id, 'finance');
            $ops = app(OperationService::class);
            $draft = $ops->create($season->account_id, $actor, ['request_id' => $data['request_id'], 'season_id' => $season->id, 'text' => 'Abono POS pendiente de revisión independiente']);
            $saved = $ops->save($season->account_id, $draft['id'], $actor, $draft['version'], ['type' => 'payment', 'date' => $data['date'], 'currency' => 'MXN', 'amount' => $data['amount'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'document_reviewed' => false, 'items' => []]);
            $pending = $ops->submit($season->account_id, $draft['id'], $actor, $saved['version']);
            $result = ['id' => $pending['id'], 'status' => 'pending_review', 'amount_cents' => \App\Services\Commercial\Fixed::parse($data['amount']), 'message' => 'Abono registrado; falta validación independiente. No es un comprobante de saldo liquidado.'];
            Data::insert('pos_season_payment_requests', ['uuid' => $data['request_id'], 'owner_id' => $actor->id, 'operation_id' => $pending['id'], 'body_hash' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), 'body' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), 'status' => 'pending', 'receipt' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))]);
            app(PosShiftService::class)->attach($actor, $location, 'payment', $pending['id'], ['amount_cents' => $result['amount_cents'], 'transfer_received_cents' => $data['method'] === 'transfer' ? $result['amount_cents'] : 0]);
            return $result;
        });
    }

    public function pending(User $actor): array
    {
        return \Illuminate\Support\Facades\DB::table('pos_season_payment_requests')->where('status', 'pending')->whereNotNull('operation_id')->where('owner_id', '!=', $actor->id)->orderBy('id')->limit(200)->get()->map(function ($row) use ($actor) {
            $body = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->body), true, flags: JSON_THROW_ON_ERROR);
            if (! app(PosAccess::class)->at($actor, 'sales.payment.approve', $body['location_id'])) return null;
            return ['operation_id' => $row->operation_id, 'location_id' => $body['location_id'], 'amount' => $body['amount'], 'date' => $body['date'], 'reported_by' => $row->owner_id];
        })->filter()->values()->all();
    }

    public function approve(User $actor, int $operation, array $input): array
    {
        $data = Validator::make($input, ['reason' => 'required|string|min:5|max:2000'])->validate();
        $row = \Illuminate\Support\Facades\DB::table('pos_season_payment_requests')->where('operation_id', $operation)->first(); abort_unless($row, 404);
        $body = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->body), true, flags: JSON_THROW_ON_ERROR);
        abort_if($row->owner_id === $actor->id, 403, 'No puedes validar tu propio abono.');
        abort_unless(app(PosAccess::class)->at($actor, 'sales.payment.approve', $body['location_id']), 403);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $operation, $row, $body, $data) {
            $season = Data::get('commercial_seasons', $body['season_id']);
            app(CommercialAccess::class)->account($actor, $season->account_id, true);
            $current = \Illuminate\Support\Facades\DB::table('pos_season_payment_requests')->where('id', $row->id)->lockForUpdate()->first();
            if ($current->status === 'confirmed') return json_decode(\Illuminate\Support\Facades\Crypt::decryptString($current->receipt), true, flags: JSON_THROW_ON_ERROR);
            $op = Data::get('commercial_operations', $operation, true);
            $version = (int) Data::get('inventory_capture_drafts', $op->capture_id, true)->version;
            $result = app(OperationService::class)->confirm($season->account_id, $operation, $actor, $version);
            Data::update('pos_season_payment_requests', $current->id, ['status' => 'confirmed', 'receipt' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))]);
            app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'pos_payment_approved', 'commercial_operation', $operation, ['reason' => $data['reason'], 'reported_by' => $row->owner_id, 'location_id' => $body['location_id']]);
            return $result;
        }, 3);
    }
}
