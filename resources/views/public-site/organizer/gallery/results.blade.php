@if($events->isNotEmpty())
<div class="gallery-grid">
    @foreach($events as $entry)
    @include('public-site.organizer.gallery.card')
    @endforeach
</div>
@if($events->hasPages())<nav class="gallery-pagination" aria-label="Páginas de la galería">@if($events->previousPageUrl())<a class="gallery-secondary" href="{{ $events->previousPageUrl() }}" rel="prev" data-gallery-query>← Anterior</a>@endif<span>Página {{ $events->currentPage() }} de {{ $events->lastPage() }}</span>@if($events->nextPageUrl())<a class="gallery-secondary" href="{{ $events->nextPageUrl() }}" rel="next" data-gallery-query>Siguiente →</a>@endif</nav>@endif
@elseif($hasEvents)
<div class="gallery-empty"><x-public-icon/><h3>No encontramos publicaciones con estos filtros</h3><p>Prueba otra celebración o explora todos nuestros momentos.</p><a class="gallery-secondary" href="{{ route('organizer.gallery') }}" data-gallery-query>Limpiar filtros</a></div>
@else
<div class="gallery-empty"><x-public-icon/><h3>Próximamente, más momentos espectaculares</h3><p>Estamos preparando nuevas fotografías y videos de nuestros espectáculos. Mientras tanto, descubre las experiencias que podemos crear para tu celebración.</p><a class="web-button" href="{{ route('organizer.packages') }}">Descubrir experiencias <x-public-icon name="arrow"/></a></div>
@endif
<script type="application/json" data-portfolio-data>{!! json_encode(['items'=>$events->items(),'previous'=>$events->previousPageUrl(),'next'=>$events->nextPageUrl(),'total'=>$events->total()],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>
