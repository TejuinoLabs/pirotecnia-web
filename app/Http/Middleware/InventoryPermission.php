<?php

namespace App\Http\Middleware;

use App\Services\Inventory\InventoryAccess;
use Closure;
use Illuminate\Http\Request;

class InventoryPermission
{
    public function handle(Request $request, Closure $next, string $permission)
    {
        if ($permission === 'events.preparation.view' && $request->route()->getActionMethod() === 'preparations') {
            abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($request->user(), $permission), 403);
        } else {
            app(InventoryAccess::class)->authorize($request->user(), $permission);
        }

        $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
        $params = $request->route()->parameters();
        if (isset($params['event'])) {
            $scope->event($request->user(), (int) $params['event']);
        }
        foreach (['picking' => ['event_pickings', 'warehouse_location_id'], 'dispatch' => ['event_dispatches', 'warehouse_location_id'], 'return' => ['event_returns', 'warehouse_location_id'], 'allocation' => ['requirement_allocations', 'warehouse_location_id'], 'purchase' => ['purchases', 'destination_location_id']] as $param => [$table,$field]) {
            if (isset($params[$param])) {
                $location = \Illuminate\Support\Facades\DB::table($table)->where('id', $params[$param])->value($field);
                if ($location) {
                    $scope->assert($request->user(), (int) $location);
                }
            }
        }
        if (isset($params['location'])) {
            $scope->assert($request->user(), (int) $params['location']);
        }

        return $next($request);
    }
}
