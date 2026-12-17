<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Services\PublicCatalog\CustomerCatalogAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerCatalogController extends Controller
{
    public function index(Request $request, CustomerCatalogAccess $access)
    {
        $access->authorizeAdmin($request->user());
        abort_unless(Schema::hasTable('public_customer_catalog_access'), 503, 'Aplica la migración de acceso al catálogo antes de registrar clientes.');
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'edit' => ['nullable', 'integer', 'min:1']]);
        $selected = isset($filters['edit']) ? DB::table('clients')->find($filters['edit']) : null;
        abort_unless(! isset($filters['edit']) || $selected, 404);
        $clients = DB::table('clients as client')->leftJoin('client_types as type', 'type.id', '=', 'client.client_type_id')
            ->leftJoin('public_customer_catalog_access as access', 'access.client_id', '=', 'client.id')
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($query) => $query->where('client.name', 'like', '%'.$term.'%')->orWhere('client.email', 'like', '%'.$term.'%')->orWhere('client.phone', 'like', '%'.$term.'%')))
            ->orderBy('client.name')->orderBy('client.id')
            ->paginate(25, ['client.*', 'type.name as type_name', 'access.email_hash', 'access.client_type_id as approved_type'])->withQueryString();

        return response()->view('panel.customers.index', [
            'clients' => $clients, 'selected' => $selected,
            'types' => DB::table('client_types')->orderBy('name')->get(['id', 'name']),
            'enabled' => $selected && DB::table('public_customer_catalog_access')->where('client_id', $selected->id)->exists(),
            'version' => $selected ? $access->version($selected) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, CustomerCatalogAccess $access)
    {
        $access->save($request->user(), $request->all());

        return redirect()->route('customers.admin.index')->with('status', 'Cliente registrado.');
    }

    public function update(Request $request, int $id, CustomerCatalogAccess $access)
    {
        $access->save($request->user(), $request->all(), $id);

        return redirect()->route('customers.admin.index', ['edit' => $id])->with('status', 'Cliente actualizado.');
    }
}
