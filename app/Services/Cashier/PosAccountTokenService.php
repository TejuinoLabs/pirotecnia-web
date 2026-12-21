<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Products\ProductLabelCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PosAccountTokenService
{
    public function __construct(private PosAccountService $accounts, private PosAccountAccess $access) {}

    private function enabled(): void
    {
        abort_unless(config('pos.accounts.tokens_enabled') && $this->accounts->available(), 404);
    }

    private function manage(User $actor, int $location): void
    {
        $this->enabled();
        abort_unless($this->access->at($actor, 'tokens', $location), 403);
    }

    public function listing(User $actor, array $input): array
    {
        $v = Validator::make($input, ['location_id' => 'required|integer', 'from' => 'nullable|integer|min:1', 'to' => 'nullable|integer|min:1', 'page' => 'nullable|integer|min:1'])->validate();
        $this->manage($actor, $v['location_id']);
        $q = DB::table('pos_account_tokens')->where('location_id', $v['location_id']);
        if (! empty($v['from'])) {
            $q->where('number', '>=', $v['from']);
        }
        if (! empty($v['to'])) {
            $q->where('number', '<=', $v['to']);
        }

        return $q->orderBy('number')->paginate(100, ['id', 'number', 'enabled', 'current_draft_id', 'code'])->toArray();
    }

    public function generate(User $actor, array $input): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'location_id' => 'required|integer|exists:inventory_locations,id', 'from' => 'required|integer|min:1|max:999999', 'to' => 'required|integer|gte:from|max:999999'])->validate();
        $this->manage($actor, $v['location_id']);
        Data::assert($v['to'] - $v['from'] < 200, 'Genera hasta 200 fichas por lote; puedes crear más lotes.');

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'pos-tokens:generate', $v, function () use ($actor, $v) {
            for ($n = $v['from']; $n <= $v['to']; $n++) {
                $exists = DB::table('pos_account_tokens')->where('location_id', $v['location_id'])->where('number', $n)->exists();
                if (! $exists) {
                    Data::insert('pos_account_tokens', ['location_id' => $v['location_id'], 'number' => $n, 'code' => Str::random(48)]);
                }
            }
            app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'pos_tokens_generated', 'inventory_location', $v['location_id'], ['from' => $v['from'], 'to' => $v['to']]);

            return $this->listing($actor, $v);
        });
    }

    public function scan(User $actor, string $code): array
    {
        $this->enabled();
        abort_unless(preg_match('/^PSR-POS-TOKEN:([A-Za-z0-9]{48})$/D', $code, $m), 422, 'La ficha no es válida.');
        $t = DB::table('pos_account_tokens')->where('code', $m[1])->first();
        abort_unless($t, 404);
        abort_unless($this->access->at($actor, 'create', $t->location_id) || $this->access->at($actor, 'view_own', $t->location_id), 404);
        Data::assert($t->enabled, 'Esta ficha está deshabilitada.');
        $uuid = null;
        if ($t->current_draft_id) {
            $d = DB::table('pos_drafts')->where('id', $t->current_draft_id)->first();
            $this->access->authorize($actor, $d);
            $uuid = $d->uuid;
        }

        return ['id' => $t->id, 'number' => $t->number, 'location_id' => $t->location_id, 'uuid' => $uuid, 'state' => $uuid ? 'assigned' : 'available'];
    }

    public function change(User $actor, int $id, array $input): array
    {
        $this->enabled();
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'action' => 'required|in:assign,release,enable,disable', 'uuid' => 'nullable|uuid', 'revision' => 'nullable|integer|min:0', 'reason' => 'nullable|string|max:1000'])->validate();

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'pos-token:'.$id, $v, function () use ($actor, $id, $v) {
            $t = DB::table('pos_account_tokens')->where('id', $id)->lockForUpdate()->first();
            abort_unless($t, 404);
            if (in_array($v['action'], ['enable', 'disable'], true)) {
                $this->manage($actor, $t->location_id);
                Data::assert(! $t->current_draft_id, 'Libera la ficha antes de deshabilitarla.');
                DB::table('pos_account_tokens')->where('id', $id)->update(['enabled' => $v['action'] === 'enable', 'updated_at' => now()]);
                app(\App\Services\Inventory\AuditService::class)->record($actor->id, 'pos_token_'.$v['action'], 'pos_account_token', $id, ['reason' => $v['reason'] ?? null]);

                return ['id' => $id];
            }
            $d = $this->accounts->get($actor, $v['uuid'] ?? '', 'edit', true);
            $this->accounts->assertRevision($d, $v['revision'] ?? -1);
            Data::assert(! PosAccountState::of($d)->terminal() && $d->status !== 'payment_pending', 'La cuenta no admite cambios de ficha.');
            Data::assert((int) $d->location_id === (int) $t->location_id, 'La ficha corresponde a otra sucursal.');
            if ($v['action'] === 'release') {
                Data::assert((int) $t->current_draft_id === (int) $d->id, 'La ficha ya no pertenece a esta cuenta.');
                Data::assert(mb_strlen(trim($v['reason'] ?? '')) >= 5, 'Indica el motivo de liberar la ficha.');
                DB::table('pos_account_tokens')->where('id', $id)->update(['current_draft_id' => null, 'updated_at' => now()]);
                DB::table('pos_account_token_assignments')->where('token_id', $id)->whereNull('released_at')->update(['released_at' => now()]);
            } else {
                Data::assert($t->enabled, 'La ficha está deshabilitada.');
                Data::assert(! $t->current_draft_id, 'Esta ficha ya está asignada. Vuelve a escanearla.');
                Data::assert(! DB::table('pos_account_tokens')->where('current_draft_id', $d->id)->exists(), 'La cuenta ya tiene una ficha. Libérala antes de cambiarla.');
                DB::table('pos_account_tokens')->where('id', $id)->update(['current_draft_id' => $d->id, 'updated_at' => now()]);
                DB::table('pos_account_token_assignments')->insert(['token_id' => $id, 'draft_id' => $d->id, 'actor_id' => $actor->id, 'device_id' => $this->accounts->device(), 'assigned_at' => now()]);
            }
            Data::update('pos_drafts', $d->id, ['revision' => $d->revision + 1, 'last_activity_at' => now()]);
            $this->accounts->audit($actor, $d, 'token_'.$v['action'], ['token_id' => $id, 'reason' => $v['reason'] ?? null]);

            return $this->accounts->detail($actor, $d->uuid);
        });
    }

    public function pdf(User $actor, array $input)
    {
        $v = Validator::make($input, ['location_id' => 'required|integer', 'from' => 'required|integer|min:1', 'to' => 'required|integer|gte:from'])->validate();
        $this->manage($actor, $v['location_id']);
        Data::assert($v['to'] - $v['from'] < 200, 'Imprime hasta 200 fichas por lote.');
        $tokens = DB::table('pos_account_tokens')->where('location_id', $v['location_id'])->whereBetween('number', [$v['from'], $v['to']])->orderBy('number')->get()->map(function ($t) {
            $g = app(ProductLabelCode::class)->geometry('PSR-POS-TOKEN:'.$t->code, 'qr');
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$g['width'].' '.$g['width'].'"><rect width="100%" height="100%" fill="white"/>';
            foreach ($g['modules'] as $m) {
                $svg .= '<rect x="'.$m['x'].'" y="'.$m['y'].'" width="1" height="1" fill="black"/>';
            }

            return ['number' => $t->number, 'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg.'</svg>')];
        });

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.pos-account-tokens', ['tokens' => $tokens, 'location' => DB::table('inventory_locations')->where('id', $v['location_id'])->value('name')])->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->download('Fichas-POS.pdf')->withHeaders(['Cache-Control' => 'private, no-store']);
    }
}
