@extends('templates.adminlte')

@section('main-content')
<div class="mx-auto mt-16 w-full max-w-[1440px] space-y-4 px-4 py-5 sm:px-6">
    <header>
        <h1 class="text-2xl font-bold text-on-primary">Configuración</h1>
        <p class="mt-1 text-sm text-primary-200">Parámetros y catálogos de apoyo.</p>
    </header>
    <nav class="flex flex-wrap gap-2" aria-label="Secciones de configuración">
        @foreach($panelNav['settings'] as $group)
            <a class="rounded-lg border border-primary-600 px-3 py-2 text-sm hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-secondary" href="#directory-{{ $group['id'] }}">{{ $group['label'] }}</a>
        @endforeach
    </nav>
    <x-panel.navigation-directory :groups="$panelNav['settings']" />
</div>
@endsection
