@php
$analyticsId=app(\App\Services\Website\WebsiteSettings::class)->ga4();
$analyticsPages=['/'=>'Inicio','/catalogo'=>'Catálogo','/disponibilidad'=>'Disponibilidad','/eventos/solicitar'=>'Solicitar evento','/organiza-tu-evento'=>'Organiza tu evento'];
$analyticsPath='/'.trim(request()->path(),'/');
$analyticsPublic=isset($analyticsPages[$analyticsPath]);
$analyticsPrivateSignals=request()->header('DNT')==='1'||request()->header('Sec-GPC')==='1';
@endphp
@if($analyticsId && $analyticsPublic && !$analyticsPrivateSignals)
<div data-public-analytics data-measurement="{{ $analyticsId }}" data-location="{{ rtrim(config('public-website.canonical_url'),'/').$analyticsPath }}" data-page-title="{{ $analyticsPages[$analyticsPath] }}" data-consent="{{ request()->cookie('psr_analytics') }}">
@if(!request()->cookie('psr_analytics'))<aside class="web-consent" aria-label="Preferencias de privacidad"><p>Con tu permiso usamos analítica para mejorar el sitio. No enviamos tus datos de contacto ni información de pedidos.</p><div><button class="web-button" data-analytics-choice="accepted" type="button">Aceptar analítica</button><button class="web-text-link" data-analytics-choice="declined" type="button">Continuar sin analítica</button></div><a href="/legal/privacy_policy">Aviso de privacidad</a></aside>@else<button class="web-text-link" type="button" data-analytics-choice="{{ request()->cookie('psr_analytics')==='accepted'?'declined':'accepted' }}">{{ request()->cookie('psr_analytics')==='accepted'?'Desactivar':'Activar' }} analítica</button>@endif
</div>
@endif
