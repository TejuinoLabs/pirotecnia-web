<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8"><meta name="csrf-token" content="{{ csrf_token() }}"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>Tu solicitud — San Rafael</title>
    @vite(['resources/css/public-site.css','resources/js/public-site.js','resources/css/request-collaboration.css','resources/js/request-customer.js'])
    <x-public-favicon/>
</head>
<body class="public-site request-catalog">
<x-public-header/>
<main class="shop-shell customer-tracking">
    <header class="tracking-heading">
        <p class="shop-eyebrow">Pirotecnia San Rafael</p>
        <div class="tracking-title-row"><h1>Tu solicitud</h1><span class="tracking-status" data-request-tracking-status role="status">{{ $tracking['status_label'] }}</span></div>
        <p class="tracking-meta"><strong>{{ $tracking['reference'] }}</strong><span title="{{ $tracking['updated']['label'] }}">Actualizada {{ $tracking['updated']['relative'] }}</span></p>
    </header>
    @if(app(\App\Services\PublicCatalog\RequestCollaboration::class)->available())
        @include('components.request-collaboration', ['collaborationStaff'=>false,'collaborationLinkAccess'=>true,'collaborationVerified'=>$collaborationVerified??false,'collaborationCanVerify'=>$collaborationCanVerify??false,'collaborationReadOnly'=>$collaborationReadOnly??false,'collaborationEndpoint'=>url('/pedido/'.$collaborationToken.'/collaboration'),'collaborationEvents'=>url('/pedido/'.$collaborationToken.'/events')])
    @else
        <section class="tracking-fallback"><h2>Estamos atendiendo tu solicitud</h2><p>Aquí podrás consultar las actualizaciones de nuestro equipo.</p></section>
    @endif
    <footer class="tracking-footer"><p>Tu solicitud está sujeta a confirmación del equipo.</p><a href="/catalogo">Volver al catálogo</a></footer>
    <noscript><p>El estado aparece arriba. Activa JavaScript para consultar mensajes y modificar tu carrito.</p></noscript>
</main>
</body>
</html>
