@extends('public-site.platform-layout')
@section('title','Disponibilidad de fechas')
@section('content')
<div class="web-platform-heading"><p class="web-eyebrow web-eyebrow--dark">Planea tu celebración</p><h1>Consulta una fecha.</h1><p>Disponibilidad aproximada para recibir solicitudes. La fecha se confirma después de evaluar las condiciones de tu evento.</p></div>
<form method="get" class="web-form web-calendar-filter"><label>Mes<input type="month" name="month" value="{{ $month->format('Y-m') }}" required></label><button class="web-button" type="submit">Consultar</button></form>
<nav class="web-calendar-filter" aria-label="Cambiar mes"><a class="web-text-link web-text-link--dark" href="{{ route('website.availability',['month'=>$month->copy()->subMonth()->format('Y-m')]) }}">← Mes anterior</a><a class="web-text-link web-text-link--dark" href="{{ route('website.availability',['month'=>$month->copy()->addMonth()->format('Y-m')]) }}">Mes siguiente →</a></nav>
<section aria-label="Calendario de disponibilidad" class="web-calendar-grid">
@for($day = 1; $day <= $month->daysInMonth; $day++)
@php($date = $month->copy()->day($day)) @php($record = $availability[$date->toDateString()])
<article class="web-surface web-calendar-day web-calendar-day--{{ $record['state'] }}"><time datetime="{{ $date->toDateString() }}">{{ $date->locale('es')->translatedFormat('l d') }}</time><p class="web-date-state"><span aria-hidden="true">●</span> {{ $record['label'] }}</p>@if($record['state']!=='gray')<a href="{{ route('website.event-request',['date'=>$date->toDateString()]) }}">Solicitar esta fecha</a>@endif</article>
@endfor
</section><p class="web-notice">Puedes solicitar cualquier fecha futura, incluso cuando aparece «Consultar disponibilidad». El color es orientativo; seleccionar una fecha no crea una reserva.</p><a class="web-button" href="{{ route('website.event-request') }}">Solicitar información para mi evento</a>
@endsection
