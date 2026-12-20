@extends('templates.adminlte')
@php
    $panelNav = app(\App\Services\Panel\PanelNavigation::class)->build(auth()->user(), request());
    $active = $panelNav['active_context'];
    $internal = !in_array($active['scope_type'], ['personal', 'commercial_account'], true);
    $menu = $panelNav['menu_context'];
    $destinations = collect($panelNav['workspaces']);
    $current = $internal ? 'global' : $active['id'];
@endphp
@section('content')
<div class="mx-auto mt-16 max-w-6xl space-y-6 p-5">
    <header class="space-y-2">
        <p class="text-primary-200">{{ auth()->user()->name }}</p>
        <h1 class="text-3xl font-bold">{{ $internal ? 'Panel interno' : ($active['scope_type']==='personal' ? 'Mi cuenta de cliente' : $active['label']) }}</h1>
        <p>Selecciona una función para comenzar.</p>
    </header>
    @if(!$internal)
        <a class="inline-flex min-h-12 items-center rounded-xl border border-primary-600 px-5 py-3" href="{{ $active['scope_type']==='personal' ? '/mi-cuenta' : '/commercial' }}">{{ $active['scope_type']==='personal' ? 'Abrir mi cuenta' : 'Abrir cuenta comercial' }}</a>
        @foreach($destinations->where('id','global') as $destination)
            <form action="/workspace/context" method="POST">@csrf<input type="hidden" name="context" value="global"><input type="hidden" name="return_to" value="/workspace"><button class="inline-flex min-h-12 items-center rounded-xl border border-primary-600 px-5 py-3">Volver al panel interno</button></form>
        @endforeach
    @else
        <section aria-label="Funciones disponibles" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @forelse(collect($menu['modules'])->unique('web_path') as $module)
                @if($module['web_path'] === '/workspace')
                    <article class="rounded-xl border border-primary-600 bg-primary-800 p-5"><h2 class="font-semibold">Mis eventos y ganancias</h2><p class="mt-2 text-primary-200">Consulta tus asignaciones y pagos desde la aplicación móvil.</p></article>
                @else
                    <a class="flex min-h-24 items-center gap-3 rounded-xl border border-primary-600 bg-primary-800 p-5 focus-visible:outline focus-visible:outline-2 focus-visible:outline-secondary hover:border-secondary" href="{{ $module['web_path'] }}"><svg class="h-6 w-6 shrink-0 text-secondary" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg><span class="font-semibold">{{ $module['title'] }}</span><svg class="ml-auto h-5 w-5 shrink-0" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M4 12h16m-6-6 6 6-6 6"/></svg></a>
                @endif
            @empty
                <p>No hay funciones disponibles con tus accesos actuales. Solicita una revisión al administrador.</p>
            @endforelse
        </section>
    @endif
</div>
@endsection
