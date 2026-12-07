@extends('templates.adminlte')

@section('main-content')
<div class="mx-auto mt-16 max-w-[1680px] space-y-6 px-4 py-8 sm:px-8" id="inventory-panel"
    x-data="{inventoryTab: new URLSearchParams(location.search).has('critical_page') ? 'critical' : 'stock'}" data-catalog="{{ $selectedCatalog }}" data-package="{{ $selectedPackage }}" data-section="{{ $section }}" data-event="{{ $eventId }}" data-base="{{ url('/inventory/operations') }}">
    <script type="application/json" id="inventory-config">{!! json_encode(['catalogs' => $catalogs, 'permissions' => $permissions, 'user_id' => auth()->id()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <input type="hidden" id="inventory-csrf" value="{{ csrf_token() }}">
    @php
        $formatQuantity = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, '.', ','), '0'), '.');
        $catalogLabels = ['categories' => 'Categorías', 'attributes' => 'Atributos', 'effects' => 'Efectos', 'colors' => 'Colores', 'locations' => 'Ubicaciones', 'profiles' => 'Perfiles de producto'];
        $pageTitle = match ($section) {
            'products' => 'Productos', 'catalogs' => $catalogLabels[$selectedCatalog] ?? 'Catálogos',
            'rules' => 'Reglas de inventario', 'requirements' => 'Requerimientos de paquetes',
            'purchases' => 'Compras y recepciones', 'events' => 'Preparación de eventos',
            'preparation' => 'Preparación del evento #'.$eventId, 'audit' => 'Auditoría de inventario',
            'needs' => 'Necesidades de inventario', 'transfers' => 'Transferencias', 'kardex' => 'Kardex', default => 'Inventario',
        };
    @endphp
    <header class="rounded-3xl bg-primary-800 p-6 sm:p-8">
        <p class="text-xs font-bold uppercase tracking-widest text-secondary">{{ $area === 'settings' ? 'Configuración' : 'Pirotecnia San Rafael' }}</p>
        <h1 class="mt-3 text-3xl font-bold">{{ $pageTitle }}</h1>
        <p class="mt-3 text-primary-200">{{ match ($area) { 'settings' => 'Administra los catálogos y las reglas del sistema.', 'purchases' => 'Registra órdenes y recibe mercancía en almacén.', 'events' => 'Asigna productos, confirma el surtido y registra entregas y devoluciones.', default => 'Consulta existencias, proyecciones y movimientos de inventario.' } }}</p>
        @include('panel.inventory.navigation')
    </header>
    @if ($section === 'inventory' && !\Illuminate\Support\Facades\DB::table('inventory_balances')->where('quantity', '>', 0)->exists())
    <aside class="rounded-2xl border border-secondary/40 bg-primary-800 p-6"><h2 class="text-xl font-bold">Todavía no hay existencias registradas</h2><p class="mt-2 text-primary-200">Puedes seguir trabajando con eventos y catálogos. Cuando cuentes tus productos, registra la carga inicial o recibe una compra en la ubicación correspondiente.</p>
        @if(app(\App\Services\Inventory\InventoryAccess::class)->allows(auth()->user(), 'system.setup'))<a href="{{ route('settings.setup') }}" class="mt-4 inline-block font-semibold text-secondary">Abrir asistente de configuración →</a>@endif
    </aside>
    @endif
    @if ($summary)
    <nav class="flex flex-wrap gap-3" role="tablist" aria-label="Vistas de inventario">
        @foreach(['stock'=>'Inventario','movements'=>'Movimientos recientes','risks'=>'Eventos con riesgo','critical'=>'Productos críticos'] as $tab=>$label)
        <button type="button" id="inventory-tab-{{ $tab }}" role="tab" aria-controls="inventory-view-{{ $tab }}" :aria-selected="inventoryTab==='{{ $tab }}'" :tabindex="inventoryTab==='{{ $tab }}'?0:-1" @click="inventoryTab='{{ $tab }}'" @keydown.right.prevent="$el.nextElementSibling ? $el.nextElementSibling.click() : $el.parentElement.firstElementChild.click(); $nextTick(()=>$el.parentElement.querySelector('[aria-selected=true]').focus())" @keydown.left.prevent="$el.previousElementSibling ? $el.previousElementSibling.click() : $el.parentElement.lastElementChild.click(); $nextTick(()=>$el.parentElement.querySelector('[aria-selected=true]').focus())" :class="inventoryTab==='{{ $tab }}'?'bg-secondary text-on-secondary':'bg-primary-800 text-primary-100'" class="min-h-12 rounded-xl border border-primary-600 px-5 py-3 font-bold">{{ $label }}</button>
        @endforeach
    </nav>
    <section x-show="inventoryTab==='stock'" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Indicadores de inventario">
        @foreach (['active_products' => ['Productos activos', route('inventories.index')], 'available_products' => ['Productos disponibles', route('inventories.index', ['stock_state'=>'available'])], 'low_stock_products' => ['Productos bajo mínimo', route('inventories.index', ['stock_state'=>'low'])], 'unknown_stock_products' => ['Inventario sin registrar', route('inventories.index', ['stock_state'=>'unknown'])], 'partial_stock_products' => ['Registro parcial', route('inventories.index', ['stock_state'=>'partial'])], 'pending_reconciliation_products' => ['Productos por conciliar', route('inventories.index', ['stock_state'=>'reconciliation'])], 'exhausted_products' => ['Productos agotados', route('inventories.index', ['stock_state'=>'exhausted'])], 'reserved_products' => ['Productos reservados', route('inventories.index', ['stock_state'=>'reserved'])], 'covered_events' => ['Eventos abastecidos', route('inventory.preparations')], 'deficit_events' => ['Eventos con faltantes', route('inventory.needs')], 'consigned_stock' => ['Mercancía en consignación', route('commercial.index')], 'in_transit_stock' => ['Mercancía en tránsito', route('inventory.transfers')]] as $key => [$label,$href])
        <a href="{{ $href }}" class="block min-h-32 rounded-2xl bg-primary-800 p-5"><p class="text-lg text-primary-200">{{ $label }}</p><p class="mt-3 text-3xl font-bold">{{ $formatQuantity($summary[$key]) }}</p></a>
        @endforeach
    </section>
    <section x-show="inventoryTab==='movements'" x-cloak role="tabpanel" id="inventory-view-movements" aria-labelledby="inventory-tab-movements" class="rounded-2xl bg-primary-800 p-6"><h2 class="text-xl font-bold">Movimientos y ajustes recientes</h2><a class="mt-3 inline-flex min-h-16 items-center text-lg text-secondary underline" href="{{ route('inventory.kardex') }}">Consultar historial y exportar Kardex</a>
        <div class="overflow-x-auto"><table class="responsive-stack-table responsive-stack-table-dark w-full text-left text-lg"><thead><tr><th class="p-3">Movimiento</th><th class="p-3">Fecha</th><th class="p-3">Producto</th><th class="p-3">Cantidad</th><th class="p-3">Motivo</th></tr></thead><tbody>
        @foreach($summary['recent_movements'] as $movement)<tr><td class="p-3">#{{ $movement->id }}</td><td class="p-3">{{ $movement->occurred_at }}</td><td class="p-3">#{{ $movement->product_id }}</td><td class="p-3">{{ $formatQuantity($movement->quantity) }}</td><td class="p-3">{{ $movement->notes }}</td></tr>@endforeach
        </tbody></table></div>
    </section>
    <section x-show="inventoryTab==='risks'" x-cloak role="tabpanel" id="inventory-view-risks" aria-labelledby="inventory-tab-risks" class="rounded-2xl border border-warning/40 bg-primary-800 p-6"><h2 class="text-xl font-bold">Eventos con riesgo</h2>
        @if(!$summary['event_risks'])<p class="mt-3 text-primary-200">No hay eventos con riesgo en el periodo consultado.</p>@endif
        @foreach ($summary['event_risks'] as $risk)
        <p class="mt-3"><a class="text-secondary underline" href="{{ route('events.preparation', $risk['event_id']) }}">#{{ $risk['event_id'] }} · {{ $risk['client_name'] }}</a> · {{ $risk['event_date'] }} · {{ $risk['label'] }} · {{ $formatQuantity($risk['missing']) }} faltantes</p>
        @endforeach
    </section>
    <section x-show="inventoryTab==='critical'" x-cloak role="tabpanel" id="inventory-view-critical" aria-labelledby="inventory-tab-critical" class="overflow-hidden rounded-2xl bg-primary-800 p-6">
        <h2 class="text-xl font-bold">Productos críticos <span class="text-sm font-normal text-primary-200">({{ $criticalProducts->total() }})</span></h2>
        @if(!$criticalProducts->total())<p class="mt-3 text-primary-200">No hay productos críticos en este momento.</p>@endif
        <div class="mt-4 overflow-x-auto"><table class="responsive-stack-table responsive-stack-table-dark w-full text-left text-sm">
            <thead><tr>@foreach (['Producto', 'Físico', 'Reservado', 'Disponible', 'Faltante', 'Mínimo'] as $column)<th class="p-3 text-primary-200">{{ $column }}</th>@endforeach</tr></thead>
            <tbody>@foreach ($criticalProducts as $product)<tr>
                <td class="border-t border-primary-700 p-3">{{ $product['display_name'] ?? $product['name'] }}</td>
                @foreach (['physical_stock', 'reserved_stock', 'available_stock', 'shortage_stock', 'minimum_stock'] as $key)<td class="border-t border-primary-700 p-3">{{ in_array($key, ['physical_stock', 'available_stock']) && ($product['stock_registration'] ?? '') === 'unknown' ? 'Sin registro' : (($product['stock_registration'] ?? '') === 'partial' && in_array($key, ['physical_stock', 'available_stock']) ? 'Parcial: ' : '').$formatQuantity($product[$key]) }}</td>@endforeach
            </tr>@endforeach</tbody>
        </table></div>
        <x-panel.pagination :paginator="$criticalProducts" />
    </section>
    @endif
    <div id="inventory-feedback" role="status" aria-live="polite" class="hidden rounded-xl border border-warning p-4"></div>
    <section @if($summary) x-show="inventoryTab==='stock'" role="tabpanel" id="inventory-view-stock" aria-labelledby="inventory-tab-stock" @endif class="rounded-3xl bg-primary-800 p-4 sm:p-6">
        <h2 class="text-xl font-bold" id="inventory-title">Cargando módulo…</h2>
        <div id="inventory-toolbar" class="my-5 flex flex-wrap gap-3"></div>
        <div id="inventory-content" class="space-y-5" aria-busy="true"></div>
    </section>
    <dialog id="inventory-dialog" class="m-auto max-h-[90dvh] overflow-y-auto w-[min(95vw,760px)] rounded-2xl border border-primary-600 bg-primary-800 p-6 text-on-primary backdrop:bg-black/70">
        <div class="flex items-center justify-between gap-4"><h2 id="inventory-dialog-title" class="text-xl font-bold"></h2><button type="button" id="inventory-dialog-close" aria-label="Cerrar formulario" class="min-h-16 rounded-lg border px-4 py-3 text-lg">Cerrar</button></div>
        <div id="inventory-dialog-content" class="mt-5"></div>
    </dialog>
</div>
@endsection
