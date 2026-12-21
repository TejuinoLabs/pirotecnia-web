<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

final class PosContinuityService
{
    private function authorize(User $user): void
    {
        $access = app(PosAccess::class);
        abort_unless($access->internal($user) && ($access->allows($user, 'sales.record_own') || $access->allows($user, 'sales.view_own')), 403);
    }

    public function session(Request $request): array
    {
        $this->authorize($request->user());

        return ['access_revision' => app(\App\Services\Authorization\AuthorizationService::class)->contract($request->user())['revision'], 'user_id' => $request->user()->id, 'csrf_token' => $request->hasSession() ? $request->session()->token() : null, 'backend_version' => config('pos.continuity.version'), 'context' => app(\App\Services\Authorization\NavigationContext::class)->key($request->user()) ?? 'global'];
    }

    public function bootstrap(Request $request): array
    {
        $this->authorize($request->user());
        $device = Validator::make(['device' => $request->header('X-POS-Device')], ['device' => 'required|uuid'])->validate()['device'];
        if (! Schema::hasTable('pos_account_devices')) {
            return ['available' => false, 'reason' => 'Activa la migración de recuperación local. El carrito sigue en esta pestaña.'];
        }

        return app(InventoryTransaction::class)->run(function () use ($request, $device) {
            $record = $this->deviceRecord($request->user(), $device);

            return ['available' => true, 'user_id' => $request->user()->id, 'vault_key' => Crypt::decryptString($record->vault_key), 'namespace' => hash('sha256', config('app.url').'|'.config('app.name')), 'backend_version' => config('pos.continuity.version')];
        });
    }

    /** Called inside InventoryTransaction by both legacy recovery and open-account bootstrap. */
    public function deviceRecord(User $actor, string $device): object
    {
        $query = fn () => DB::table('pos_account_devices')->where('user_id', $actor->id)->where('device_id', $device);
        $record = $query()->first();
        if (! $record) {
            Data::insert('pos_account_devices', ['user_id' => $actor->id, 'device_id' => $device, 'vault_key' => Crypt::encryptString(base64_encode(random_bytes(32)))]);
            $record = $query()->first();
        }

        return $record;
    }

    public function result(Request $r, string $uuid): array
    {
        $this->authorize($r->user());
        $v = Validator::make($r->all(), ['location_id' => 'required|integer'])->validate();
        $location = (int) $v['location_id'];
        abort_unless(app(PosAccess::class)->at($r->user(), 'sales.view_own', $location) || app(PosAccess::class)->at($r->user(), 'sales.view', $location), 403);
        $rows = DB::table('inventory_idempotency_keys')->where('user_id', $r->user()->id)->where('key', $uuid)->get();
        foreach ($rows as $row) {
            $result = Data::json($row->response);
            $allowed = false;
            if ($row->operation === 'cashier:sale' && isset($result['sale']['id'])) {
                $allowed = (int) DB::table('sales')->where('id', $result['sale']['id'])->value('warehouse_location_id') === $location;
            }
            if (str_starts_with($row->operation, 'hybrid:') && isset($result['operation_id'])) {
                $branch = DB::table('commercial_operations as o')->join('commercial_accounts as a', 'a.id', '=', 'o.account_id')->where('o.id', $result['operation_id'])->value('a.pos_location_id');
                $allowed = (int) $branch === $location && app(PosAccess::class)->at($r->user(), 'consignments.view', $location);
            }
            if ($allowed) {
                return ['state' => 'CONFIRMED', 'result' => $result];
            }
        }

        // A missing response is UNKNOWN, never proof that a financial mutation was not received.
        return ['state' => 'UNKNOWN'];
    }

    public function incident(Request $r): array
    {
        $this->authorize($r->user());
        $v = Validator::make($r->all(), [
            'incident_id' => 'required|regex:/^POS-[A-F0-9]{8,16}$/D', 'correlation_id' => 'nullable|uuid', 'device' => 'required|uuid',
            'events' => 'required|array|max:30', 'events.*.at' => 'required|integer|min:0', 'events.*.action' => 'required|regex:/^[a-z_]{1,50}$/D',
            'events.*.account' => 'nullable|uuid', 'events.*.operationId' => 'nullable|uuid', 'events.*.endpoint' => 'nullable|regex:#^/[a-zA-Z0-9/_{}.-]{0,180}$#D', 'events.*.method' => 'nullable|in:GET,POST,PUT,PATCH,DELETE',
            'events.*.status' => 'nullable|integer|min:0|max:599', 'events.*.kind' => 'nullable|regex:/^[A-Z_]{1,40}$/D', 'events.*.confirmation' => 'nullable|in:confirmed,rejected,unknown,not_sent',
            'events.*.durationMs' => 'nullable|numeric|min:0|max:600000', 'events.*.online' => 'nullable|boolean', 'events.*.visible' => 'nullable|boolean', 'events.*.items' => 'nullable|integer|min:0|max:1000000',
            'events.*.pending' => 'nullable|integer|min:0|max:1000', 'events.*.attempt' => 'nullable|integer|min:0|max:100', 'events.*.sinceSync' => 'nullable|integer|min:0|max:2592000000',
            'events.*.locks' => 'nullable|array', 'events.*.frontend' => 'nullable|string|max:40', 'events.*.correlationId' => 'nullable|uuid',
        ])->validate();
        // Never log arbitrary keys accepted alongside nested arrays, messages, payloads, tokens, or URLs with queries.
        $allowed = ['at', 'action', 'account', 'operationId', 'endpoint', 'method', 'status', 'kind', 'confirmation', 'durationMs', 'online', 'visible', 'items', 'pending', 'attempt', 'sinceSync', 'frontend', 'correlationId'];
        $events = array_map(function ($event) use ($allowed) {
            $safe = array_intersect_key($event, array_flip($allowed));
            $safe['locks'] = [];
            foreach (['busy', 'priceSaving', 'priceDraft', 'draftSaving', 'draftReady', 'draftClosed', 'recoveryRequired', 'accountLoading', 'catalogLoading', 'customerRequest', 'promotionApplying'] as $key) {
                if (isset($event['locks'][$key])) {
                    $safe['locks'][$key] = (bool) $event['locks'][$key];
                }
            }

            return $safe;
        }, $v['events']);
        Log::channel('pos_incidents')->warning('pos_client_incident', ['incident_id' => $v['incident_id'], 'correlation_id' => $v['correlation_id'] ?? null, 'user_id' => $r->user()->id, 'device' => substr(hash('sha256', $v['device']), 0, 20), 'backend' => config('pos.continuity.version'), 'events' => $events]);

        return ['incident_id' => $v['incident_id']];
    }
}
