@props(['cart' => false, 'catalogEnabled' => null])
@php
    $catalogEnabled ??= \Illuminate\Support\Facades\Schema::hasTable('public_catalog_settings') && app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled'];
    $path = '/'.trim(request()->path(), '/');
    $links = [
        ['/', 'Inicio'], ['/#nosotros', 'Nosotros'], ['/#servicios', 'Servicios'],
        ...($catalogEnabled ? [['/catalogo', 'Catálogo']] : []),
        ['/paquetes', 'Experiencias'], ['/galeria', 'Galería'], ['/#contacto', 'Contacto'],
    ];
@endphp
<header class="web-header web-public-header" data-public-header>
    <div class="web-shell web-header__inner web-public-header__inner">
        <a class="web-brand" href="/" aria-label="Pirotecnia San Rafael, inicio"><x-public-logo/></a>
        <button class="web-public-nav-toggle" type="button" data-public-nav-toggle aria-expanded="false" aria-controls="public-navigation" hidden>Menú <span aria-hidden="true">☰</span></button>
        <nav id="public-navigation" class="web-public-nav" aria-label="Navegación principal" data-public-nav>
            @foreach($links as [$href, $label])
                @php($active = ($path !== '/' && $href === $path) || ($href === '/galeria' && str_starts_with($path,'/galeria/')) || ($href === '/catalogo' && str_starts_with($path,'/catalogo/')) || ($href === '/paquetes' && str_starts_with($path,'/paquetes/')) || ($href === '/organiza-tu-evento' && $path === '/eventos/solicitar') || ($href === '/mi-cuenta' && str_starts_with($path, '/mi-cuenta/')) || ($href === '/consultar-evento' && str_starts_with($path, '/consultar-evento/')))
                <a @if($path==='/' && ($href==='/'||str_starts_with($href,'/#'))) data-home-section="{{ $href==='/'?'inicio':substr($href,2) }}" @if($href==='/') aria-current="location" @endif @endif href="{{ $path==='/'&&$href==='/'?'#inicio':($href==='/catalogo'&&$path==='/catalogo'?'#catalogo':$href) }}" @if($active) aria-current="page" @endif @class(['web-public-nav__cta' => $href === '/organiza-tu-evento'])>{{ $label }}</a>
            @endforeach
            <details class="web-public-account" data-public-account><summary><x-public-icon name="user"/><span>Mi evento</span><span aria-hidden="true">⌄</span></summary><div><a href="/disponibilidad" @if($path==='/disponibilidad') aria-current="page" @endif>Consultar disponibilidad</a><a href="/consultar-evento" @if(str_starts_with($path,'/consultar-evento')||str_starts_with($path,'/eventos/seguimiento/')) aria-current="page" @endif>Mi evento</a><a href="/mi-cuenta" @if(str_starts_with($path,'/mi-cuenta')) aria-current="page" @endif>Mi cuenta</a></div></details>
        </nav>
        <a href="/organiza-tu-evento" class="web-public-header-action" @if(in_array($path,['/organiza-tu-evento','/eventos/solicitar'],true)) aria-current="page" @endif>Organiza tu evento</a>
        @if($cart)
            <a class="shop-cart-button web-public-cart" href="#carrito" data-open-cart aria-label="Ver carrito">
                <svg width="29" height="29" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 3h2l3 12h10l3-9H6M9 20h.01M18 20h.01" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span class="shop-sr-only">Mi carrito</span><span class="shop-count" data-cart-count>0</span>
            </a>
        @endif
    </div>
</header>
