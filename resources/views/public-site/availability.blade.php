@extends('public-site.platform-layout')
@section('title','Disponibilidad de fechas')
@push('scripts') @vite('resources/js/event-organizer.js') @endpush
@section('content')
<div class="web-platform-heading"><p class="web-eyebrow web-eyebrow--dark">Planea tu celebración</p><h1>Consulta una fecha.</h1><p>Disponibilidad actualizada con los eventos registrados en el sistema. Los eventos cancelados o rechazados liberan la fecha. La fecha se confirma después de evaluar las condiciones de tu evento.</p></div>
@php
    $offset = $month->dayOfWeekIso - 1;
    $cells = (int) (ceil(($offset + $month->daysInMonth) / 7) * 7);
    $weekdays = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
    $states = ['green' => 'Abierto a solicitudes', 'yellow' => 'Disponibilidad limitada', 'red' => 'Consultar disponibilidad', 'gray' => 'Fecha pasada'];
@endphp
<section class="web-month" aria-labelledby="calendar-month" data-org-availability data-month="{{ $month->format('Y-m') }}" data-endpoint="{{ route('website.availability.data') }}">
    <header class="web-month-toolbar">
        <nav aria-label="Cambiar mes" class="web-month-nav">
            <a class="web-month-arrow" aria-label="Mes anterior" rel="prev" href="{{ route('website.availability',['month'=>$month->copy()->subMonth()->format('Y-m')]) }}">←</a>
            <h2 id="calendar-month">{{ $month->copy()->locale('es')->translatedFormat('F Y') }}</h2>
            <a class="web-month-arrow" aria-label="Mes siguiente" rel="next" href="{{ route('website.availability',['month'=>$month->copy()->addMonth()->format('Y-m')]) }}">→</a>
        </nav>
        <form method="get" class="web-form web-month-picker">
            <label for="calendar-picker">Ir a un mes<input id="calendar-picker" type="month" name="month" value="{{ $month->format('Y-m') }}" required></label>
            <button class="web-button" type="submit">Ver mes</button>
        </form>
    </header>
    <table class="web-month-table" aria-labelledby="calendar-month" aria-describedby="calendar-help">
        <thead><tr>@foreach($weekdays as $weekday)<th scope="col"><abbr title="{{ $weekday }}">{{ mb_substr($weekday, 0, 3) }}</abbr></th>@endforeach</tr></thead>
        <tbody>
        @for($cell = 0; $cell < $cells; $cell++)
            @if($cell % 7 === 0)<tr>@endif
            @php
                $day = $cell - $offset + 1;
            @endphp
            @if($day < 1 || $day > $month->daysInMonth)
                <td class="web-month-empty"></td>
            @else
                @php
                    $date = $month->copy()->day($day);
                    $record = $availability[$date->toDateString()];
                    $today = $date->isToday();
                    $label = $date->copy()->locale('es')->translatedFormat('l j \\d\\e F Y').'. '.$record['label'].($today ? '. Hoy' : '');
                @endphp
                <td class="web-month-cell web-month-cell--{{ $record['state'] }}{{ $today ? ' web-month-cell--today' : '' }}" data-date="{{ $date->toDateString() }}">
                    @if($record['state'] !== 'gray')<a class="web-month-date" href="{{ route('website.event-request',['date'=>$date->toDateString()]) }}" aria-label="{{ $label }}. Solicitar esta fecha" @if($today) aria-current="date" @endif>
                    @else<span class="web-month-date" aria-label="{{ $label }}" @if($today) aria-current="date" @endif>@endif
                        <time datetime="{{ $date->toDateString() }}">{{ $day }}</time>
                        <span class="web-month-status" aria-hidden="true"><i></i><span>{{ $record['label'] }}</span></span>
                    @if($record['state'] !== 'gray')</a>@else</span>@endif
                </td>
            @endif
            @if($cell % 7 === 6)</tr>@endif
        @endfor
        </tbody>
    </table>
    <ul class="web-month-legend" aria-label="Significado de los estados">
        @foreach($states as $state => $label)<li class="web-month-cell--{{ $state }}"><span class="web-month-status"><i aria-hidden="true"></i>{{ $label }}</span></li>@endforeach
        <li><span class="web-month-today-key">Hoy</span></li>
    </ul>
</section>
<p id="calendar-help" class="web-notice">Selecciona un día para solicitar información. Puedes solicitar cualquier fecha futura, incluso cuando aparece «Consultar disponibilidad». El color es orientativo; seleccionar una fecha no crea una reserva.</p>
<a class="web-button" href="{{ route('website.event-request') }}">Solicitar información para mi evento</a>
@endsection
