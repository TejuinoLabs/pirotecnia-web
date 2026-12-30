@extends('public-site.platform-layout')
@section('title','Mi solicitud')
@section('private','1')
@section('content')
<div class="web-platform-heading"><a href="{{ route('website.portal',['section'=>'requests']) }}">← Mis solicitudes</a><h1>Tu solicitud EVT-{{ str_pad((string)$record->id,6,'0',STR_PAD_LEFT) }}.</h1><p>{{ \App\Services\Website\WebsitePlatformService::STATUSES[$record->status] ?? 'En atención' }}</p></div><section class="web-surface web-stack"><h2>Información de tu evento</h2><p>{{ $record->details['occasion'] }} · {{ ($record->requested_date?->format('d/m/Y')??'Fecha por definir') }}</p><p>{{ $record->details['municipality'] }} · {{ $record->details['state'] ?? '' }}</p>@if(!empty($record->details['alternative_date']))<p>Alternativa: {{ $record->details['alternative_date'] }}</p>@endif<p>{{ $record->details['notes'] ?? '' }}</p></section>
@include('public-site.partials.quotation',['acceptUrl'=>route('website.customer.accept',$record->id)])
@endsection
