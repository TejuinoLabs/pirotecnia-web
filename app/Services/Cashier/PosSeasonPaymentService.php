<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Commercial\CommercialAccess;
use App\Services\Commercial\OperationService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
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
            return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'pos:season-payment', $data, function () use ($actor, $data, $intent) {
                $season = Data::get('commercial_seasons', $data['season_id'], true);
                app(CommercialAccess::class)->authorize($actor, $season->account_id, 'finance');
                $ops = app(OperationService::class);
                $draft = $ops->create($season->account_id, $actor, ['request_id' => $data['request_id'], 'season_id' => $season->id, 'text' => 'Abono de temporada desde POS']);
                $saved = $ops->save($season->account_id, $draft['id'], $actor, $draft['version'], ['type' => 'payment', 'date' => $data['date'], 'currency' => 'MXN', 'amount' => $data['amount'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'cash_received_cents' => $data['cash_received_cents'] ?? null, 'transfer_received_cents' => $data['transfer_received_cents'] ?? null, 'document_reviewed' => false, 'items' => []]);
                $pending = $ops->submit($season->account_id, $draft['id'], $actor, $saved['version']);

                $result = $ops->confirm($season->account_id, $draft['id'], $actor, $pending['version']);
                Data::update('pos_season_payment_requests', $intent, ['status' => 'confirmed', 'receipt' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR))]);

                return $result;
            });
        } catch (\App\Services\Inventory\InventoryException|\Illuminate\Validation\ValidationException $e) {
            Data::update('pos_season_payment_requests', $intent, ['status' => 'rejected']);
            throw $e;
        }
    }
}
