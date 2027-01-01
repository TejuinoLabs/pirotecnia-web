@extends('templates.adminlte')

@section('main-content')
@php
    $compactInventory = $area === 'inventory';
    $preparationWorkspace = in_array($section, ['preparation', 'events', 'event-operations','sheet'], true);
@endphp
<div class="{{ $preparationWorkspace ? 'preparation-workspace' : ($compactInventory ? 'inventory-workspace' : 'mx-auto mt-16 max-w-[1680px] space-y-6 px-4 py-8 sm:px-8') }}" id="inventory-panel"
    data-area="{{ $area }}" data-catalog="{{ $selectedCatalog }}" data-package="{{ $selectedPackage }}" data-section="{{ $inventoryOverview && $summary ? 'summary' : $section }}" data-event="{{ $eventId }}" data-base="{{ url('/inventory/operations') }}">
    <script type="application/json" id="inventory-config">{!! json_encode(['catalogs' => $catalogs, 'permissions' => $permissions, 'user_id' => auth()->id(), 'location_required' => $inventoryRestricted], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <input type="hidden" id="inventory-csrf" value="{{ csrf_token() }}">
    @php
        $formatQuantity = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, '.', ','), '0'), '.');
        $catalogLabels = ['categories' => 'Categorías', 'attributes' => 'Atributos', 'effects' => 'Efectos', 'colors' => 'Colores', 'locations' => 'Ubicaciones', 'profiles' => 'Perfiles de producto'];
        $pageTitle = match ($section) {
            'products' => 'Productos', 'catalogs' => $catalogLabels[$selectedCatalog] ?? 'Catálogos',
            'rules' => 'Reglas de inventario', 'requirements' => 'Requerimientos de paquetes',
            'purchases' => 'Compras y recepciones', 'events' => 'Preparación de eventos', 'event-operations' => 'Salidas, mi equipo y devoluciones', 'physical-equipment' => 'Kits y activos físicos',
            'sheet'=>'Hoja digital del técnico #'.$eventId,'preparation' => 'Preparación del evento #'.$eventId, 'audit' => 'Auditoría de inventario',
            'needs' => 'Necesidades de inventario', 'transfers' => 'Transferencias', 'kardex' => 'Kardex', default => $inventoryOverview && $summary ? 'Resumen de inventario' : (request('stock_state') === 'reconciliation' ? 'Conciliación' : 'Existencias'),
        };
    @endphp
    @if($section === 'preparation')
    <h1 class="sr-only">{{ $pageTitle }}</h1>
    <a href="{{ route('inventory.preparations') }}" class="ep-link">← Preparación de eventos</a>
    @elseif($preparationWorkspace)
    <x-panel.page-header :title="$pageTitle" context="Prepara, verifica entregas y distingue el equipo en campo de lo recogido y lo ingresado."><x-slot:breadcrumb>EVENTOS / PREPARACIÓN</x-slot:breadcrumb><x-slot:actions>@if(in_array('events.prepare', $permissions, true))<a href="{{ route('inventory.preparations') }}" class="ep-link">Preparación de eventos</a>@endif</x-slot:actions></x-panel.page-header>
    @elseif($compactInventory)
    <header class="iw-header settings-header-compact">
        <div><nav aria-label="Ruta de navegación">INVENTARIO</nav><h1>{{ $pageTitle }}</h1><p data-inventory-area-context>{{ $inventoryOverview ? 'Vista general · todas las áreas' : 'Ubicaciones autorizadas' }}</p></div>
        <details class="pc-menu iw-operations" data-inventory-operations hidden><summary>Operaciones</summary><div id="inventory-actions" class="pc-popover iw-operation-list"></div></details>
    </header>
    @include('panel.inventory.workspace-navigation')
    @else
    <header class="rounded-3xl bg-primary-800 p-6 sm:p-8">
        <p class="text-xs font-bold uppercase tracking-widest text-secondary">{{ $area === 'settings' ? 'Configuración' : 'Pirotecnia San Rafael' }}</p>
        <h1 class="mt-3 text-3xl font-bold">{{ $pageTitle }}</h1>
        <p class="mt-3 text-primary-200">{{ match ($area) { 'settings' => 'Administra los catálogos y las reglas del sistema.', 'purchases' => 'Registra órdenes y recibe mercancía en almacén.', 'events' => 'Asigna productos, confirma el surtido y registra entregas y devoluciones.', default => 'Consulta existencias, proyecciones y movimientos de inventario.' } }}</p>
        @include('panel.inventory.navigation')
    </header>
    @endif
    @if($preparationReturn)
    <aside class="rounded-xl border border-accent bg-primary-800 p-4" aria-label="Volver al evento" data-preparation-return>
        <p>Estás revisando inventario para preparar el evento #{{ $preparationReturn['event_id'] }}.</p>
        <a href="{{ $preparationReturn['href'] }}" class="inline-flex min-h-12 items-center rounded-lg bg-secondary px-4 py-3 font-bold text-on-secondary">Volver a preparación del evento #{{ $preparationReturn['event_id'] }}</a>
        <p>Al volver se consultarán las existencias actualizadas.</p>
    </aside>
    @endif
    @if ($summary)
        @include('panel.inventory.workspace-summary')
    @endif
    <div id="inventory-feedback" role="status" aria-live="polite" class="hidden rounded-xl border border-warning p-4"></div>
    <section class="{{ $preparationWorkspace ? '' : ($compactInventory ? 'iw-surface' : 'rounded-3xl bg-primary-800 p-4 sm:p-6') }}" @if($summary) hidden @endif>
        <h2 class="{{ $compactInventory || $preparationWorkspace ? 'sr-only' : 'text-xl font-bold' }}" id="inventory-title">Cargando módulo…</h2>
        <div id="inventory-toolbar" class="{{ $compactInventory ? 'iw-toolbar' : 'my-5 flex flex-wrap gap-3' }}"></div>
        <div id="inventory-content" class="{{ $compactInventory ? 'iw-content' : ($section === 'preparation' ? '' : 'space-y-5') }}" aria-busy="true"></div>
    </section>
    <dialog aria-labelledby="inventory-dialog-title" id="inventory-dialog" class="m-auto max-h-[90dvh] overflow-y-auto w-[min(95vw,760px)] rounded-2xl border border-primary-600 bg-primary-800 p-6 text-on-primary backdrop:bg-black/70">
        <div class="flex items-center justify-between gap-4"><h2 id="inventory-dialog-title" class="text-xl font-bold"></h2><button type="button" id="inventory-dialog-close" aria-label="Cerrar formulario" class="min-h-16 rounded-lg border px-4 py-3 text-lg">Cerrar</button></div>
        <div id="inventory-dialog-content" class="mt-5"></div>
    </dialog>
</div>
@endsection
