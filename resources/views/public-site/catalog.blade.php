<!DOCTYPE html>
<html lang="es-MX">
@php($transfer=app(\App\Services\PublicCatalog\PublicCatalogService::class)->bankTransferInstructions())
@php($deliverySettings=app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings())
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Catálogo de productos — Pirotecnia San Rafael</title>
    @php($seo=app(\App\Http\Controllers\Website\WebsitePageController::class)->seo(app(\App\Services\Website\PublicWebsiteService::class)->published(),'/catalogo','Catálogo | Pirotecnia San Rafael'))
    @include('public-site.partials.seo')
    @vite(['resources/css/public-site.css', 'resources/js/public-catalog.js', 'resources/css/product-content.css'])
    <x-public-favicon/>
</head>
<body class="public-site request-catalog">
<a class="web-skip" href="#shop-main">Ir al contenido</a>
<x-public-header :cart="$catalog['requests_enabled']" :catalog-enabled="true"/>
<script type="application/json" data-public-cart-context>{!! json_encode(['account'=>auth()->id(),'request'=>$revisionContext??null], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
<div class="shop-shell">
    <main id="shop-main">
        @if(!($revisionContext??null) && ($personalCatalogs??collect())->isNotEmpty())
        <aside class="shop-revision-banner" aria-label="Tus catálogos habilitados"><strong>Tienes familias adicionales habilitadas</strong><p>Abre el catálogo de tu solicitud para agregar esos productos.</p>@foreach($personalCatalogs as $personal)<a href="{{ url('/catalogo').'?pedido='.$personal->id }}">Abrir catálogo de {{ $personal->reference }}</a>@endforeach</aside>
        @endif

        @if($revisionContext??null)<aside class="shop-revision-banner"><strong>Estás modificando la solicitud {{ $revisionContext['draft']['reference'] }}</strong><p>Tus cambios son un borrador. El equipo los recibirá cuando vuelvas a enviar la solicitud.</p><p data-draft-save-status role="status">Recuperando tu borrador…</p><a href="{{ $revisionContext['tracking'] }}">Volver al seguimiento</a><button type="button" data-cancel-request-draft>Cancelar modificaciones</button></aside>
        <section class="shop-revision-conflict" data-draft-conflict hidden role="alert"><h2>Hay una actualización que debes revisar</h2><p>Tu carrito y tus datos se conservaron. Compara la actualización antes de volver a enviar.</p><details><summary>Ver selección actualizada</summary><ul data-draft-remote-items></ul></details><button type="button" data-draft-keep>Conservar mi carrito y continuar</button><button type="button" data-draft-remote>Usar carrito y datos actualizados</button></section>@endif
        <section data-shop-panel="catalogo" aria-labelledby="catalog-title"><div data-catalog-browser><span hidden data-public-eligibility="{{ json_encode($catalog['requestable_presentations']) }}"></span>
            <div class="shop-page-heading"><div><p class="shop-eyebrow">Conoce nuestros productos</p><h1 id="catalog-title" tabindex="-1">Catálogo de productos</h1>@if($catalog['pricing']['personalized'] ?? false)<p class="shop-note" role="status">Precios de {{ $catalog['pricing']['label'] }} · Tarifa habilitada para tu cuenta</p>@endif<p>Consulta las presentaciones y la información revisada de nuestros productos.</p></div><span class="shop-note">{{ ($revisionContext??null) ? 'Catálogo de tu solicitud' : 'Catálogo informativo' }}</span></div>
            <div class="shop-toolbar shop-toolbar--drawer">
                <form method="get" class="shop-search" role="search" data-catalog-search><label for="catalog-search" class="shop-sr-only">Buscar productos</label><input id="catalog-search" type="search" name="q" value="{{ request('q') }}" maxlength="100" placeholder="Busca por nombre o como lo conoces">@foreach(['tipo','min_price','max_price'] as $filter)@if(request()->filled($filter))<input type="hidden" name="{{ $filter }}" value="{{ request($filter) }}">@endif @endforeach<button class="shop-button" type="submit">Buscar</button></form>
                <button type="button" class="shop-filter-toggle" data-open-filters aria-controls="catalog-filters" aria-haspopup="dialog"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 7h16M4 17h16M8 4v6m8 4v6" stroke-linecap="round"/></svg>Filtros @if(collect(request()->only('tipo','min_price','max_price'))->filter(fn($v)=>$v!==null&&$v!=='')->isNotEmpty())<span class="shop-filter-count">{{ collect(request()->only('tipo','min_price','max_price'))->filter(fn($v)=>$v!==null&&$v!=='')->count() }}</span>@endif</button>
            </div>
            <dialog id="catalog-filters" class="shop-filter-drawer" aria-labelledby="catalog-filters-title" data-filter-drawer>
                <header><div><p class="shop-eyebrow">Encuentra lo que buscas</p><h2 id="catalog-filters-title">Filtros</h2></div><button type="button" data-close-filters aria-label="Cerrar filtros">×</button></header>
                <form method="get" data-catalog-filters><input type="hidden" name="q" value="{{ request('q') }}">
                    <div class="shop-filter-fields"><fieldset><legend>Precio público (MXN)</legend><div class="shop-price-range"><label>Desde<input name="min_price" type="number" inputmode="decimal" step="0.01" min="0" max="999999999.99" placeholder="Sin mínimo" value="{{ request('min_price') }}"></label><label>Hasta<input name="max_price" type="number" inputmode="decimal" step="0.01" min="0" max="999999999.99" placeholder="Sin máximo" value="{{ request('max_price') }}"></label></div><p>Al indicar un rango se muestran las presentaciones con precio público registrado.</p></fieldset>
                    <label>Tipo de producto<select name="tipo" @disabled($catalog['filters']['types']->isEmpty())><option value="">{{ $catalog['filters']['types']->isEmpty() ? 'Sin tipos configurados' : 'Todos los productos' }}</option>@foreach($catalog['filters']['types'] as $type)<option value="{{ $type->id }}" @selected((string)request('tipo') === (string)$type->id)>{{ $type->name }}</option>@endforeach</select></label>
                    </div>
                    <footer><a href="/catalogo" class="shop-text-link">Limpiar filtros</a><button class="shop-button" type="submit">Aplicar filtros</button></footer>
                </form>
            </dialog>
            <div class="shop-result-bar"><p>{{ $catalog['products']->total() }} {{ $catalog['products']->total() === 1 ? 'producto' : 'productos' }}</p><div class="shop-active-filters" aria-label="Filtros activos">
                @if(request('q'))<a href="{{ '/catalogo?'.http_build_query(request()->except('q', 'page')) }}" aria-label="Quitar búsqueda {{ request('q') }}">{{ request('q') }} <span aria-hidden="true">×</span></a>@endif
                @if(request('tipo') && ($selectedType = $catalog['filters']['types']->firstWhere('id', request('tipo'))))<a href="{{ '/catalogo?'.http_build_query(request()->except('tipo', 'page')) }}" aria-label="Quitar filtro {{ $selectedType->name }}">{{ $selectedType->name }} <span aria-hidden="true">×</span></a>@endif
                @foreach(['min_price'=>'Desde','max_price'=>'Hasta'] as $filter=>$label)@if(request()->filled($filter))<a href="{{ '/catalogo?'.http_build_query(request()->except($filter,'page')) }}" aria-label="Quitar precio {{ $label }}">{{ $label }} ${{ request($filter) }} <span aria-hidden="true">×</span></a>@endif @endforeach
                @if(request()->filled('q') || request()->filled('tipo') || request()->filled('min_price') || request()->filled('max_price'))<a class="shop-clear-filters" href="/catalogo">Limpiar filtros</a>@endif
            </div></div>
            <div class="shop-products" data-product-content-view>
                @forelse($catalog['products'] as $product)
                <article class="shop-product">
                    @if($product['commercial_url'] ?? null)<a class="shop-product__media shop-product__media-link" href="{{ $product['commercial_url'] }}" aria-label="Ver producto: {{ $product['name'] }}">@else<div class="shop-product__media">@endif
                        @if($product['image_url'])<img src="{{ $product['image_url'] }}" alt="{{ $product['name'] }}" loading="lazy" width="320" height="220" onerror="this.hidden=true">@else<svg width="56" height="56" viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m8 15 16-8 16 8v20l-16 8-16-8V15Zm0 0 16 8 16-8M24 23v20M16 11l16 8v9"/></svg><span>Fotografía no disponible</span>@endif
                    @if($product['commercial_url'] ?? null)</a>@else</div>@endif
                    <div class="shop-product__body">
                        <div class="shop-product__families">@foreach($product['families'] as $family)<span>{{ $family }}</span>@endforeach</div>
                        <h2>@if($product['commercial_url'] ?? null)<a href="{{ $product['commercial_url'] }}">{{ $product['name'] }}</a>@else{{ $product['name'] }}@endif</h2>
                        @if($product['description'])<p class="shop-product__description">{{ $product['description'] }}</p>@endif
                        @if($product['commercial_url'] ?? null)<div class="shop-product__explore">
                            <a class="shop-product__detail" href="{{ $product['commercial_url'] }}" aria-label="Ver producto: {{ $product['name'] }}">Ver producto <span aria-hidden="true">→</span></a>
                            @if($video = $product['public_video'] ?? null)<a class="shop-product__video" href="{{ $product['commercial_url'] }}#product-videos" data-product-video="{{ $video['embed'] }}" data-product-provider="{{ $video['provider'] }}" data-product-url="{{ $video['url'] }}" data-product-title="{{ $product['name'].' · '.$video['title'] }}" aria-label="Ver video de {{ $product['name'] }}"><span aria-hidden="true">▶</span> Ver video</a>@endif
                        </div>@endif
                        <label>Presentación<select class="public-presentation">@foreach($product['presentations'] as $presentation)<option value="{{ $presentation['id'] }}" data-price="{{ $presentation['price'] }}" data-name="{{ $product['name'].' · '.$presentation['name'] }}">{{ $presentation['name'] }}</option>@endforeach</select></label>
                        <p class="shop-product__price" data-product-price>@if($product['presentations']->first()){{ $product['presentations']->first()['price'] === null ? 'Precio por confirmar' : '$'.$product['presentations']->first()['price'].' MXN' }}@else
                            Sin presentaciones disponibles
                        @endif</p>
                        @if($product['can_request'])<div class="shop-product-quantity" data-product-quantity hidden><button type="button" data-public-less aria-label="Disminuir una unidad">−</button><output data-public-quantity aria-live="polite"></output><button type="button" data-public-more aria-label="Aumentar una unidad">+</button></div><button class="shop-button shop-button--wide" type="button" data-public-add @disabled($product['presentations']->isEmpty())>Agregar al carrito <span aria-hidden="true">＋</span></button>@else<p class="shop-field-help">Información de referencia. Este artículo no admite pedidos desde el sitio.</p>@endif
                    </div>
                </article>
                @empty<div class="shop-empty"><h2>No encontramos productos</h2><p>Prueba con otro nombre o consulta el catálogo completo.</p><a class="shop-button" href="/catalogo">Ver todos los productos</a></div>@endforelse
                @include('components.product-media-dialog')
            </div>
            <div class="shop-pagination">{{ $catalog['products']->withQueryString()->links('public-site.partials.pagination') }}</div>
            <p class="shop-disclaimer">La información publicada no sustituye la revisión de seguridad ni las autorizaciones aplicables.</p></div>
        </section>
        @if($catalog['requests_enabled'])<section data-shop-panel="carrito" aria-labelledby="cart-title" hidden>
            <div class="shop-page-heading"><div><p class="shop-eyebrow">Tu selección</p><h1 id="cart-title" tabindex="-1">Mi carrito</h1><p>Revisa las presentaciones y cantidades antes de continuar.</p></div><a href="#catalogo" class="shop-text-link">← Seguir eligiendo productos</a></div>
            <p class="shop-field-help" data-cart-save-status role="status" aria-live="polite">El carrito se guarda automáticamente.</p><div class="shop-checkout-layout"><div data-request-cart></div><aside class="shop-summary" data-cart-summary aria-label="Resumen del carrito">
                <h2>Resumen de tu solicitud</h2>
                <div data-public-summary aria-live="polite"></div>
                <section class="shop-summary__benefits" data-promotion-summary aria-labelledby="cart-promotions-title">
                    <h3 id="cart-promotions-title">Promociones</h3>
                    <details class="shop-summary__disclosure">
                        <summary>Aplicar código promocional</summary>
                        <div class="shop-summary__disclosure-body">
                            <label for="catalog-promotion-code">Código promocional</label>
                            <div class="shop-promotion-code"><input id="catalog-promotion-code" class="shop-input" data-promotion-code maxlength="40" autocomplete="off" enterkeyhint="done" aria-describedby="catalog-promotion-code-status"><button type="button" class="shop-button" data-apply-promotion>Aplicar promoción</button></div>
                            <p id="catalog-promotion-code-status" class="shop-field-help" data-promotion-code-status role="status">Confirma con Enter o Aplicar promoción. Para retirarlo, borra el código y confirma.</p>
                        </div>
                    </details>
                    <p class="shop-field-help shop-summary__promotion-status" data-promotion-result role="status">Los descuentos se muestran en el resumen.</p>
                    <details class="shop-summary__disclosure shop-summary__personal-benefits">
                        <summary>Beneficios para clientes</summary>
                        <div class="shop-summary__disclosure-body"><p class="shop-field-help">Verifica tu correo para consultar beneficios personales.</p><a class="web-text-link web-text-link--dark" href="/promociones">Verificar mi correo <span aria-hidden="true">→</span></a></div>
                    </details>
                </section>
                <div class="shop-summary__actions">
                    @if($revisionContext??null)
                        <p class="shop-field-help" data-existing-customer-summary></p>
                        <button type="submit" form="public-request-form" class="shop-button shop-button--wide" data-checkout-link>Volver a enviar solicitud</button>
                        <a href="#datos" class="shop-text-link">Revisar o actualizar mis datos</a>
                    @else
                        <a href="#datos" class="shop-button shop-button--wide" data-checkout-link>Continuar con mis datos <span aria-hidden="true">→</span></a>
                    @endif
                    <p class="shop-summary__footnote">Solicitud sujeta a confirmación. No se realiza ningún cobro.</p>
                </div>
            </aside></div>
        </section>
        <section data-shop-panel="datos" aria-labelledby="checkout-title" hidden>
            <div class="shop-page-heading"><div><p class="shop-eyebrow">Datos de contacto</p><h1 id="checkout-title" tabindex="-1">Tus datos y dirección de envío</h1><p>{{ ($revisionContext??null) ? 'Conservamos los datos que ya nos compartiste. Actualiza únicamente lo necesario.' : 'Déjanos tus datos para revisar la solicitud y coordinar la entrega contigo.' }}</p></div><a href="#carrito" class="shop-text-link">← Volver al carrito</a></div>
            <div class="shop-checkout-layout">
                <form id="public-request-form" data-public-request class="shop-form">
                    <input type="hidden" name="request_id" value="{{ (string) Str::uuid() }}">
                    <fieldset><legend>¿A quién contactamos?</legend><label>Nombre completo <span aria-hidden="true">*</span><input name="name" required maxlength="255" autocomplete="name"></label><div class="shop-form__row"><label>Teléfono <span aria-hidden="true">*</span><input name="phone" type="tel" required maxlength="100" autocomplete="tel"></label><label>Correo electrónico <span class="shop-optional">Opcional</span><input name="email" type="email" maxlength="255" autocomplete="email"></label></div></fieldset>
                    <fieldset><legend>¿A dónde lo necesitas?</legend><label>Dirección completa <span aria-hidden="true">*</span><textarea name="address" required maxlength="255" rows="3" autocomplete="street-address" placeholder="Calle, número, colonia, municipio y estado"></textarea></label><label>Referencias de la dirección <span class="shop-optional">Opcional</span><textarea name="address_references" maxlength="500" rows="2" placeholder="Entre calles o indicaciones para localizar el domicilio"></textarea></label>
                    <label>Forma de entrega<select name="delivery_method" required data-rapid-fee="{{ $deliverySettings['rapid_fee'] }}" data-scheduled-fee="{{ $deliverySettings['scheduled_fee'] }}">
                        <option value="pickup">Recoger en sucursal</option>@if($revisionContext??null)<option value="legacy">Envío previamente solicitado</option>@endif
                        @if($catalog['delivery_enabled'])<option value="rapid">Envío a domicilio rápido · ${{ $deliverySettings['rapid_fee'] }} MXN</option><option value="scheduled">Envío a domicilio programado · ${{ $deliverySettings['scheduled_fee'] }} MXN</option>@endif
                    </select></label><input type="hidden" name="delivery" value="0"><p class="shop-field-help">El envío programado se organiza según la ruta de entrega de la empresa. Te confirmaremos el horario. El envío rápido está sujeto a disponibilidad y cobertura.</p>

                    </fieldset>
                    <fieldset><legend>¿Cómo prefieres pagar?</legend><label>Método de pago<select name="payment_method" required><option value="cash">Efectivo</option><option value="transfer">Transferencia</option><option value="mercadopago" @disabled(!app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->enabled())>Mercado Pago</option></select></label><p class="shop-field-help">Efectivo y transferencia se confirman con nuestro equipo. Con Mercado Pago continuarás a su sitio para completar el pago, si todos los precios están definidos.</p></fieldset><div data-transfer-selection hidden>
                        @if($transfer) @include('public-site.partials.bank-transfer', ['transfer'=>$transfer,'reference'=>null])
                        @else <p>El equipo te compartirá los datos bancarios para realizar tu transferencia.</p>@include('public-site.partials.transfer-whatsapp',['reference'=>null]) @endif
                    </div>
                    <label>¿Quieres comentarnos algo? <span class="shop-optional">Opcional</span><textarea name="notes" maxlength="1000" rows="3" placeholder="Por ejemplo, la fecha en que necesitas los productos"></textarea></label>
                    <label class="shop-checkbox"><input type="checkbox" name="privacy_consent" required><span>Acepto el tratamiento de mis datos para atender esta solicitud. <a href="/legal/privacy_policy" target="_blank" rel="noopener">Aviso de privacidad</a>.</span></label>
                    <p data-request-error role="alert" tabindex="-1" hidden></p><button type="submit" class="shop-button shop-button--wide">{{ ($revisionContext??null) ? 'Volver a enviar solicitud' : 'Enviar mi solicitud' }} <span aria-hidden="true">→</span></button>@if(!($revisionContext??null)&&app(\App\Services\PublicCatalog\RequestCollaboration::class)->available())<button type="submit" name="assistance" class="shop-button shop-button--wide">Solicitar ayuda con este borrador</button><p class="shop-field-help">Al solicitar ayuda compartes únicamente este borrador con el equipo. Proporciona tu correo para verificar el acceso.</p>@endif<p class="shop-field-help">Te contactaremos para confirmar disponibilidad, precios pendientes y condiciones de envío. Si eliges Mercado Pago, te dirigiremos a su checkout. El pago no sustituye la revisión de disponibilidad y entrega.</p>
                </form>
                <aside class="shop-summary" aria-label="Tu selección"><h2>Tu solicitud</h2><div data-checkout-items></div><div data-public-summary aria-live="polite"></div><a class="shop-text-link" href="#carrito">Editar productos o cantidades</a><p class="shop-summary__footnote">La solicitud está sujeta a revisión de disponibilidad y autorizaciones aplicables.</p></aside>
            </div>
        </section>
        <section data-shop-panel="confirmacion" class="shop-success" aria-labelledby="success-title" hidden><span class="shop-success__icon" aria-hidden="true">✓</span><p class="shop-eyebrow">Recibimos tu selección</p><h1 id="success-title" tabindex="-1">¡Solicitud enviada!</h1><p>Nuestro equipo revisará tu solicitud y te contactará.</p><p class="shop-reference" data-request-reference></p><div data-transfer-confirmation hidden>
            @if($transfer) @include('public-site.partials.bank-transfer', ['transfer'=>$transfer,'reference'=>null])
            @else <p>El equipo te compartirá los datos bancarios. Conserva el folio de tu pedido como referencia.</p>@include('public-site.partials.transfer-whatsapp',['reference'=>null]) @endif
        </div><div class="shop-tracking-save"><h2>Guarda tu enlace de seguimiento</h2><p>Es importante conservarlo para dar seguimiento o actualizar tu pedido. El enlace es privado: quien lo tenga podrá acceder a tu solicitud.</p><div class="shop-confirmation-actions"><button type="button" class="shop-button" data-copy-tracking hidden>Copiar enlace de seguimiento</button><a class="shop-button shop-button--secondary" data-tracking-link hidden>Dar seguimiento a mi pedido</a></div><p class="shop-field-help" data-copy-tracking-status role="status" aria-live="polite"></p><label class="shop-field-help" data-copy-tracking-fallback hidden>Enlace de seguimiento<input type="url" readonly data-copy-tracking-value aria-label="Enlace de seguimiento para copiar"></label></div><p class="shop-field-help" data-request-result role="status"></p><a href="#catalogo" class="shop-text-link">Volver al catálogo</a></section>
        @endif
    @include('public-site.partials.promotions',['placement'=>'product'])</main>
    <footer class="shop-footer"><span>Pirotecnia San Rafael</span><a href="/">Visitar sitio principal</a></footer>
</div>
<div class="shop-toast" data-cart-feedback role="status" hidden></div>
@if($catalog['requests_enabled'])<div class="shop-cart-dock" data-cart-dock hidden><span><strong data-cart-dock-count></strong><small data-cart-dock-total></small></span><a href="#carrito" class="shop-cart-dock__link" data-dock-cart-link>Ver carrito <span aria-hidden="true">→</span></a>@if($revisionContext??null)<button type="submit" form="public-request-form" class="shop-button" data-dock-checkout-link hidden>Volver a enviar solicitud</button>@else<a href="#datos" class="shop-button" data-dock-checkout-link hidden aria-label="Continuar con mis datos">Continuar →</a>@endif</div>
@endif<noscript><p class="shop-shell">El catálogo y sus filtros también se pueden consultar sin JavaScript.</p></noscript>
@include('public-site.partials.analytics')
</body></html>
