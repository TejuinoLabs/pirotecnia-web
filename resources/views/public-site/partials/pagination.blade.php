@if($paginator->hasPages())
<nav class="shop-pages" aria-label="{{ $label ?? 'Páginas del catálogo' }}">
@if($paginator->onFirstPage())<span class="shop-page-disabled" aria-disabled="true"><span aria-hidden="true">‹</span> Anterior</span>@else<a href="{{ $paginator->previousPageUrl() }}" rel="prev"><span aria-hidden="true">‹</span> Anterior</a>@endif
<span class="shop-page-position">Página {{ $paginator->currentPage() }} de {{ $paginator->lastPage() }}</span>
@if($paginator->hasMorePages())<a href="{{ $paginator->nextPageUrl() }}" rel="next">Siguiente <span aria-hidden="true">›</span></a>@else<span class="shop-page-disabled" aria-disabled="true">Siguiente <span aria-hidden="true">›</span></span>@endif
</nav>
@endif
