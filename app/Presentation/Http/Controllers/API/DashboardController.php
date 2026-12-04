<?php 

namespace App\Presentation\Http\Controllers\API;

use App\Application\Employees\Dashboard\UseCases\DashboardUseCase;
use App\Application\Employees\Dashboard\UseCases\EventDetailUseCase;
use App\Http\Controllers\Controller;
use App\Presentation\Http\Resources\DashboardResource;

class DashboardController extends Controller {

    public function dashboard(DashboardUseCase $dashboardUseCase) {
        
        $resource = DashboardResource::collection($dashboardUseCase());

        if(!app(\App\Services\Inventory\InventoryAccess::class)->allows(auth()->user(),'events.view')) return response()->json(['data'=>app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->operational($resource->resolve(request()))]);
        return $resource;
    }
}