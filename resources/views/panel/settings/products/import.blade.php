@extends('templates.adminlte')

@section('main-content')
<section class="mx-auto mt-16 max-w-6xl space-y-6 px-4 py-8 sm:px-8" id="product-csv" data-base="{{ url('/inventory/operations/products/csv') }}" data-user="{{ auth()->id() }}">
    <header class="rounded-3xl bg-primary-800 p-6 sm:p-8">
        <p class="font-bold text-secondary">Catálogo de productos</p>
        <h1 class="mt-3 text-3xl font-bold">Importar y exportar productos CSV</h1>
        <p class="mt-3 text-lg text-primary-200">Formato de 21 columnas: Handle, REF, variantes, precios y datos de inventario de Pirotecnia San Rafael.</p>
        <a href="{{ route('settings.products.index', ['catalog_section' => 'transfer']) }}" class="mt-4 inline-flex min-h-16 items-center text-lg text-secondary underline">Volver a importar y exportar</a>
    </header>
    <a href="{{ route('settings.products.price-import') }}" class="block rounded-2xl border border-primary-600 bg-primary-800 p-6 text-lg text-secondary underline">Importar Excel de control de polvorín: productos, costos, tarifas y existencias</a>
    <input id="product-csv-csrf" type="hidden" value="{{ csrf_token() }}">
    <div class="rounded-2xl bg-primary-800 p-6">
        <h2 class="text-2xl font-bold">1. Selecciona el archivo y revisa los cambios</h2>
        <p class="mt-3 text-primary-200">Se crea o actualiza una variante por REF. Las filas con el mismo Handle heredan nombre y opciones. Los saldos vacíos nunca se convierten en cero. No se convierten cajas a piezas.</p>
        <form id="product-csv-form" class="mt-5 space-y-5">
            <label class="block space-y-2 text-lg">Archivo CSV UTF-8 (máximo 5 MB)<input class="block min-h-16 w-full rounded-xl border border-primary-600 bg-primary-900 p-4" type="file" name="file" accept=".csv,text/csv" required></label>
            <div class="grid gap-5 md:grid-cols-2">
                <label class="block space-y-2 text-lg">Tipo para productos nuevos<select name="product_role_id" class="block min-h-16 w-full rounded-xl border border-primary-600 bg-primary-900 p-4" required>@foreach($csvOptions['roles'] as $role)<option value="{{ $role->id }}">{{ $role->name }}</option>@endforeach</select></label>
                <label class="block space-y-2 text-lg">Ubicación correspondiente al archivo<select name="location_id" class="block min-h-16 w-full rounded-xl border border-primary-600 bg-primary-900 p-4"><option value="">Sin existencias: solo catálogo</option>@foreach($csvOptions['locations'] as $location)<option value="{{ $location->id }}">{{ $location->name }}</option>@endforeach</select></label>
            </div>
            @if($csvOptions['can_import_stock'])<label class="flex min-h-16 items-center gap-4 text-lg"><input name="apply_stock" type="checkbox" class="h-6 w-6">Importar existencias como conteo físico en la ubicación seleccionada</label>@endif
            <p class="text-primary-200">Los mínimos no vacíos se aplican a la ubicación seleccionada. Los artículos nuevos mantienen la revisión documental hasta su clasificación autorizada.</p>
            <div class="flex flex-wrap gap-4"><button type="submit" class="min-h-16 rounded-xl bg-secondary px-6 py-4 text-lg font-bold text-on-secondary">Revisar archivo</button><button type="button" id="product-csv-export" class="min-h-16 rounded-xl border border-primary-600 px-6 py-4 text-lg text-secondary">Exportar este formato</button></div>
            <p class="text-primary-200">La exportación incluye todo el catálogo. Sin ubicación, deja saldos y mínimos vacíos. Se genera una referencia estable para los productos que todavía no tienen REF.</p>
        </form>
    </div>
    <p id="product-csv-message" class="hidden rounded-xl border border-primary-600 bg-primary-800 p-5 text-lg" role="status" aria-live="polite"></p>
    <section id="product-csv-preview" class="hidden space-y-5 rounded-2xl bg-primary-800 p-6" aria-label="Vista previa de importación"></section>
    <button id="product-csv-recover" type="button" class="hidden min-h-16 rounded-xl border border-primary-600 px-6 py-4 text-lg">Recuperar estado de importación</button>
    <button id="product-csv-confirm" type="button" disabled class="hidden min-h-16 rounded-xl bg-secondary px-6 py-4 text-xl font-bold text-on-secondary disabled:opacity-50">Confirmar importación revisada</button>
</section>
@endsection
