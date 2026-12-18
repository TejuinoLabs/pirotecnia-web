<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Aceptar invitación · San Rafael</title>
<style>body{font:1rem system-ui;background:#101935;color:#fff;margin:0;padding:2rem}main{max-width:30rem;margin:3rem auto;padding:2rem;border:1px solid #435384;border-radius:1rem}label,input{display:block}input{box-sizing:border-box;width:100%;padding:.8rem;margin:.5rem 0 1.4rem}button{padding:.8rem 1.5rem;border:0;border-radius:.5rem;background:#ed008c;color:#fff;font:inherit}a{color:#ffaddd}</style></head>
<body><main><h1>Bienvenido, {{ $name }}</h1><p>Establece tu contraseña para usar tu misma cuenta en todas tus funciones.</p>
@if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
<form method="post" action="{{ route('access.invitation.accept', ['invitation' => $id]) }}">@csrf
<input type="hidden" name="token" value="{{ $token }}">
<label for="password">Contraseña nueva (mínimo 12 caracteres)</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="200" required>
<label for="password-confirmation">Confirma la contraseña</label><input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="200" required>
<button type="submit">Aceptar invitación</button></form><p><a href="{{ route('login') }}">Ya tengo acceso</a></p></main></body></html>
