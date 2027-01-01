@extends('panel.organizer.layout')
@push('styles')@vite(['resources/css/package-showcase.css','resources/js/package-showcase.js'])@endpush
@section('organizer-content')
<header class="wc-panel"><h1>Vista previa privada de la experiencia</h1><p>Se muestran los cambios guardados en borrador. No publica contenido.</p><div class="admin-header-actions"><button type="button" class="wc-button" data-preview-width="full">Escritorio</button><button type="button" class="wc-button" data-preview-width="390px">Teléfono</button><a class="wc-button" href="{{ route('organizer.experiences.edit',['package'=>$profile['package_id']]) }}">Seguir editando</a><a class="wc-button" href="{{ route('organizer.admin.profile.preview',['profile'=>$profile['id']]) }}" target="_blank" rel="noopener">Detalle de la versión guardada</a></div></header>
<div class="ex-preview-frame" data-preview-frame><div class="public-site"><main class="experience-page"><h2>Tarjeta de catálogo</h2><div class="experience-grid">@include('public-site.organizer.experiences.card',['p'=>$profile,'compare'=>false])</div><h2>Página de detalle</h2>@include('public-site.organizer.experiences.detail-content')</main></div></div>
@endsection
