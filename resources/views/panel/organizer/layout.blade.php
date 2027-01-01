@extends('templates.adminlte')
@push('styles') @vite(['resources/css/website-manager.css','resources/css/website-admin.css','resources/js/event-organizer.js']) @endpush
@section('main-content')
<div class="website-workspace org-admin">@if(empty($experienceWorkspace))<x-panel.page-header title="Organizador comercial" context="Contenido público, portafolio y propuestas comerciales, separados de la operación."><x-slot:actions>@can('settings.manage')<a class="wc-button" href="{{ route('settings.website.index') }}">Mi sitio web</a>@endcan<a class="wc-button" href="{{ route('organizer.form') }}" target="_blank" rel="noopener">Ver organizador público</a><a class="wc-button" href="{{ route('website.platform') }}">Sitio y clientes</a></x-slot:actions></x-panel.page-header>@endif
@if(session('status'))<p role="status" class="wc-success">{{ session('status') }}</p>@endif
@if($errors->any()&&empty($experienceWorkspace))<div role="alert" class="wc-error-summary"><h2>Revisa los datos</h2><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
@if(empty($experienceWorkspace))<nav class="admin-header-actions" aria-label="Organizador comercial">@foreach(['requests'=>['website.requests.view','Solicitudes'],'packages'=>['website.packages.manage','Paquetes'],'portfolio'=>['website.portfolio.manage','Portafolio'],'configuration'=>['website.organizer.configure','Configuración']] as $key=>[$permission,$label])@can($permission)<a class="wc-button" href="{{ route('organizer.admin.index',['tab'=>$key]) }}" @if(($tab??'')===$key) aria-current="page" @endif>{{ $label }}</a>@endcan @endforeach</nav>
@can('website.packages.manage')<a class="wc-button" href="{{ route('organizer.experiences.index') }}">Administrar experiencias públicas</a>@endcan
@endif
@yield('organizer-content')
</div>
<div class="wm wm-library-host">@include('panel.website.manager.media-picker')</div>
@endsection
