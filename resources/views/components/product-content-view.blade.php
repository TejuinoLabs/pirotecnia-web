@php
    $description = $content['commercial'] ?? $content;
    $items = collect($content['media'] ?? []);
    $photos = $items->filter(fn($row) => !empty($row['image']));
    $videos = $items->filter(fn($row) => !empty($row['video']));
    $primary = $photos->first(fn($row) => $row['is_cover'] ?? $row['cover'] ?? false) ?? $photos->first();
@endphp
<section class="pc-content-view" data-product-content-view aria-label="Ficha comercial del producto">
    @if(!empty($content['presentations']))<form method="get" class="pc-view-presentation"><label>Presentación<select name="presentation_id"><option value="">Contenido general del producto</option>@foreach($content['presentations'] as $presentation)<option value="{{ $presentation['id'] }}" @selected((string)request('presentation_id')===(string)$presentation['id'])>{{ $presentation['name'] }}</option>@endforeach</select></label><button type="submit">Ver presentación</button></form>@endif
    @if($primary)<button type="button" class="pc-view-primary" data-product-photo="{{ $primary['image'] }}{{ str_contains($primary['image'],'?')?'&':'?' }}full=1" data-product-alt="{{ $primary['alt'] }}"><img src="{{ $primary['image'] }}" alt="{{ $primary['alt'] }}" width="960" height="640" decoding="async"><span>Ampliar fotografía</span></button>@endif
    @if(!empty($description['summary']))<p class="pc-view-summary">{{ $description['summary'] }}</p>@endif
    @if(!empty($description['description']))<section><h2>Descripción</h2><p class="pc-view-text">{{ $description['description'] }}</p></section>@endif
    @if(!empty($description['visual_features']))<section><h2>Características visuales</h2><p class="pc-view-text">{{ $description['visual_features'] }}</p></section>@endif
    @if(!empty($description['features']))<ul class="pc-view-tags" aria-label="Características comerciales">@foreach($description['features'] as $feature)<li>{{ $feature }}</li>@endforeach</ul>@endif
    @foreach(['colors'=>'Colores','families'=>'Familias','aliases'=>'También conocido como'] as $key=>$label)
        @if(!empty($content[$key]))<section><h3>{{ $label }}</h3><ul class="pc-view-tags">@foreach($content[$key] as $term)<li>{{ $term }}</li>@endforeach</ul></section>@endif
    @endforeach
    @if($photos->count()>1)<section><h2>Galería de fotografías</h2><div class="pc-view-gallery">@foreach($photos as $photo)<figure><button type="button" data-product-photo="{{ $photo['image'] }}{{ str_contains($photo['image'],'?')?'&':'?' }}full=1" data-product-alt="{{ $photo['alt'] }}"><img src="{{ $photo['image'] }}" alt="{{ $photo['alt'] }}" width="480" height="360" loading="lazy" decoding="async"></button>@if(!empty($photo['description']))<figcaption>{{ $photo['description'] }}</figcaption>@endif</figure>@endforeach</div></section>@endif
    @if($videos->isNotEmpty())<section id="product-videos"><h2>Videos demostrativos</h2><div class="pc-view-gallery">@foreach($videos as $video)<article class="pc-view-video">@if(!empty($video['video']['thumbnail']))<img src="{{ $video['video']['thumbnail'] }}" alt="Vista previa del video" loading="lazy" referrerpolicy="no-referrer">@endif<span aria-hidden="true">▶</span><h3>{{ $video['title'] ?? $video['alt'] ?: 'Video demostrativo' }}</h3><p>{{ ucfirst($video['video']['provider']) }}</p>@if(!empty($video['description']))<p>{{ $video['description'] }}</p>@endif<button type="button" data-product-video="{{ $video['video']['embed'] }}" data-product-provider="{{ $video['video']['provider'] }}" data-product-url="{{ $video['video']['url'] }}" data-product-title="{{ $video['title'] ?? $video['alt'] ?: 'Video demostrativo' }}">Reproducir video</button><a href="{{ $video['video']['url'] }}" target="_blank" rel="noopener noreferrer">Abrir en el proveedor ↗</a></article>@endforeach</div></section>@endif
    @include('components.product-media-dialog')
</section>
