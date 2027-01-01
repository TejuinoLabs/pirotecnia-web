    <article class="gallery-card" data-portfolio-card="{{ $entry['id'] }}"><a href="{{ $entry['url'] }}" @unless(isset($previewContent)) data-portfolio-open="{{ $entry['id'] }}" @endunless aria-label="{{ $entry['title'] }}{{ $entry['has_video']?' · Incluye video':'' }}">
        <div class="gallery-card__visual">
            @if($entry['cover'])<img src="{{ $entry['cover']['image'] }}" srcset="{{ $entry['cover']['image'] }} 640w, {{ $entry['cover']['image'].(str_contains($entry['cover']['image'],'?')?'&':'?').'full=1' }} 1280w" sizes="(max-width: 359px) 90vw, (max-width: 700px) 45vw, (max-width: 1023px) 44vw, 30vw" alt="{{ $entry['cover']['alt']?:$entry['title'] }}" loading="lazy" decoding="async" width="640" height="420">@else<span class="gallery-card__fallback" aria-hidden="true"><x-public-icon/></span>@endif
            @if($entry['has_video'])<span class="gallery-play" aria-hidden="true"><x-public-icon name="play"/></span><span class="gallery-card__format">Video</span>@else<span class="gallery-card__format">Foto</span>@endif
            @if($entry['featured'])<span class="gallery-card__featured"><x-public-icon name="star"/> Destacado</span>@endif
        </div>
        <h3>{{ $entry['title'] }}</h3>@if($entry['event_type']||$entry['category'])<p>{{ $entry['event_type']?:$entry['category'] }}</p>@endif
    </a></article>
