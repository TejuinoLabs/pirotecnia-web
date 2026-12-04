<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index() { return app(OperationalInventoryController::class)->products(request()); }

    public function show($id) { return app(OperationalInventoryController::class)->product((int)$id); }

    public function store(Request $request) { return app(OperationalInventoryController::class)->saveProduct($request); }

    public function update(Request $request, $id) { return app(OperationalInventoryController::class)->saveProduct($request,(int)$id); }

    public function destroy($id) { abort(410,'Archiva el producto mediante el catálogo autorizado.'); }
}
