@extends('templates.adminlte')
@section('content')
<div class="container py-4"><h1>Eventos autorizados</h1><p>Consulta la operación o gestiona cambios según tus facultades.</p>
@forelse($events as $event)<article class="card p-3 mb-3"><a href="{{ route('events.show',$event->id) }}">Evento #{{ $event->id }} · {{ $event->client_name }}</a><span>{{ $event->event_date }}</span><span>{{ $event->event_address }}</span></article>
@empty<p>No hay eventos autorizados en este rango.</p>@endforelse</div>
@endsection
