@extends('public-site.platform-layout')
@section('title','Consultar mi evento')
@section('private','1')
@section('content')
<div class="web-platform-heading"><p class="web-eyebrow web-eyebrow--dark">Acceso privado</p><h1>Consulta tu evento.</h1><p>Utiliza la referencia de tu solicitud y el correo registrado. Te enviaremos un código temporal para verificar el acceso.</p></div>
<form method="post" action="{{ route('website.guest.send') }}" class="web-form web-surface">@csrf<label>Referencia de seguimiento<input name="reference" maxlength="40" value="{{ old('reference',request('reference')) }}" placeholder="EVT-000001" required></label><label>Correo registrado<input type="email" name="email" autocomplete="email" maxlength="255" value="{{ old('email') }}" required></label><button class="web-button" type="submit">Solicitar código</button></form>
@if($challenge)<form method="post" action="{{ route('website.guest.verify') }}" class="web-form web-surface">@csrf<label>Código de seis dígitos<input name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label><p>El código vence en diez minutos y se puede usar una sola vez. Tienes hasta cinco intentos.</p><button class="web-button">Verificar y continuar</button></form>@endif
<p>¿Ya tienes cuenta? <a class="web-text-link web-text-link--dark" href="{{ route('website.portal') }}">Entrar a mi cuenta</a></p>
@endsection
