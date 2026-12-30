<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8"><meta name="csrf-token" content="{{ csrf_token() }}"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>Tu solicitud — San Rafael</title>
    @vite(['resources/css/public-site.css','resources/js/public-site.js','resources/css/request-collaboration.css','resources/js/request-customer.js'])
    <x-public-favicon/>
</head>
<body class="public-site request-catalog">
<header class="tracking-header"><div class="tracking-header-inner"><a class="web-brand" href="/" aria-label="San Rafael, inicio"><x-public-logo/></a><a href="/mi-cuenta">Mi cuenta</a></div></header>
<main class="shop-shell customer-tracking">
    <header class="tracking-heading">
        <p class="shop-eyebrow">Pirotecnia San Rafael</p>
        <div class="tracking-title-row"><h1>Detalle de solicitud</h1><span class="tracking-status" data-request-tracking-status role="status">{{ $tracking['presentation']['title'] ?? $tracking['status_label'] }}</span></div>
        <p class="tracking-meta"><strong>Folio {{ $tracking['reference'] }}</strong>@if(!empty($tracking['created']))<span>Creada {{ $tracking['created']['label'] }}</span>@endif<span data-request-tracking-updated title="{{ $tracking['updated']['label'] }}">Actualizada {{ $tracking['updated']['relative'] }}</span></p>
    </header>
    @if(!empty($tracking['receipt_url']))
        <section class="tracking-fallback" aria-labelledby="tracking-receipt-title"><h2 id="tracking-receipt-title">Tu nota de venta</h2><p>Consulta los productos, importes y datos registrados al finalizar tu compra.</p><a class="shop-button" href="{{ $tracking['receipt_url'] }}" target="_blank" rel="noopener noreferrer">Ver nota de venta</a><p>Desde la nota puedes imprimirla o guardarla como PDF.</p></section>
    @endif
    @if(app(\App\Services\PublicCatalog\RequestCollaboration::class)->available())
        @include('components.request-collaboration', ['collaborationStaff'=>false,'collaborationLinkAccess'=>true,'collaborationVerified'=>$collaborationVerified??false,'collaborationCanVerify'=>$collaborationCanVerify??false,'collaborationReadOnly'=>$collaborationReadOnly??false,'collaborationEndpoint'=>url('/pedido/'.$collaborationToken.'/collaboration'),'collaborationEvents'=>url('/pedido/'.$collaborationToken.'/events')])
    @else
        <section class="tracking-fallback"><h2>Estamos atendiendo tu solicitud</h2><p>Aquí podrás consultar las actualizaciones de nuestro equipo.</p></section>
    @endif
    <details id="tracking-payment" class="tracking-payment"><summary>Pago · {{ $tracking['payment']['label'] ?? 'Por confirmar' }}</summary>
    @if(!empty($tracking['transfer_selected']))
        @if(!empty($tracking['bank_transfer']))
            @include('public-site.partials.bank-transfer', ['transfer'=>$tracking['bank_transfer'],'reference'=>$tracking['reference']])
        @else <section class="tracking-fallback"><h2>Pago por transferencia</h2><p>El equipo te compartirá los datos bancarios. Usa el folio {{ $tracking['reference'] }} como referencia.</p>@include('public-site.partials.transfer-whatsapp',['reference'=>$tracking['reference']])</section> @endif
    @endif
    @if(!empty($tracking['payment_cancellation_notice']))<section class="tracking-fallback"><p>{{ $tracking['payment_cancellation_notice'] }}</p></section>@endif
    @if(!empty($tracking['payment']))<section class="tracking-fallback"><h2>{{ match($tracking['payment']['provider'] ?? 'mercadopago') {'transfer'=>'Pago por transferencia','cash'=>'Pago en efectivo','mercadopago'=>'Pago con Mercado Pago',default=>'Pago registrado'} }}</h2><p>{{ $tracking['payment']['label'] }}</p><p>Importe: ${{ $tracking['payment']['amount_cents']===null?'Por confirmar':\App\Services\Commercial\Fixed::money($tracking['payment']['amount_cents']) }} MXN</p>@if(empty($tracking['closed']) && in_array($tracking['payment']['status'],['ready','created','processing','action_required','failed','unknown']))<form method="post" action="{{ url('/pedido/'.$collaborationToken.'/pago') }}">@csrf<button class="shop-button">Continuar en Mercado Pago</button></form>@endif<p>La confirmación de pago no sustituye la revisión de disponibilidad y entrega.</p></section>@endif
    </details>
    <footer class="tracking-footer"><p>Tu solicitud está sujeta a confirmación del equipo.</p><a href="/catalogo">Volver al catálogo</a></footer>
    <noscript><p>El estado aparece arriba. Activa JavaScript para consultar el historial y la conversación.</p></noscript>
</main>
</body>
</html>
