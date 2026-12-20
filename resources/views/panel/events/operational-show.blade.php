@extends('templates.adminlte')
@section('content')
<div class="container py-4"><a href="{{ route('events.index') }}">Volver a eventos</a><h1>Evento #{{ $event->id }}</h1><p>{{ $event->client_name }} · {{ $event->event_date }}</p><p>{{ $event->event_address }}</p>
<a class="btn btn-primary" href="{{ url('/panel/events/'.$event->id.'/changes') }}">Cambios y autorizaciones</a>
<a class="btn btn-outline-primary" href="{{ url('/panel/events/'.$event->id.'/technician-sheet') }}">Hoja técnica</a></div>
@endsection
