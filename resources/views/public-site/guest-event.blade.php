@extends('public-site.platform-layout')
@section('title','Mi solicitud verificada')
@section('private','1')
@section('content')
<div class="web-platform-heading"><p class="web-eyebrow web-eyebrow--dark">Acceso verificado y temporal</p><h1>Tu solicitud.</h1><p>EVT-{{ str_pad((string)$record->id,6,'0',STR_PAD_LEFT) }} · {{ \App\Services\Website\WebsitePlatformService::STATUSES[$record->status] ?? 'En atención' }}</p></div><section class="web-surface web-stack"><h2>Datos de tu solicitud</h2><p>{{ $record->contact['name'] }}</p><p>Fecha solicitada: {{ ($record->requested_date?->format('d/m/Y')??'Fecha por definir') }}</p><p>{{ $record->details['occasion'] }} · {{ $record->details['municipality'] }}</p><a class="web-text-link web-text-link--dark" href="{{ route('website.guest.contract') }}">Consultar contrato autorizado</a></section>
@include('public-site.partials.quotation',['acceptUrl'=>route('website.guest.accept')])
<form method="post" action="{{ route('website.guest.logout') }}">@csrf<button class="web-button">Cerrar este acceso</button></form>
@endsection
