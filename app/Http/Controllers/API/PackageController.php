<?php

namespace App\Http\Controllers\API;

use App\Core\UseCases\Packages\GetAllPackages;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class PackageController extends Controller
{
    //

    public function index()
    {
        $packages = app(GetAllPackages::class)->execute(request()->get('page', 1));

        return response()->success($packages, 200);
    }

    public function show($id) { return app(OperationalInventoryController::class)->package((int)$id); }

    public function store(Request $request) { return app(AdminIntegrationController::class)->savePackage($request); }

    public function update(Request $request, $id) { return app(AdminIntegrationController::class)->savePackage($request,(int)$id); }

    public function destroy($id) { return app(OperationalInventoryController::class)->deletePackage(request(),(int)$id); }
}
