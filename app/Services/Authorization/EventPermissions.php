<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Event-level faculties; legacy manage remains compatible only before scoped activation. */
class EventPermissions
{
    public const FIELDS = [
        'event_date' => 'events.reschedule', 'event_address' => 'events.contract.update',
        'client_name' => 'events.contract.update', 'phone' => 'events.contract.update', 'client_address' => 'events.contract.update',
        'event_type_id' => 'events.contract.update', 'contract_description' => 'events.contract.update', 'notes' => 'events.contract.update',
        'package_id' => 'events.package.update', 'package_quantity' => 'events.package.update',
        'advance' => 'events.advance.record', 'price' => 'events.prices.update', 'discount' => 'events.prices.update', 'travel_expenses' => 'events.prices.update',
    ];

    public const ACTIONS = ['events.contract.view', 'events.cancel.request', 'events.cancel.approve', 'events.profit.view', 'events.after_preparation.approve', 'events.supervise'];

    public function allows(User $actor, string $permission, int $event): bool
    {
        $auth = app(AuthorizationService::class);
        if (! $auth->scoped($actor)) {
            return $auth->allows($actor, 'events.manage') && (! in_array($permission, ['events.advance.record', 'events.profit.view']) || $auth->allows($actor, 'events.financial.manage'));
        }

        return app(EventAccess::class)->allows($actor, $permission, $event);
    }

    public function fields(User $actor, int $event, array $payload): void
    {
        $row = DB::table('events')->find($event);
        abort_unless($row, 404);
        foreach (self::FIELDS as $field => $permission) {
            if (! array_key_exists($field, $payload)) {
                continue;
            }
            if (app(AuthorizationService::class)->scoped($actor)) {
                abort_unless($this->allows($actor, $permission, $event), 403, 'Falta la facultad '.$permission.' para este evento.');
            }
            $old = $field === 'package_quantity' ? DB::table('event_package')->where('event_id', $event)->where('package_id', $row->package_id)->value('quantity') ?? 1 : $row->$field;
            $value = $payload[$field];
            if ($field === 'event_date') {
                $old = $old ? \Carbon\CarbonImmutable::parse($old)->format('Y-m-d H:i:s') : null;
                $value = $value ? \Carbon\CarbonImmutable::parse($value)->format('Y-m-d H:i:s') : null;
            }
            if ((string) $old === (string) $value || (is_numeric($old) && is_numeric($value) && (float) $old === (float) $value)) {
                continue;
            }
            abort_unless($this->allows($actor, $permission, $event), 403, 'Falta la facultad '.$permission.' para este evento.');
        }
    }

    public function prepared(int $event): bool
    {
        return DB::table('event_preparations')->where('event_id', $event)->whereNotNull('sealed_revision')->exists()
            || DB::table('events')->where('id', $event)->whereIn('logistics_status', ['ready', 'dispatched', 'in_operation', 'awaiting_return', 'closed'])->exists();
    }
}
