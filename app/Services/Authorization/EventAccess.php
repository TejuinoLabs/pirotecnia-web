<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Resource-derived access shared by the existing event/warehouse services and transports. */
class EventAccess
{
    public function handles(string $permission): bool
    {
        return str_starts_with($permission, 'events.') || str_starts_with($permission, 'mobile.') || str_starts_with($permission, 'inventory.');
    }

    public function any(User $actor, string $permission): bool
    {
        $auth = app(AuthorizationService::class);
        if ($auth->allows($actor, $permission)) {
            return true;
        }
        if (! $auth->scoped($actor) || ! DB::table('users')->where('id', $actor->id)->where('status', 'active')->exists()) {
            return false;
        }
        foreach (app(AssignmentResolver::class)->assignments($actor) as $entry) {
            $grant = $entry['assignment'];
            if (in_array($permission, $auth->filterPermissions($actor, $entry['permissions']), true)
                && (new AccessContext($grant->scope_type, $grant->scope_id ? (int) $grant->scope_id : null))->coveredBy($grant)) {
                return true;
            }
        }

        return false;
    }

    public function allows(User $actor, string $permission, int $event, array $limits = []): bool
    {
        $row = DB::table('events')->find($event);
        if (! $row || $actor->status !== 'active') {
            return false;
        }
        $selected = app(NavigationContext::class)->key($actor);
        if (str_starts_with($selected ?? '', 'event:') && (int) substr($selected, 6) !== $event) {
            return false;
        }
        if (str_starts_with($selected ?? '', 'warehouse:')) {
            $warehouse = $row->inventory_location_id ?? DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');
            if ((int) $warehouse !== (int) substr($selected, 10)) {
                return false;
            }
        }
        if (in_array($selected, ['personal'], true) || str_starts_with($selected ?? '', 'commercial_account:')) {
            return false;
        }
        $auth = app(AuthorizationService::class);
        if (! $auth->scoped($actor)) {
            return $auth->allows($actor, $permission);
        }
        $location = $row->inventory_location_id ?? DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');

        return $auth->allows($actor, $permission, new AccessContext('event', $event, $limits))
            || ($location && $auth->allows($actor, $permission, new AccessContext('warehouse', (int) $location, $limits)));
    }

    public function authorize(User $actor, string $permission, int $event, array $limits = []): void
    {
        abort_unless($this->allows($actor, $permission, $event, $limits), 403, 'No tienes esa facultad en este evento.');
    }

    public function filter(User $actor, $query, string $permission, string $id = 'events.id', string $location = 'events.inventory_location_id')
    {
        $selected = app(NavigationContext::class)->key($actor);
        if (str_starts_with($selected ?? '', 'event:')) {
            $query->where($id, (int) substr($selected, 6));
        }
        if (str_starts_with($selected ?? '', 'warehouse:')) {
            $warehouse = (int) substr($selected, 10);
            $default = (int) DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');
            $query->where(fn ($q) => $q->where($location, $warehouse)->when($warehouse === $default, fn ($q) => $q->orWhereNull($location)));
        }
        if ($selected === 'personal' || str_starts_with($selected ?? '', 'commercial_account:')) {
            return $query->whereRaw('1 = 0');
        }
        $auth = app(AuthorizationService::class);
        if (! $auth->scoped($actor)) {
            return $auth->allows($actor, $permission) ? $query : $query->whereRaw('1 = 0');
        }
        if ($auth->allows($actor, $permission)) {
            return $query;
        }
        if (! DB::table('users')->where('id', $actor->id)->where('status', 'active')->exists()) {
            return $query->whereRaw('1 = 0');
        }
        $events = [];
        $locations = [];
        foreach (app(AssignmentResolver::class)->assignments($actor) as $entry) {
            $grant = $entry['assignment'];
            if (! in_array($permission, $auth->filterPermissions($actor, $entry['permissions']), true)
                || ! (new AccessContext($grant->scope_type, $grant->scope_id ? (int) $grant->scope_id : null))->coveredBy($grant)) {
                continue;
            }
            if ($grant->scope_type === 'event') {
                $events[] = (int) $grant->scope_id;
            }
            if ($grant->scope_type === 'warehouse') {
                $locations[] = (int) $grant->scope_id;
            }
        }
        $default = (int) DB::table('inventory_locations')->where('type', 'warehouse')->where('active', true)->min('id');

        return $query->where(fn ($q) => $q->whereIn($id, $events)->orWhereIn($location, $locations)->when(in_array($default, $locations, true), fn ($q) => $q->orWhereNull($location)));
    }

    public function ids(User $actor, string $permission)
    {
        return $this->filter($actor, DB::table('events'), $permission)->select('events.id');
    }

    public function departure(User $actor, string $permission, int $departure): bool
    {
        $events = DB::table('event_departure_events')->where('departure_id', $departure)->pluck('event_id');

        return $events->isNotEmpty() && $events->every(fn ($id) => $this->allows($actor, $permission, (int) $id));
    }

