@php
    $settings = $site['settings'] ?? [];
    $entries = $site['entries'] ?? [];
    $gallery = $entries['gallery'] ?? [];
    $categories = array_values(array_unique(array_filter(array_column($gallery, 'category'))));
    $publicEvents = $entries['events'] ?? [];
    $testimonials = $entries['testimonials'] ?? [];
    $faqs = $entries['faqs'] ?? [];
    $legal = $entries['legal'] ?? [];
    $social = $entries['social'] ?? [];
    $phone = $settings['contact_phone'] ?? null;
    $email = $settings['contact_email'] ?? null;
    $phoneDigits = preg_replace('/\D/', '', $phone ?? '');
    $internationalPhone = (strlen($phoneDigits) === 10 ? '52' : '').$phoneDigits;
    $whatsapp = $phoneDigits ? 'https://wa.me/'.$internationalPhone : null;
    $phoneDisplay = strlen($internationalPhone) === 12 && str_starts_with($internationalPhone, '52')
        ? '+52 '.substr($internationalPhone, 2, 3).' '.substr($internationalPhone, 5, 3).' '.substr($internationalPhone, 8, 4)
        : $phone;
    $heroMedia = $settings['hero_media_url'] ?? null;
@endphp
<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8"><meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('public-site.partials.seo')
    @vite(['resources/css/public-site.css', 'resources/js/public-site.js'])
    @if(($commercialPackages??collect())->isNotEmpty()||($commercialPortfolio??collect())->isNotEmpty())@vite('resources/js/event-organizer.js')@endif
    @if($managerPreview??false)@vite('resources/js/website-preview.js')@endif
    <x-public-favicon/>
