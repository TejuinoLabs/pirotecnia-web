@extends('public-site.platform-layout')
@section('title','Experiencias y paquetes para tu celebración')
@section('description','Encuentra la experiencia ideal para tu evento. Explora paquetes y solicita una propuesta personalizada con Pirotecnia San Rafael.')
@section('main-class','experience-page')
@push('scripts')@vite(['resources/css/package-showcase.css','resources/js/package-showcase.js'])@endpush
@section('content')
<p><a class="experience-link" href="{{ route('organizer.packages.pdf') }}">Descargar catálogo comercial PDF</a></p>
<div data-package-showcase data-endpoint="{{ route('organizer.packages') }}">
<header class="experience-hero {{ $headerMedia['image']?'experience-hero--media':'' }}"><div class="experience-hero__copy"><p class="experience-eyebrow">Experiencias San Rafael</p><h1>Un espectáculo para cada celebración</h1><p>Encuentra la experiencia ideal para tu evento o solicita una propuesta personalizada.</p>@if($hasPackages)<a class="web-button" href="{{ route('organizer.form') }}">Organiza tu evento <x-public-icon name="arrow"/></a>@endif</div>@if($headerMedia['image'])<div class="experience-hero__media" data-experience-image><img src="{{ $headerMedia['image'] }}" alt="{{ $headerMedia['alt'] }}" width="640" height="480" fetchpriority="high"><span class="experience-image-fallback" data-image-fallback hidden><x-public-icon/></span>@if($headerMedia['video'])<button type="button" hidden class="experience-video-button" data-experience-video data-video-src="{{ $headerMedia['video']['embed'] }}" data-video-provider="{{ $headerMedia['video']['provider'] }}" data-video-link="{{ $headerMedia['video']['url'] }}" data-video-title="Conoce nuestras experiencias"><x-public-icon name="play"/>Conoce la experiencia</button>@endif</div>@else<div class="experience-hero__motif" aria-hidden="true"><x-public-icon/></div>@endif</header>
@if($hasPackages)<nav class="experience-filters" aria-label="Filtrar por tipo de evento" data-experience-filters><a data-experience-filter href="{{ route('organizer.packages') }}" @if(!$activeType) aria-current="true" @endif><x-public-icon/>Todos</a>@foreach($eventTypes as $type)<a data-experience-filter href="{{ route('organizer.packages',['event_type_id'=>$type->id]) }}" @if((int)$activeType===$type->id) aria-current="true" @endif><x-public-icon/>{{ $type->name }}</a>@endforeach</nav>@endif
<p class="experience-status" role="status" aria-live="polite" data-experience-status></p><div class="experience-error" role="alert" data-experience-error hidden><h2>No pudimos actualizar las experiencias</h2><p>Revisa tu conexión. Conservamos los resultados y las selecciones que ya tenías.</p><button type="button" class="experience-button-secondary" data-experience-retry>Volver a intentar</button></div>
<div class="experience-loading" data-experience-loading aria-hidden="true" hidden><span></span><span></span><span></span></div>
<div id="experiences-results" data-experience-results>@include('public-site.organizer.experiences.results')</div>
@if($unavailableCount)<p class="web-notice">Una experiencia seleccionada dejó de estar disponible. Puedes elegir otra o solicitar una propuesta personalizada.</p>@endif
<section id="comparison" class="experience-comparison" data-experience-comparison @if($comparison->count()<2) hidden @endif>@include('public-site.organizer.experiences.comparison')</section>
@if($hasPackages)@include('public-site.organizer.experiences.custom-cta')@endif
<aside class="experience-comparebar" data-experience-comparebar hidden aria-label="Selección para comparar"><div><p data-experience-compare-count></p><ul data-experience-compare-items></ul></div><div class="experience-comparebar-actions"><button type="button" class="experience-text-button" data-experience-clear>Limpiar</button><button type="button" class="web-button" data-experience-compare>Comparar experiencias</button></div></aside>
<script type="application/json" data-experience-state>{!! json_encode(['items'=>$packages->items(),'comparison'=>$comparison->all()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>
@include('public-site.organizer.experiences.player')
</div>
@endsection