    public function items(User $actor, string $permission, array $items): bool
    {
        $items = array_values(array_unique(array_map('intval', $items)));
        $rows = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->whereIn('i.id', $items)->get(['i.id', 'd.event_id']);

        return count($items) > 0 && $rows->count() === count($items) && $rows->every(fn ($row) => $this->allows($actor, $permission, (int) $row->event_id));
    }

    public function group(User $actor, string $permission, string $kind, int $id): bool
    {
        [$table,$fk] = $kind === 'collection' ? ['event_collection_items', 'collection_id'] : ['event_custody_transfer_items', 'transfer_id'];

        return $this->items($actor, $permission, DB::table($table)->where($fk, $id)->pluck('dispatch_item_id')->all());
    }

    public function filterGroup(User $actor, $query, string $kind, string $parent, string $permission): void
    {
        [$table,$fk] = $kind === 'collection' ? ['event_collection_items', 'collection_id'] : ['event_custody_transfer_items', 'transfer_id'];
        $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from($table.' as scoped_item')->join('event_dispatch_items as scoped_di', 'scoped_di.id', '=', 'scoped_item.dispatch_item_id')->join('event_dispatches as scoped_d', 'scoped_d.id', '=', 'scoped_di.event_dispatch_id')->whereColumn('scoped_item.'.$fk, $parent)->whereNotIn('scoped_d.event_id', $this->ids($actor, $permission)));
    }

    /** IDs from actual route records, never the selected navigation header as a grant. */
    public function requestEvents(): array
    {
        $request = request();
        $route = $request->route();
        if (! $route) {
            return [];
        }
        $params = $route->parameters();
        $ids = [];
        if (isset($params['event'])) {
            $ids[] = (int) $params['event'];
        }
        $class = class_basename($route->getControllerClass() ?? '');
        if (isset($params['id']) && in_array($class, ['EventController', 'AdminIntegrationController'])) {
            $ids[] = (int) $params['id'];
        }
        foreach (['requirement' => ['event_requirements', 'event_id'], 'picking' => ['event_pickings', 'event_id'], 'dispatch' => ['event_dispatches', 'event_id'], 'return' => ['event_returns', 'event_id'], 'protocol' => ['mobile_event_protocols', 'event_id'], 'incident' => ['mobile_incidents', 'event_id']] as $param => [$table,$column]) {
            if (isset($params[$param])) {
                $id = DB::table($table)->where('id', $params[$param])->value($column);
                if ($id) {
                    $ids[] = (int) $id;
                }
            }
        }
        if (in_array($class, ['EventOperationIncidentController', 'EventOperationControlController', 'EventCustodyController', 'EventEquipmentController', 'EventOperationDocumentController', 'EventDepartureController']) && is_numeric($request->input('departure_id'))) {
            $params['departure'] = (int) $request->input('departure_id');
        }
        foreach (['handoff' => ['event_departure_handoffs', 'departure_id']] as $param => [$table,$column]) {
            if (isset($params[$param])) {
                $params['departure'] = DB::table($table)->where('id', $params[$param])->value($column);
            }
        }
        if (isset($params['allocation'])) {
            $event = DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->where('a.id', $params['allocation'])->value('r.event_id');
            if ($event) {
                $ids[] = (int) $event;
            }
        }
        if (isset($params['departure'])) {
            $ids = [...$ids, ...DB::table('event_departure_events')->where('departure_id', $params['departure'])->pluck('event_id')->all()];
        }
        if ($class === 'EventDepartureController' && $request->isMethod('POST') && is_array($request->input('event_ids'))) {
            foreach ($request->input('event_ids') as $id) {
                if (is_numeric($id)) {
                    $ids[] = (int) $id;
                }
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function inferred(User $actor, string $permission): bool
    {
        if (! $this->handles($permission) || ! app(AuthorizationService::class)->scoped($actor)) {
            return false;
        }
        $ids = $this->requestEvents();
        if ($ids) {
            foreach ($ids as $id) {
                if (! $this->allows($actor, $permission, $id)) {
                    return false;
                }
            }

            return true;
        }
        $locations = [];
        foreach (['location_id', 'warehouse_location_id', 'from_location_id', 'to_location_id', 'source_location_id', 'destination_location_id'] as $field) {
            if (is_numeric(request()->input($field))) {
                $locations[] = (int) request()->input($field);
            }
        }
        foreach (['location', 'asset'] as $param) {
            $id = request()->route($param);
            if ($id) {
                $locations[] = $param === 'asset' ? (int) DB::table('inventory_assets')->where('id', $id)->value('location_id') : (int) $id;
            }
        }
        if ($locations) {
            foreach (array_unique($locations) as $id) {
                if ($id < 1 || ! app(AuthorizationService::class)->allows($actor, $permission, new AccessContext('warehouse', $id))) {
                    return false;
                }
            }

            return true;
        }

        // Collection/read boundaries must filter each actual resource. Writes need a resource.
        return false;
    }
}
