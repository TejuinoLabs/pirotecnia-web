@extends('templates.adminlte')
@section('content')
<div class="mx-auto mt-16 max-w-5xl space-y-6 p-6"><h1 class="text-3xl font-bold">Mis módulos</h1><p>Accesos disponibles para {{ auth()->user()->name }} según sus permisos vigentes.</p><div class="grid gap-4 sm:grid-cols-2">
@forelse(app(\App\Services\Authorization\AuthorizationService::class)->modules(auth()->user()) as $module)
@continue($module['web_path']==='/workspace')
<a class="rounded-xl bg-primary-800 p-5" href="{{ $module['web_path'] }}"><span class="material-symbols-outlined">{{ $module['icon'] }}</span><strong class="ml-2">{{ $module['title'] }}</strong></a>
@empty<p>No tienes módulos asignados. Contacta a un administrador.</p>@endforelse
</div><p>Los eventos asignados y checklists del técnico se consultan desde la aplicación móvil existente.</p></div>
@endsection
