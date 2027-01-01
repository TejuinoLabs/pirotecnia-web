@php
$cover=$profile['cover']??null;
$video=$profile['video']??null;
$images=collect($profile['media'])->filter(fn($m)=>(bool)$m['image']);
$requestUrl=route('organizer.form',array_filter(['package'=>$profile['package_id']]));
@endphp

@if(!empty($preview))<p class="web-notice">Vista previa privada. Este contenido no se publica al abrir esta página.</p>@endif
<nav class="experience-breadcrumb" aria-label="Ruta de navegación"><a href="{{ route('organizer.packages') }}">Experiencias</a><span aria-hidden="true">/</span><span aria-current="page">{{ $profile['name'] }}</span></nav>
@include('public-site.organizer.experiences.detail-intro')
<div class="experience-detail-columns"><section><h2>Acerca de esta experiencia</h2>
@if(!empty($profile['duration']))<p>Duración aproximada: {{ $profile['duration'] }}</p>@endif
@if(!empty($profile['experience_details']['included']))<h3>Servicios incluidos</h3><ul class="experience-features">@foreach($profile['experience_details']['included'] as $included)<li><x-public-icon name="check"/>{{ $included }}</li>@endforeach</ul>@endif
@if(!empty($profile['experience_details']['personalization']))<h3>A tu manera</h3><p class="experience-preline">{{ $profile['experience_details']['personalization'] }}</p>@endif
@if(!empty($profile['experience_details']['observations']))<h3>Información para tu celebración</h3><p class="experience-preline">{{ $profile['experience_details']['observations'] }}</p>@endif
@if(!empty($profile['options']))<h3>Variantes y complementos</h3><ul>@foreach($profile['options'] as $option)<li><strong>{{ $option['name'] }}</strong> {{ $option['description'] ?? '' }} @if(isset($option['price_delta_cents']))({{ \App\Services\Commercial\Fixed::money($option['price_delta_cents']) }} MXN)@endif @if($option['required']) · Selección obligatoria @endif</li>@endforeach</ul><p>Selecciona tus opciones al solicitar este paquete.</p>@endif
@if($profile['description'])<p class="experience-preline">{{ $profile['description'] }}</p>@endif @if(count($profile['features']))<h3>Lo que forma parte de tu experiencia</h3><ul class="experience-features experience-features--detail">@foreach($profile['features'] as $feature)<li><x-public-icon name="check"/><span>{{ $feature }}</span></li>@endforeach</ul>@endif</section><aside class="experience-conditions"><h2>Antes de celebrar</h2>@if($profile['commercial_terms'])<p class="experience-preline">{{ $profile['commercial_terms'] }}</p>@endif<p>La cotización definitiva depende de disponibilidad, condiciones del recinto, logística y evaluación profesional.</p><a class="experience-link" href="{{ route('website.availability') }}">Consultar disponibilidad <x-public-icon name="arrow"/></a></aside></div>
@if(collect($profile['media'])->filter(fn($m)=>(bool)$m['video'])->count()>1)
<section class="experience-photo-section"><h2>Más videos del servicio</h2>@include('public-site.organizer.media',['media'=>collect($profile['media'])->filter(fn($m)=>(bool)$m['video'])->values()->all()])</section>
@endif
@if($images->count()>1)<section class="experience-photo-section"><h2>Conoce más de la experiencia</h2><div class="experience-photo-grid">@foreach($images as $image)<figure><button type="button" class="org-image-button" data-org-lightbox data-src="{{ $image['image'] }}?full=1" data-alt="{{ $image['alt'] }}"><img src="{{ $image['image'] }}" alt="{{ $image['alt'] }}" width="640" height="480" loading="lazy" decoding="async"></button>@if($image['description'])<figcaption>{{ $image['description'] }}</figcaption>@endif</figure>@endforeach</div></section>@endif
@if(!empty($related)&&$related->isNotEmpty())<section class="experience-related"><header class="experience-section-header"><div><p class="experience-eyebrow">Sigue explorando</p><h2>Otras formas de celebrar</h2></div><a class="experience-link" href="{{ route('organizer.packages') }}">Ver todas las experiencias <x-public-icon name="arrow"/></a></header><div class="experience-grid">@foreach($related as $p)@include('public-site.organizer.experiences.card',['p'=>$p,'compare'=>false])@endforeach</div></section>@endif
@include('public-site.organizer.experiences.player')
@unless(!empty($preview))<script type="application/ld+json">{!! json_encode(['@'.'context'=>'https://schema.org','@type'=>'Service','name'=>$profile['name'],'description'=>$profile['summary'],'provider'=>['@type'=>'Organization','name'=>'Pirotecnia San Rafael'],'url'=>rtrim(config('public-website.canonical_url'),'/').parse_url($profile['url'],PHP_URL_PATH),'image'=>$cover['image']??null],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>@endunless
