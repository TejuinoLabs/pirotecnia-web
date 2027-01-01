@extends('public-site.platform-layout')
@section('title','Galería de espectáculos y celebraciones')
@section('description','Fotografías y videos de nuestros espectáculos. Encuentra inspiración para tu próxima celebración con Pirotecnia San Rafael.')
@section('main-class','audiovisual-gallery')
@if($hero)@section('image',$hero['image'])@endif
@push('scripts')@vite(['resources/css/portfolio-gallery.css','resources/js/portfolio-gallery.js'])@endpush
@section('content')
<div data-portfolio-gallery data-endpoint="{{ route('organizer.gallery') }}">
<header class="gallery-hero">
    @if($hero)<picture class="gallery-hero__image"><source media="(min-width: 900px)" srcset="{{ $hero['image'] }}?full=1"><img src="{{ $hero['image'] }}" alt="{{ $hero['alt'] }}" width="1600" height="700" fetchpriority="high" decoding="async"></picture>@endif
    <div class="gallery-hero__copy"><p class="gallery-eyebrow">Galería</p><h1>Momentos que se convierten en recuerdos</h1><p>Encuentra inspiración para tu próxima celebración.</p><a class="gallery-secondary" href="#gallery-content" data-gallery-explore>Explorar galería <x-public-icon name="arrow"/></a></div>
</header>
<section id="gallery-content" class="gallery-content" aria-labelledby="gallery-title">
    <div class="gallery-section-heading"><div><p class="gallery-eyebrow">Historias en el cielo</p><h2 id="gallery-title" tabindex="-1">Nuestros espectáculos</h2></div><a class="gallery-text-link" href="{{ route('organizer.packages') }}">Descubre las experiencias <x-public-icon name="arrow"/></a></div>
    @if($hasEvents)
    <form method="get" class="gallery-filters" data-portfolio-filters>
        <nav class="gallery-categories" aria-label="Tipo de celebración">
            <a class="gallery-chip" href="{{ route('organizer.gallery',collect($filters)->except(['event_type_id','page'])->all()) }}" data-gallery-query data-event-type="" @if(empty($filters['event_type_id'])) aria-current="true" @endif>Todos</a>
            @foreach($eventTypes as $type)<a class="gallery-chip" href="{{ route('organizer.gallery',array_replace(collect($filters)->except('page')->all(),['event_type_id'=>$type->id])) }}" data-gallery-query data-event-type="{{ $type->id }}" @if((int)($filters['event_type_id']??0)===$type->id) aria-current="true" @endif>{{ $type->name }}</a>@endforeach
        </nav>
        <input type="hidden" name="event_type_id" value="{{ $filters['event_type_id']??'' }}"><input type="hidden" name="kind" value="{{ $filters['kind']??'' }}">
        @if($years->isNotEmpty()||$categories->isNotEmpty()||$hasFeatured)<details class="gallery-advanced" data-gallery-advanced><summary class="gallery-secondary"><span aria-hidden="true">☷</span> Filtros</summary><div class="gallery-advanced__panel"><div class="gallery-advanced__heading"><h3>Afina tu inspiración</h3><button hidden type="button" class="gallery-icon" data-gallery-filters-close aria-label="Cerrar filtros"><x-public-icon name="close"/></button></div>
            @if($years->isNotEmpty())<label>Año<select name="year"><option value="">Todos los años</option>@foreach($years as $year)<option value="{{ $year }}" @selected((string)($filters['year']??'')===(string)$year)>{{ $year }}</option>@endforeach</select></label>@endif
            @if($categories->isNotEmpty())<label>Categoría<select name="category"><option value="">Todas las categorías</option>@foreach($categories as $category)<option value="{{ $category }}" @selected(($filters['category']??'')===$category)>{{ $category }}</option>@endforeach</select></label>@endif
            @if($hasFeatured)<label class="gallery-check"><input type="checkbox" name="featured" value="1" @checked(!empty($filters['featured']))> Solo destacados</label>@endif
            <a class="gallery-text-link" href="{{ route('organizer.gallery') }}" data-gallery-query data-gallery-clear>Limpiar filtros</a><button class="gallery-secondary" type="submit">Aplicar filtros</button>
        </div></details>@endif
        <nav class="gallery-kind" aria-label="Formato de contenido">@foreach([''=>'Todo','photo'=>'Fotos','video'=>'Videos'] as $kind=>$label)<a href="{{ route('organizer.gallery',array_filter(array_replace(collect($filters)->except('page')->all(),['kind'=>$kind]),fn($v)=>$v!==''&&$v!==null)) }}" data-gallery-query data-kind="{{ $kind }}" @if(($filters['kind']??'')===$kind) aria-current="true" @endif>{{ $label }}</a>@endforeach</nav>
    </form>
    @endif
    <p class="gallery-status" role="status" aria-live="polite" data-portfolio-status></p>
    <div class="gallery-error" role="alert" data-portfolio-error hidden><h3>No pudimos actualizar la galería</h3><p>Revisa tu conexión. Conservamos tus filtros para que puedas volver a intentar.</p><button type="button" class="gallery-secondary" data-portfolio-retry>Reintentar</button></div>
    <div class="gallery-stage"><div class="gallery-skeleton gallery-grid" aria-hidden="true" data-portfolio-loading hidden>@for($i=0;$i<6;$i++)<span></span>@endfor</div><div data-portfolio-results>@include('public-site.organizer.gallery.results')</div></div>
</section>
@include('public-site.organizer.gallery.viewer')
</div>
@endsection
