@extends('public-site.platform-layout')
@section('title', 'Promociones y beneficios')
@section('private', '1')
@section('content')
    <div class="web-platform-heading">
        <h1>Promociones y beneficios</h1>
        <p>Consulta las ofertas disponibles para mercancía y servicios no regulados.</p>
    </div>
    @include('public-site.partials.promotions', ['placement' => 'section'])
    @if ($identityVerified)
        <section id="verificar" class="web-surface">
            <h2>Tu correo está verificado</h2>
            <p>Los beneficios personales se calculan con los productos de tu carrito. No necesitas volver a capturar tus
                datos durante esta sesión.</p><a class="web-button" href="/catalogo#carrito">Consultar mi carrito</a>
        </section>
    @else<section id="verificar" class="web-surface">
            <h2>Consulta tus beneficios personales</h2>
            <p>Verifica tu correo. Puedes participar como invitado, sin crear una cuenta.</p>
            <form class="web-form" method="post" action="/promociones/codigo">@csrf<label>Correo electrónico<input
                        type="email" name="email" autocomplete="email" required maxlength="255"
                        value="{{ old('email') }}"></label><button class="web-button">Enviar código</button></form>
            @if ($challenge)
                <form class="web-form" method="post" action="/promociones/verificar">@csrf<label>Código de seis
                        dígitos<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}"
                            maxlength="6" required></label><button class="web-button">Verificar correo</button></form>
            @endif
        </section>
    @endif
    <p><a class="web-text-link web-text-link--dark" href="/catalogo">Volver al catálogo</a></p>
@endsection