</head>
<body class="public-site">
    @isset($previewContent) @include('panel.website.partials.preview-notice') @endisset
    <a class="web-skip" href="#contenido">Saltar al contenido</a>
    <x-public-header :catalog-enabled="$publicCatalogEnabled ?? false"/>

    <main id="contenido" tabindex="-1">
        <section class="web-hero" id="inicio" aria-labelledby="hero-heading">
            <div class="web-hero__ambient" aria-hidden="true"></div>
            <div class="web-shell web-hero__grid">
                <div class="web-hero__copy">
                    <p class="web-eyebrow"><span aria-hidden="true"></span>El arte de celebrar</p>
                    <h1 id="hero-heading">{{ $settings['hero_title'] ?? 'Hay momentos que merecen iluminar el cielo.' }}</h1>
                    <p class="web-hero__intro">{{ $settings['hero_subtitle'] ?? 'La emoción de una celebración, el encuentro de las personas y una noche para recordar. Hablemos de tu próximo evento.' }}</p>
                    <div class="web-actions">
                        <a class="web-text-link" href="{{ route('organizer.packages') }}">Explora nuestros espectáculos</a>
                        <a class="web-button" href="{{ route('website.event-request') }}">Organiza tu evento <span aria-hidden="true">↗</span></a>
                        @if($publicCatalogEnabled ?? false)<a class="web-text-link" href="/catalogo">Explorar catálogo <span aria-hidden="true">↗</span></a>@else<a class="web-text-link" href="{{ route('website.availability') }}">Consultar fechas <span aria-hidden="true">↗</span></a>@endif
                    </div>
                    @if($whatsapp)<p class="web-hero-contact"><span>También estamos en WhatsApp</span><a href="{{ $whatsapp }}" target="_blank" rel="noopener">{{ $phoneDisplay }} <span aria-hidden="true">↗</span></a></p>@endif
                </div>
                @if(!empty($settings['hero_external_video']))<figure class="web-hero__media"><x-website-video :video="$settings['hero_external_video']" :title="$settings['hero_alt']??'Video de portada'"/></figure>
                @elseif ($heroMedia)
                    <figure class="web-hero__media">
                        @if (($settings['hero_media_type'] ?? null) === 'video')
                            <video controls playsinline preload="none" aria-label="{{ $settings['hero_alt'] ?? 'Video de Pirotecnia San Rafael' }}" data-web-video>
                                <source src="{{ $heroMedia }}">
                                Tu navegador no puede mostrar este video. <a href="{{ $heroMedia }}">Abrir el video</a>.
                            </video>
                            <figcaption>{{ $settings['hero_alt'] ?? '' }}</figcaption>
                        @else
                            <img src="{{ $heroMedia }}" @if (!empty($settings['hero_media_srcset'])) srcset="{{ $settings['hero_media_srcset'] }}" sizes="(min-width: 1440px) 560px, (min-width: 701px) 44vw, calc(100vw - 40px)" @endif alt="{{ $settings['hero_alt'] ?? '' }}" fetchpriority="high" decoding="async" width="{{ $settings['hero_media_width'] ?? 1200 }}" height="{{ $settings['hero_media_height'] ?? 1000 }}">
                        @endif
                    </figure>
                @else
                    <div class="web-light-art" aria-hidden="true">
                        <span class="web-light-art__orbit web-light-art__orbit--one"></span>
                        <span class="web-light-art__orbit web-light-art__orbit--two"></span>
                        <span class="web-light-art__orbit web-light-art__orbit--three"></span>
                        <span class="web-light-art__ray web-light-art__ray--one"></span>
                        <span class="web-light-art__ray web-light-art__ray--two"></span>
                        <span class="web-light-art__ray web-light-art__ray--three"></span>
                        <span class="web-light-art__center">✦</span>
                    </div>
                @endif
            </div>
            <div class="web-shell web-hero__foot"><span>Pirotecnia San Rafael</span><a href="#eventos">Descubre las posibilidades <span aria-hidden="true">↓</span></a></div>
        </section>

        <nav class="web-service-access web-shell" aria-label="¿Qué necesitas hoy?">
            @if($publicCatalogEnabled ?? false)<a href="/catalogo"><span>01 / Productos</span><strong>Explora el catálogo <span aria-hidden="true">↗</span></strong><small>Conoce las presentaciones y la información revisada de nuestros productos.</small></a>@endif
            <a href="{{ route('website.event-request') }}"><span>02 / Celebraciones</span><strong>Solicita tu evento <span aria-hidden="true">↗</span></strong><small>Cuéntanos la fecha, el lugar y tu idea.</small></a>
            <a href="{{ route('website.availability') }}"><span>03 / Planeación</span><strong>Consulta una fecha <span aria-hidden="true">↗</span></strong><small>Revisa la disponibilidad publicada.</small></a>
            <a href="{{ route('website.portal') }}"><span>04 / Mi cuenta</span><strong>Sigue tu evento <span aria-hidden="true">↗</span></strong><small>Consulta tus solicitudes y eventos autorizados.</small></a>
        </nav>

        <section class="web-section" id="servicios" aria-labelledby="services-heading"><div class="web-shell web-stack"><p class="web-eyebrow web-eyebrow--dark">Servicios profesionales</p><h2 id="services-heading">Una propuesta para tu celebración.</h2><p>Podemos evaluar solicitudes con tres a cuatro días de anticipación. Consulta tu fecha lo antes posible; la anticipación no garantiza disponibilidad. Ofrecemos propuestas preestablecidas y personalizadas sujetas a evaluación.</p><div class="web-service-grid">@foreach($site['entries']['services'] ?? [] as $service)<article class="web-surface">@if(!empty($service['external_video']))<x-website-video :video="$service['external_video']" :title="$service['alt']??$service['title']"/>@elseif(!empty($service['media_url'])&&($service['media_type']??'')==='image')<img src="{{ $service['media_url'] }}" alt="{{ $service['alt']??$service['title'] }}" loading="lazy" width="480" height="300">@endif<h3>{{ $service['title'] }}</h3><p>{{ $service['body'] }}</p></article>@endforeach</div><a class="web-button" href="{{ route('website.event-request') }}">Solicitar propuesta profesional</a></div></section>
        <section class="web-section" aria-labelledby="availability-preview-heading"><div class="web-shell web-stack"><h2 id="availability-preview-heading">Planea tu fecha.</h2><p>Consulta la disponibilidad aproximada de la empresa. Puedes solicitar cualquier fecha futura; el calendario no crea reservas.</p><div class="web-availability-preview">@foreach($availabilityPreview ?? [] as $day)<a class="web-day web-day--{{ $day['state'] }}" href="{{ route('website.event-request',['date'=>$day['date']]) }}"><strong>{{ \Illuminate\Support\Carbon::parse($day['date'])->locale('es')->isoFormat('ddd D MMM') }}</strong><span>{{ $day['label'] }}</span></a>@endforeach</div><a class="web-button" href="{{ route('website.availability') }}">Ver calendario de disponibilidad</a><a class="web-text-link web-text-link--dark" href="{{ route('website.guest') }}">Consultar mi evento con verificación ↗</a></div></section>
        @include('public-site.partials.promotions',['placement'=>'banner'])
        <section class="web-section web-about" id="nosotros" aria-labelledby="about-heading">
            <div class="web-shell web-editorial-grid">
                <div><p class="web-eyebrow web-eyebrow--dark">Nosotros</p><h2 id="about-heading">{{ $settings['about_title'] ?? 'Cada celebración tiene una historia. La tuya merece su propia luz.' }}</h2></div>
                <div class="web-editorial-copy">
                    <p class="web-lead web-prose-lines" data-wm-history data-wm-about-body>{{ $settings['history'] ?? $settings['about_body'] ?? 'En Pirotecnia San Rafael, la conversación empieza por lo que quieres celebrar. Cuéntanos la ocasión, el lugar y la fecha para revisar tu idea.' }}</p>
                    @foreach(['mission'=>'Misión','vision'=>'Visión','coverage'=>'Cobertura'] as $field=>$label)@if(!empty($settings[$field])||($managerPreview??false))<h3>{{ $label }}</h3><p data-wm-{{ $field }}>{{ $settings[$field]??'' }}</p>@endif @endforeach
                    @if(!empty($settings['values'])||($managerPreview??false))<h3>Nuestros valores</h3><ul data-wm-values>@foreach(preg_split('/\R/u',$settings['values']??'') as $value)@if(trim($value)!=='')<li>{{ $value }}</li>@endif @endforeach</ul>@endif
                    <p>La elección de un espectáculo requiere conocer el espacio y las condiciones de cada evento. La propuesta se revisa de manera particular antes de confirmar su realización.</p>
                    <a class="web-text-link web-text-link--dark" href="#seguridad">Seguridad y responsabilidad <span aria-hidden="true">↗</span></a>
                </div>
            </div>
        </section>

        @if(($commercialPackages??collect())->isNotEmpty())<section class="web-section" id="paquetes" aria-labelledby="commercial-packages-heading"><div class="web-shell"><p class="web-eyebrow web-eyebrow--dark">Tu celebración</p><h2 id="commercial-packages-heading">Paquetes para tu evento</h2><div class="org-card-grid">@foreach($commercialPackages as $p)@include('public-site.organizer.package-card',['p'=>$p])@endforeach</div><a class="web-button" href="{{ route('organizer.packages') }}">Consultar y comparar todos los paquetes</a></div></section>@endif
        @if(($commercialPortfolio??collect())->isNotEmpty())<section class="web-section" aria-labelledby="commercial-portfolio-heading"><div class="web-shell"><p class="web-eyebrow web-eyebrow--dark">Portafolio audiovisual</p><h2 id="commercial-portfolio-heading">Eventos realizados</h2><div class="org-card-grid">@foreach($commercialPortfolio as $entry)@include('public-site.organizer.portfolio-card',['entry'=>$entry])@endforeach</div><a class="web-button" href="{{ route('organizer.gallery') }}">Explorar el portafolio completo</a></div></section>@endif
        <section class="web-section web-events" id="eventos" aria-labelledby="events-heading">
            <div class="web-shell">
                <div class="web-section-heading"><div><p class="web-eyebrow web-eyebrow--dark">Eventos</p><h2 id="events-heading">El momento es tuyo.</h2></div><p>Una fecha, un lugar y una idea.<br>Por ahí comienza la conversación.</p></div>
                @if (count($publicEvents))
                    <div class="web-event-list">
                        @foreach ($publicEvents as $event)
                            <article class="web-event">
                                <span class="web-event__number" aria-hidden="true">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                <div><h3>{{ $event['title'] }}</h3><p>{{ $event['body'] ?? '' }}</p>@if (!empty($event['date']))<p class="web-event__date"><time datetime="{{ $event['date'] }}">{{ \Illuminate\Support\Carbon::parse($event['date'])->locale('es')->translatedFormat('j \d\e F \d\e Y') }}</time></p>@endif</div>
                                @if (!empty($event['media_url']))
                                    @if (($event['media_type'] ?? null) === 'video')
                                        <video controls playsinline preload="none" aria-label="{{ $event['alt'] ?? $event['title'] }}" data-web-video><source src="{{ $event['media_url'] }}"></video>
                                    @else
                                        <img src="{{ $event['media_url'] }}" @if (!empty($event['media_srcset'])) srcset="{{ $event['media_srcset'] }}" sizes="(min-width: 701px) 580px, calc(100vw - 94px)" @endif alt="{{ $event['alt'] ?? '' }}" loading="lazy" decoding="async" width="{{ $event['media_width'] ?? 600 }}" height="{{ $event['media_height'] ?? 400 }}">
                                    @endif
                                @endif
                            </article>
                        @endforeach
                    </div>
                @else
                    <div class="web-event-list web-event-list--intro">
                        <article class="web-event"><span class="web-event__number" aria-hidden="true">01</span><div><h3>Tu celebración</h3><p>Comparte qué ocasión quieres celebrar y el momento que imaginas.</p></div></article>
                        <article class="web-event"><span class="web-event__number" aria-hidden="true">02</span><div><h3>El lugar y la fecha</h3><p>Son el punto de partida para consultar las condiciones y la posibilidad del servicio.</p></div></article>
                        <article class="web-event"><span class="web-event__number" aria-hidden="true">03</span><div><h3>Una propuesta por conversar</h3><p>Revisa los detalles directamente con San Rafael antes de tomar una decisión.</p></div></article>
                    </div>
                @endif
                <p class="web-availability-note"><span aria-hidden="true">↗</span> La disponibilidad se confirma directamente. Este sitio no muestra la agenda privada ni garantiza fechas.</p>
            </div>
        </section>

        <section class="web-section web-gallery" id="galeria" aria-labelledby="gallery-heading">
            <div class="web-shell">
                <div class="web-section-heading"><div><p class="web-eyebrow">Galería</p><h2 id="gallery-heading">La luz también cuenta historias.</h2></div><p>Imágenes y videos compartidos<br>para conocer nuestro trabajo.</p></div>
                @if (count($gallery))
                    @if (count($categories) > 1)
                        <div class="web-gallery-filters" role="group" aria-label="Filtrar galería por categoría" data-gallery-filters hidden>
                            <button type="button" aria-pressed="true" data-gallery-filter="">Todas</button>
                            @foreach ($categories as $category)<button type="button" aria-pressed="false" data-gallery-filter="{{ $category }}">{{ $category }}</button>@endforeach
                        </div>
                    @endif
                    <p class="web-visually-hidden" aria-live="polite" data-gallery-status></p>
                    <div class="web-gallery-grid">
                        @foreach ($gallery as $item)
                            <figure class="web-gallery-item" data-gallery-item data-category="{{ $item['category'] ?? '' }}">
                                @if(!empty($item['external_video']))<x-website-video :video="$item['external_video']" :title="$item['alt']??$item['title']"/>
                                @elseif (($item['media_type'] ?? null) === 'video')
                                    <video controls playsinline preload="none" aria-label="{{ $item['alt'] ?? $item['title'] }}" data-web-video><source src="{{ $item['media_url'] }}">Tu navegador no puede mostrar este video.</video>
                                @elseif (!empty($item['media_url']))
                                    <a href="{{ $item['media_url'] }}" target="_blank" rel="noopener" aria-label="Ver imagen: {{ $item['title'] }} (abre otra pestaña)"><img src="{{ $item['media_url'] }}" @if (!empty($item['media_srcset'])) srcset="{{ $item['media_srcset'] }}" sizes="(min-width: 1440px) 626px, (min-width: 701px) 45vw, calc(100vw - 40px)" @endif alt="{{ $item['alt'] ?? '' }}" loading="lazy" decoding="async" width="{{ $item['media_width'] ?? 1200 }}" height="{{ $item['media_height'] ?? 800 }}"></a>
                                @endif
                                <figcaption>@if (!empty($item['category']))<span>{{ $item['category'] }}</span>@endif<h3>{{ $item['title'] }}</h3>@if (!empty($item['body']))<p>{{ $item['body'] }}</p>@endif</figcaption>
                            </figure>
                        @endforeach
                    </div>
                @else
                    <div class="web-gallery-empty"><span aria-hidden="true">✦</span><p>Estamos preparando esta galería.</p><p>Mientras tanto, cuéntanos qué te gustaría celebrar.</p><a class="web-text-link" href="#contacto">Conversemos <span aria-hidden="true">↗</span></a></div>
                @endif
            </div>
        </section>

        <section class="web-section web-responsibility" id="seguridad" aria-labelledby="safety-heading">
            <div class="web-shell web-editorial-grid">
                <div><p class="web-eyebrow web-eyebrow--dark">Seguridad y responsabilidad</p><h2 id="safety-heading">La emoción empieza con responsabilidad.</h2><p class="web-lead">Cada espacio es distinto. Cada decisión importa.</p></div>
                <div class="web-responsibility__points">
                    <article><span aria-hidden="true">01</span><div><h3>Conocer el lugar</h3><p>La viabilidad del espectáculo debe revisarse según el recinto, las condiciones y las restricciones aplicables.</p></div></article>
                    <article><span aria-hidden="true">02</span><div><h3>Revisar los requisitos</h3><p>La consulta o una propuesta no sustituyen las autorizaciones que correspondan al evento.</p></div></article>
                    <article><span aria-hidden="true">03</span><div><h3>Atender las indicaciones</h3><p>El uso de pirotecnia implica riesgos. Sigue las indicaciones del personal responsable y del lugar del evento.</p></div></article>
                </div>
            </div>
        </section>

        @if (count($testimonials))
            <section class="web-section web-testimonials" aria-labelledby="testimonials-heading"><div class="web-shell"><p class="web-eyebrow web-eyebrow--dark">Testimonios</p><h2 id="testimonials-heading">En sus palabras.</h2><div class="web-testimonial-grid">@foreach ($testimonials as $testimonial)<figure><blockquote><p>“{{ $testimonial['body'] }}”</p></blockquote><figcaption>{{ $testimonial['author'] ?: $testimonial['title'] }}</figcaption></figure>@endforeach</div></div></section>
        @endif

        <section class="web-section web-faq" id="preguntas" aria-labelledby="faq-heading"><div class="web-shell web-editorial-grid"><div><p class="web-eyebrow web-eyebrow--dark">Preguntas frecuentes</p><h2 id="faq-heading">Antes de iluminar la noche.</h2><p>Si tienes otra pregunta, comunícate con nosotros.</p></div><div class="web-faq-list">
            @forelse ($faqs as $faq)
                <details><summary>{{ $faq['title'] }}<span aria-hidden="true">+</span></summary><div><p>{{ $faq['body'] }}</p></div></details>
            @empty
                <details><summary>¿Qué información conviene compartir sobre mi evento?<span aria-hidden="true">+</span></summary><div><p>Comparte la fecha, el municipio, el tipo de celebración y la información del lugar. Esos datos ayudan a iniciar la conversación sobre lo que tienes en mente.</p></div></details>
                <details><summary>¿Puedo confirmar una fecha desde este sitio?<span aria-hidden="true">+</span></summary><div><p>No. La disponibilidad, las condiciones y los requisitos del evento se revisan directamente antes de cualquier confirmación.</p></div></details>
            @endforelse
        </div></div></section>

        <section class="web-section web-contact" id="contacto" aria-labelledby="contact-heading"><div class="web-shell"><p class="web-eyebrow">Contacto institucional</p><div class="web-contact__grid"><div><h2 id="contact-heading">Cuéntanos lo que<br class="web-desktop-break"> quieres celebrar.</h2><p>La próxima historia empieza con una conversación.</p>@if ($whatsapp)<a class="web-button" href="{{ $whatsapp }}" target="_blank" rel="noopener">Escríbenos por WhatsApp <span aria-hidden="true">↗</span></a>@endif</div><div class="web-contact__details">
            @if ($phone)<div><h3>Teléfono</h3><a href="tel:+{{ $internationalPhone }}">{{ $phoneDisplay }}</a></div>@endif
            @if ($email)<div><h3>Correo electrónico</h3><a href="mailto:{{ $email }}">{{ $email }}</a></div>@endif
            @if (!empty($settings['contact_address']))<div><h3>Dirección</h3><p>{{ $settings['contact_address'] }}</p></div>@endif
            @if (!empty($settings['contact_hours']) && empty($site['entries']['hours']))<div><h3>Horario de atención</h3><p>{{ $settings['contact_hours'] }}</p></div>@endif
            @if (!$phone && !$email && empty($settings['contact_address']) && empty($settings['contact_hours']))<p class="web-contact__pending">La información de contacto está en actualización.</p>@endif
            @foreach(($site['entries']['departments'] ?? []) as $department)<div><h3>{{ $department['title'] }}</h3><a href="tel:+{{ ltrim($department['phone'],'+') }}">{{ $department['phone'] }}</a><p><a href="https://wa.me/{{ ltrim($department['phone'],'+') }}" rel="noopener" target="_blank">WhatsApp de {{ $department['title'] }} ↗</a></p></div>@endforeach
            @foreach(($site['entries']['hours'] ?? []) as $hours)<div><h3>{{ $hours['title'] }}</h3>@if(!empty($hours['month']))<p>{{ \Illuminate\Support\Carbon::create(2000,(int)$hours['month'],1)->locale('es')->translatedFormat('F') }}</p>@endif<p>@if(($hours['closed']??'0')==='1')Cerrado
