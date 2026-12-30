@extends('public-site.platform-layout')
@section('title','Galería de eventos')
@section('description','Explora fotografías y videos autorizados de nuestros espectáculos y encuentra inspiración para tu evento.')
@include('public-site.organizer.assets')
@section('content')
<header class="web-platform-heading"><p class="web-eyebrow web-eyebrow--dark">Portafolio audiovisual</p><h1>Momentos que se convierten en recuerdos.</h1><p>Explora nuestros espectáculos y comparte con nosotros la experiencia que te inspira.</p><a class="web-button" href="{{ route('organizer.form') }}">Organiza tu evento</a></header>
<form class="org-filter" method="get"><label>Tipo de evento<select name="event_type_id"><option value="">Todos</option>@foreach($eventTypes as $t)<option value="{{ $t->id }}" @selected((string)request('event_type_id')===(string)$t->id)>{{ $t->name }}</option>@endforeach</select></label><label>Categoría<select name="category"><option value="">Todas</option>@foreach($categories as $category)<option @selected(request('category')===$category)>{{ $category }}</option>@endforeach</select></label><label>Año<input type="number" name="year" min="1900" max="2200" value="{{ request('year') }}"></label><label class="web-check"><input type="checkbox" name="featured" value="1" @checked(request()->boolean('featured'))> Destacados</label><button class="web-button">Filtrar</button></form>
<div class="org-card-grid">@forelse($events as $entry)@include('public-site.organizer.portfolio-card',['entry'=>$entry])@empty<p>El equipo está preparando las publicaciones autorizadas. <a href="{{ route('organizer.form') }}">Cuéntanos tu idea.</a></p>@endforelse</div>{{ $events->links() }}
@endsection
