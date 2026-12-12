<!DOCTYPE html>
<html lang="es-MX"><head><meta charset="utf-8"><meta name="csrf-token" content="{{ csrf_token() }}"><meta name="viewport" content="width=device-width, initial-scale=1"><title>@yield('title') | Pirotecnia San Rafael</title>@hasSection('private')<meta name="robots" content="noindex,nofollow">@else @php($seo=app(\App\Http\Controllers\Website\WebsitePageController::class)->seo(app(\App\Services\Website\PublicWebsiteService::class)->published(), '/'.request()->path(), trim($__env->yieldContent('title')).' | Pirotecnia San Rafael')) @include('public-site.partials.seo') @endif @vite(['resources/css/public-site.css','resources/js/public-site.js'])    <x-public-favicon/>
</head>
<body class="public-site"><a class="web-skip" href="#contenido">Ir al contenido</a><x-public-header/><main id="contenido" class="web-shell web-platform" tabindex="-1">@if(session('status'))<p class="web-notice" role="status">{{ session('status') }}</p>@endif
@if($errors->any())<div class="web-errors" role="alert"><h2>Revisa los datos</h2><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@yield('content')</main><footer class="web-footer"><div class="web-shell"><p>© {{ now('America/Mexico_City')->year }} Pirotecnia San Rafael</p><a href="/#contacto">Contacto</a></div></footer>@include('public-site.partials.analytics')
</body></html>