@else
{{ $hours['opens'] }}–{{ $hours['closes'] }}@if(!empty($hours['opens_second'])) y {{ $hours['opens_second'] }}–{{ $hours['closes_second'] }}@endif @endif</p><p>@foreach(explode(',',$hours['days']) as $day){{ [1=>'Lunes',2=>'Martes',3=>'Miércoles',4=>'Jueves',5=>'Viernes',6=>'Sábado',7=>'Domingo'][(int)$day] }}{{ !$loop->last ? ', ' : '' }}@endforeach</p>@if(!empty($hours['start_date']))<p>Desde {{ $hours['start_date'] }}@if(!empty($hours['end_date'])) hasta {{ $hours['end_date'] }}@endif</p>@endif</div>@endforeach
            @foreach(($site['entries']['locations'] ?? []) as $location)<div><h3>{{ $location['title'] }}</h3><p>{{ $location['address'] }}</p>@if(($location['parking'] ?? '')==='si')<p>Estacionamiento para visitantes.</p>@endif @if(!empty($location['start_date']))<p>Del {{ $location['start_date'] }} al {{ $location['end_date'] ?? 'fin de vigencia publicado' }}</p>@endif</div>@endforeach
            @if (count($social))<div><h3>Redes sociales</h3><ul class="web-social">@foreach ($social as $network)<li><a href="{{ $network['url'] }}" target="_blank" rel="noopener">{{ $network['title'] }} <span aria-hidden="true">↗</span></a></li>@endforeach</ul></div>@endif
        </div></div></div></section>
        @if(count($site['entries']['directions'] ?? []))<section class="web-section" aria-labelledby="arrival-heading"><div class="web-shell web-stack"><h2 id="arrival-heading">Cómo llegar correctamente.</h2>@foreach($site['entries']['directions'] as $entry)<article class="web-surface"><h3>{{ $entry['title'] }}</h3><p class="web-prose-lines">{{ $entry['body'] }}</p>@if($entry['media_url'])@if($entry['media_type']==='video')<video controls playsinline preload="none" aria-label="{{ $entry['alt'] }}"><source src="{{ $entry['media_url'] }}"></video>@else<img src="{{ $entry['media_url'] }}" alt="{{ $entry['alt'] }}" loading="lazy" width="{{ $entry['media_width'] }}" height="{{ $entry['media_height'] }}">@endif @endif</article>@endforeach</div></section>@endif
        @if(count($site['entries']['collaborators'] ?? []))<section class="web-section"><div class="web-shell web-stack"><h2>Colaboraciones autorizadas</h2><p>La colaboración institucional no implica aval gubernamental.</p>@foreach($site['entries']['collaborators'] as $entry)<article><h3>{{ $entry['title'] }}</h3><p>{{ $entry['body'] }}</p>@if($entry['media_url'])<img src="{{ $entry['media_url'] }}" alt="{{ $entry['alt'] }}" loading="lazy" width="{{ $entry['media_width'] }}" height="{{ $entry['media_height'] }}">@endif</article>@endforeach</div></section>@endif
        @if(count($site['entries']['claims'] ?? []))<section class="web-section"><div class="web-shell web-stack"><h2>Información verificada</h2>@foreach($site['entries']['claims'] as $claim)<article><h3>{{ $claim['title'] }}</h3><p>{{ $claim['body'] }}</p></article>@endforeach</div></section>@endif
    @include('public-site.partials.promotions',['placement'=>'section'])
    </main>

    <footer class="web-footer"><div class="web-shell"><a class="web-brand" href="#inicio"><x-public-logo/></a><nav aria-label="Información institucional"><a href="{{ route('website.event-request') }}">Solicitar evento</a><a href="{{ route('website.availability') }}">Consultar fechas</a><a href="{{ route('website.portal') }}">Mi cuenta</a>@if($publicCatalogEnabled ?? false)<a href="/catalogo">Catálogo de productos</a>@endif<a href="#seguridad">Seguridad y responsabilidad</a>@foreach ($legal as $document)<a href="{{ ($document['url'] ?? null) ?: route('website.legal', ['slug' => $document['slug']]) }}">{{ $document['title'] }}</a>@endforeach</nav><p>© {{ now('America/Mexico_City')->year }} Pirotecnia San Rafael</p></div></footer>
@include('public-site.partials.analytics')
</body>
</html>
