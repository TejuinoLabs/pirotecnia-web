@extends('templates.adminlte')
@php($panelNav = app(\App\Services\Panel\PanelNavigation::class)->build(auth()->user(), request()))
@section('content')
<div class="mx-auto mt-16 max-w-6xl space-y-4 p-5">
    <header><h1 class="text-2xl font-bold">Mis módulos</h1><p class="mt-1 text-sm text-primary-200">Accesos disponibles según tus permisos vigentes.</p></header>
    <x-panel.navigation-directory :groups="collect($panelNav['groups'])->map(function ($group) { $group['items'] = array_values(array_filter($group['items'], fn ($item) => $item['id'] !== 'workspace')); return $group; })->filter(fn ($group) => count($group['items']))->all()" />
    <p class="text-sm text-primary-200">Los eventos asignados y checklists del técnico se consultan desde la aplicación móvil existente.</p>
</div>
@endsection
