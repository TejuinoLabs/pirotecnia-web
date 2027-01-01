@extends('templates.adminlte')
@section('main-content')
<main class="package-configurator" data-package-catalog-import data-user-id="{{ auth()->id() }}" data-api="{{ url('/inventory/operations/packages/catalog-imports') }}">
    <a href="{{ route('settings.packages.index') }}">← Paquetes comerciales</a>
    <header><p>PAQUETES · IMPORTACIÓN</p><h1>Importar catálogo PDF</h1><p>Lee nombres, precios, descripciones, duraciones, condiciones y enlaces. Resuelve los nombres repetidos y, al terminar, elige si deseas publicarlos en la landing.</p></header>
    <ol class="pkg-import-steps" aria-label="Etapas de importación"><li>Cargar PDF</li><li>Revisar coincidencias e importar</li><li>Elegir publicación</li></ol>
    <p role="status" aria-live="polite" tabindex="-1" data-catalog-status></p>
    <section data-catalog-upload class="pkg-card">
        <h2>Selecciona el catálogo</h2>
        <form data-catalog-file-form class="pkg-fields">
            @csrf
            <label>Archivo PDF<input type="file" name="document" accept="application/pdf,.pdf" required></label>
            <button class="pkg-button" type="submit">Leer catálogo</button>
        </form>
        <p>Hasta 5 MB, 30 páginas y 50 servicios. Se requiere texto seleccionable. La importación conserva el inventario y los eventos contratados.</p>
    </section>
    <section data-catalog-content></section>
</main>
@endsection
