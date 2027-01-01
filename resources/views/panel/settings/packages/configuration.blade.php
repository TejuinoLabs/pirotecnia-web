@extends('templates.adminlte')
@section('main-content')
<main class="package-configurator" data-package-configurator data-package-id="{{ $packageId }}" data-user-id="{{ auth()->id() }}" data-api="{{ url('/inventory/operations') }}">
    <a href="{{ route('settings.packages.index') }}">← Paquetes comerciales</a>
    <h1>{{ $packageId ? 'Configuración del paquete' : 'Nuevo paquete comercial' }}</h1>
    <p>Versiones, requerimientos internos y presentación comercial. Los cambios operativos de un evento conservan su contrato.</p>
    <p role="status" data-package-notice>Consultando configuración…</p>
    <nav data-package-actions aria-label="Acciones del paquete"></nav>
    <nav data-package-tabs aria-label="Secciones del editor"></nav>
    <section data-package-panel></section>
</main>
@endsection
