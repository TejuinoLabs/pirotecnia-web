@extends('public-site.platform-layout')
@section('title','Cotización '.$quote['folio'])
@section('private','1')
@include('public-site.organizer.assets')
@section('content')
<article class="org-quote web-surface web-stack"><header><p class="web-eyebrow web-eyebrow--dark">Pirotecnia San Rafael</p><h1>Cotización {{ $quote['folio'] }}</h1><p>Versión {{ $version->number }} · Válida hasta {{ $version->valid_until->timezone(config('public-website.timezone'))->format('d/m/Y H:i') }}</p></header>
<p>{{ $quote['issuer']['name']??'Pirotecnia San Rafael' }} · {{ $quote['issuer']['phone']??'' }}<br>{{ $quote['issuer']['address']??'' }}</p>
<dl><dt>Cliente</dt><dd>{{ $quote['customer']['name'] }}</dd><dt>Contacto</dt><dd>{{ $quote['customer']['phone'] }} {{ $quote['customer']['email']??'' }}</dd><dt>Evento</dt><dd>{{ $quote['event']['occasion'] }} · {{ $quote['event']['date']??'Fecha por definir' }}</dd><dt>Lugar solicitado</dt><dd>{{ $quote['event']['municipality'] }}, {{ $quote['event']['state'] }} · {{ $quote['event']['venue_name']??'Recinto por definir' }}</dd></dl>
<h2>Descripción comercial</h2><p class="org-preline">{{ $quote['description'] }}</p><table><thead><tr><th>Servicios incluidos</th><th>Importe MXN</th></tr></thead><tbody>@foreach($quote['items'] as $line)<tr><td>{{ $line['description'] }}</td><td>${{ \App\Services\Commercial\Fixed::money($line['amount_cents']) }}</td></tr>@endforeach</tbody></table>
<p>Subtotal: ${{ \App\Services\Commercial\Fixed::money($quote['subtotal_cents']) }} · Descuento autorizado: ${{ \App\Services\Commercial\Fixed::money($quote['discount_cents']) }} · Traslado: ${{ \App\Services\Commercial\Fixed::money($quote['travel_cents']) }}</p><p class="org-quote-total">Total: ${{ \App\Services\Commercial\Fixed::money($quote['total_cents']) }} MXN</p>
<h2>Condiciones comerciales</h2><p class="org-preline">{{ $quote['terms'] }}</p><p>{{ $quote['professional_notice'] }}</p><p>Esta cotización no confirma disponibilidad técnica ni registra un pago. Nuestro equipo revisará las condiciones de contratación y operación.</p>
<div class="org-quote-actions">
@php($public=request()->routeIs('organizer.quote'))
@php($pdfUrl=$public?\Illuminate\Support\Facades\URL::temporarySignedRoute('organizer.quote',\Illuminate\Support\Carbon::createFromTimestamp((int)request('expires')),['version'=>$version->uuid,'pdf'=>1]):route('organizer.admin.quote.view',['version'=>$version->uuid,'pdf'=>1]))
<a class="web-button" href="{{ $pdfUrl }}">Descargar PDF</a><button type="button" class="web-button" onclick="window.print()">Imprimir</button>
@if(!$eligible)<p role="status">{{ $status==='accepted'?'Cotización aceptada. El evento sigue sujeto a validación profesional.':($status==='rejected'?'Se registró el rechazo de la propuesta.':'Esta versión venció o fue sustituida. Solicita la propuesta vigente.') }}</p>
@elseif($public)<form method="post" action="{{ request()->fullUrl() }}" class="web-form">@csrf<input type="hidden" name="uuid" value="{{ (string)\Illuminate\Support\Str::uuid() }}"><label class="web-check"><input type="checkbox" name="consent" value="1" required> Revisé esta versión y sus condiciones. Entiendo que mi respuesta no confirma el evento ni registra un pago.</label><div class="org-actions"><button class="web-button" name="decision" value="accepted">Aceptar propuesta</button><button class="web-button web-button--outline" name="decision" value="rejected">Rechazar propuesta</button></div></form>@else<p>Comparte el enlace autorizado desde la solicitud para que el cliente responda.</p>@endif
</div></article>
@endsection
