@extends('templates.adminlte')
@push('styles')
    @vite('resources/css/cashier-pos.css')
@endpush
@section('content')
    <section class="pos identification-workspace" x-data="productIdentification()" :data-mode="largeText ? 'xl' : 'standard'">
        <h1>Identificación de productos</h1>
        <p>Verifica productos y presentaciones mediante sus identificadores registrados. El historial de revisión es temporal y no modifica existencias.</p>
        <div class="actions">
            <button type="button" class="scanner-launch primary" @click="openScanner()" aria-haspopup="dialog">Identificar con la cámara</button>
            <button type="button" @click="largeText = !largeText" :aria-pressed="largeText">Texto grande</button>
            <a href="/inventory" class="action">Volver a inventario</a>
        </div>
        @include('panel.cashier.partials.scanner')
    </section>
@endsection
