@extends('templates.adminlte')

@section('content-header')
@endsection

@section('main-content')
    @if($package?->id)@can('website.packages.manage')<div class="mt-24 px-6"><a class="underline" href="{{ route('organizer.admin.profile',['kind'=>'package','subject'=>$package->id]) }}">Contenido comercial y multimedia del paquete</a></div>@endcan@endif
    <livewire:panel.settings.packages.package-builder :package="$package" />
@endsection
