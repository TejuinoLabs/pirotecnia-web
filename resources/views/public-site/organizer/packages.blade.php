@extends('public-site.platform-layout')
@section('title','Experiencias y paquetes para tu celebración')
@section('description','Encuentra la experiencia ideal para tu evento. Explora paquetes y solicita una propuesta personalizada con Pirotecnia San Rafael.')
@section('main-class','experience-page')
@if($headerMedia['image'])@section('image',$headerMedia['image'])@endif
@push('scripts')@vite(['resources/css/package-showcase.css','resources/js/package-showcase.js'])@endpush
@section('content')

<div data-package-showcase data-endpoint="{{ route('organizer.packages') }}">
<header class="experience-hero {{ $headerMedia['image']?'experience-hero--media':'' }}">
@if($headerMedia['image'])<div class="experience-hero__media" data-experience-image><img src="{{ $headerMedia['image'] }}" alt="{{ $headerMedia['alt'] }}" @if(!empty($headerMedia['srcset'])) srcset="{{ $headerMedia['srcset'] }}" sizes="(max-width: 768px) 100vw, 1440px" @endif width="1440" height="640" fetchpriority="high"><span class="experience-image-fallback" data-image-fallback hidden><x-public-icon/></span></div>@endif
<div class="experience-hero__copy"><p class="experience-eyebrow">Celebra con San Rafael</p><h1>{{ $editorial['hero_title'] }}</h1><p>{{ $editorial['hero_description'] }}</p><div class="experience-hero-actions"><a class="web-button" href="#experiences-results">{{ $editorial['explore_label'] }} <x-public-icon name="arrow"/></a><a class="experience-button-secondary" href="{{ route('organizer.form') }}">{{ $editorial['organize_label'] }}</a></div>
@if($headerMedia['video'])<button type="button" hidden class="experience-button-secondary" data-experience-video data-video-src="{{ $headerMedia['video']['embed'] }}" data-video-provider="{{ $headerMedia['video']['provider'] }}" data-video-link="{{ $headerMedia['video']['url'] }}" data-video-title="Conoce nuestras experiencias"><x-public-icon name="play"/>Ver presentación</button>@endif
</div></header>
@if($hasPackages)<div class="experience-filterbar"><nav class="experience-filters" aria-label="Filtrar por tipo de evento" data-experience-filters><a data-experience-filter data-experience-type="" href="{{ route('organizer.packages') }}" @if(!$activeType) aria-current="true" @endif>Todas</a>@foreach($eventTypes as $type)<a data-experience-filter data-experience-type="{{ $type->id }}" href="{{ route('organizer.packages',['category'=>$type->slug]) }}" @if((int)$activeType===$type->id) aria-current="true" @endif>{{ $type->name }}</a>@endforeach</nav>
<details class="experience-all-categories"><summary>Ver categorías</summary><nav aria-label="Todas las categorías"><a href="{{ route('organizer.packages') }}">Todas las experiencias</a>@foreach($eventTypes as $type)<a href="{{ route('organizer.packages',['category'=>$type->slug]) }}">{{ $type->name }}</a>@endforeach</nav></details></div>@endif
<div class="experience-catalog-secondary">@if($catalogPdfAvailable)<a class="experience-link" href="{{ route('organizer.experiences.pdf') }}">Descargar catálogo comercial PDF <x-public-icon name="arrow"/></a>@else<span>Catálogo PDF no disponible por el momento</span>@endif</div>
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
