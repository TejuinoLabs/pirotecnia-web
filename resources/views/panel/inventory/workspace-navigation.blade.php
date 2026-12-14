@php
    $stockQuery = request()->only(['inventory_area', 'location_id', 'q']);
    $inventoryLinks = [
        ['Existencias', route('inventories.index', $stockQuery), 'inventory.view', $section === 'inventory' && !$inventoryOverview && request('stock_state') !== 'reconciliation'],
        ['Identificar productos', route('inventory.identify'), 'products.view', false],
        ['Movimientos y Kardex', route('inventory.kardex'), 'inventory.view', $section === 'kardex'],
        ['Necesidades de inventario', route('inventory.needs'), 'inventory.view', $section === 'needs'],
        ['Transferencias', route('inventory.transfers'), 'inventory.view', $section === 'transfers'],
        ['Conciliación', route('inventories.index', $stockQuery + ['stock_state' => 'reconciliation']), 'inventory.view', $section === 'inventory' && !$inventoryOverview && request('stock_state') === 'reconciliation'],
        ['Auditoría', route('inventory.audit'), 'audit.view', $section === 'audit'],
    ];
    if ($inventorySummaryAllowed) $inventoryLinks[] = ['Resumen', route('inventories.index', ['view' => 'summary']), 'inventory.view', $inventoryOverview];
@endphp
<nav class="iw-navigation" aria-label="Secciones de inventario">
    @foreach($inventoryLinks as [$label, $href, $permission, $active])
        @if(in_array($permission, $permissions, true))
        <a href="{{ $href }}" @if(in_array($label,['Existencias','Conciliación'])) data-inventory-link="{{ $label === 'Conciliación' ? 'reconciliation' : 'stock' }}" @endif @if($active) aria-current="page" @endif>{{ $label }}</a>
        @endif
    @endforeach
</nav>
