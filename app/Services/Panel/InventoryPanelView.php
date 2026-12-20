<?php

namespace App\Services\Panel;

use App\Models\Product;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryDashboardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryPanelView
{
    public function render(Request $request, string $section, string $area)
    {
        $event = $request->route('event') === null ? null : (int) $request->route('event');
        $access = app(InventoryAccess::class);
        $required = match ($section) {
            'sales' => 'sales.view', 'preparation', 'events' => 'events.preparation.view', 'purchases' => 'purchases.view', 'audit' => 'audit.view', 'requirements' => 'events.view', 'products' => 'products.view', default => 'inventory.view'
        };
        if ($section === 'event-operations') {
            abort_unless($request->user()->status === 'active' && (app(\App\Services\Authorization\EventAccess::class)->any($request->user(), 'events.preparation.view') || app(\App\Services\Authorization\EventAccess::class)->any($request->user(), 'mobile.receive') || app(\App\Services\Authorization\EventAccess::class)->any($request->user(), 'inventory.return') || app(\App\Services\Authorization\EventAccess::class)->any($request->user(), 'events.supervise')), 403);
        } else {
            if ($section === 'events') {
                abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($request->user(), $required), 403);
            } else {
                $access->authorize($request->user(), $required);
            }
        }
        if ($event) {
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $event);
        }
        $permissions = collect(array_merge(['mobile.receive', 'mobile.return', 'mobile.incident', 'events.assign_staff', 'equipment.maintenance.manage', 'products.view', 'prices.view', 'products.manage', 'settings.manage', 'inventory.capture.receive', 'inventory.capture', 'inventory.adjustments.request', 'sales.view', 'sales.manage', 'inventory.view', 'inventory.adjust', 'inventory.dispatch', 'inventory.return', 'inventory.departure.issue', 'inventory.departure.revoke', 'inventory.override_protected', 'purchases.view', 'purchases.create', 'purchases.receive', 'events.view', 'events.manage', 'events.prepare', 'packages.manage', 'rules.manage', 'audit.view', 'mobile.protocol.manage'], array_keys(\App\Services\Authorization\PreparationPermissions::COMPATIBILITY)))->filter(fn ($p) => $access->allows($request->user(), $p) || (in_array($section, ['event-operations', 'events'], true) && (str_starts_with($p, 'events.preparation.') || in_array($p, ['events.prepare', 'mobile.receive', 'inventory.return'])) && app(\App\Services\Authorization\EventAccess::class)->any($request->user(), $p)))->values()->all();
        $catalogs = [];
        foreach (['categories', 'effects', 'colors', 'attribute_definitions', 'inventory_locations', 'product_profiles', 'product_roles', 'event_types'] as $table) {
            $catalogs[$table] = DB::table($table)->get(['id', 'name'])->toArray();
        }
        $catalogs['attribute_definitions'] = DB::table('attribute_definitions')->where('active', true)->get(['id', 'code', 'name', 'data_type'])->toArray();
        $catalogs['inventory_locations'] = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($request->user(), DB::table('inventory_locations'))->where('active', true)->get(['id', 'name', 'type', 'inventory_area'])->toArray();
        $catalogs['products'] = Product::orderBy('name')->get(['id', 'name', 'caliber', 'active', 'is_sellable', 'tracks_inventory', 'sale_price', 'purchase_cost'])->map(fn ($product) => ['id' => $product->id, 'name' => $product->display_name, 'active' => (bool) $product->active, 'is_sellable' => (bool) $product->is_sellable, 'tracks_inventory' => (bool) $product->tracks_inventory, 'sale_price' => $product->sale_price, 'purchase_cost' => $product->purchase_cost])->all();
        if (! $access->allows($request->user(), 'products.manage') && ! $access->allows($request->user(), 'finance.reports.view') && ! $access->allows($request->user(), 'purchases.view')) {
            $catalogs['products'] = array_map(fn ($p) => collect($p)->except(['purchase_cost'])->all(), $catalogs['products']);
        }
        if (in_array($section, ['event-operations', 'events', 'preparation', 'physical-equipment'], true) && ! $access->allows($request->user(), 'prices.view')) {
            $catalogs['products'] = array_map(fn ($p) => collect($p)->except(['sale_price', 'purchase_cost'])->all(), $catalogs['products']);
        }
        $catalogs['client_types'] = DB::table('client_types')->orderBy('name')->get(['id', 'name'])->toArray();
        $catalogs['inventories'] = DB::table('inventories')->get(['id', 'name'])->toArray();
        $catalogs['equipments'] = DB::table('equipments')->get(['id', 'name'])->toArray();
        $catalogs['packages'] = DB::table('packages')->get(['id', 'name'])->toArray();
        $catalogs['technicians'] = DB::table('users')->whereIn('id', DB::table('employees')->whereNotNull('user_id')->select('user_id'))->get(['id', 'name'])->toArray();

        $preparationReturn = null;
        if ($area === 'inventory' && in_array('events.prepare', $permissions, true) && ctype_digit((string) $request->query('preparation_event', ''))) {
            $returnEvent = (int) $request->query('preparation_event');
            abort_unless(DB::table('events')->where('id', $returnEvent)->exists(), 404);
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $returnEvent);
            $requirement = (int) $request->query('preparation_requirement', 0);
            if ($requirement) {
                abort_unless(DB::table('event_requirements')->where('id', $requirement)->where('event_id', $returnEvent)->exists(), 404);
            }
            $preparationReturn = ['event_id' => $returnEvent, 'requirement_id' => $requirement, 'href' => route('events.preparation', $returnEvent).($requirement ? '#ep-requirement-'.$requirement : '')];
        }

        $commerceStats = [];
        if ($section === 'sales') {
            $table = $section;
            $commerceStats = [
                ['label' => 'Total de registros', 'value' => DB::table($table)->count(), 'icon' => $section === 'sales' ? 'point_of_sale' : 'shopping_cart', 'hint' => 'Registros del módulo'],
                ['label' => $section === 'sales' ? 'Ventas finalizadas' : 'Compras recibidas', 'value' => DB::table($table)->where('status', $section === 'sales' ? 'completed' : 'received')->count(), 'icon' => 'check_circle', 'hint' => 'Operaciones completadas', 'tone' => 'text-secondary'],
                ['label' => $section === 'sales' ? 'Borradores' : 'Pendientes de recibir', 'value' => DB::table($table)->whereIn('status', $section === 'sales' ? ['draft'] : ['draft', 'ordered', 'partial'])->count(), 'icon' => 'pending', 'hint' => 'Operaciones pendientes', 'tone' => 'text-warning'],
            ];
        }
        $view = in_array($section, ['sales', 'purchases'], true) ? 'panel.commerce.index' : ($area === 'settings' ? 'panel.settings.inventory-catalog' : 'panel.inventory.operations');
        $recordAction = match (true) {
            $request->routeIs('sales.create', 'purchases.create') => 'create',
            $request->routeIs('sales.edit', 'purchases.edit') => 'edit',
            $request->routeIs('sales.show', 'purchases.show') => 'show',
            default => '',
        };

        if ($section === 'purchases') {
            $view = $recordAction ? 'panel.purchases.document' : 'panel.purchases.index';
        }

        $inventoryRestricted = $area === 'inventory' && app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($request->user());
        $inventorySummaryAllowed = $area === 'inventory' && in_array('inventory.view', $permissions, true) && ! $inventoryRestricted;
        $inventoryOverview = $inventorySummaryAllowed && $section === 'inventory' && ($request->query('view') === 'summary' || $request->has('critical_page'));
        $summary = $inventoryOverview && $inventorySummaryAllowed ? app(InventoryDashboardService::class)->summary() : null;
        $criticalProducts = $summary ? \App\Support\PanelPagination::collection(collect($summary['critical_products'])->sortBy('id')->values(), 'critical_page') : null;

        return view($view, ['preparationReturn' => $preparationReturn, 'inventoryRestricted' => $inventoryRestricted, 'inventorySummaryAllowed' => $inventorySummaryAllowed, 'inventoryOverview' => $inventoryOverview, 'criticalProducts' => $criticalProducts, 'commerceStats' => $commerceStats, 'recordAction' => $recordAction, 'recordId' => $request->route('id'), 'presentation' => $area === 'settings' ? app(InventorySettingsPresentation::class)->forSection($section, $request->route('catalog')) : null] + ['area' => $area, 'selectedCatalog' => $request->route('catalog'), 'selectedPackage' => $request->route('package'), 'section' => $section, 'eventId' => $event, 'catalogs' => $catalogs, 'permissions' => $permissions, 'summary' => $summary]);
    }
}
