<nav class="tw-actions" role="navigation" aria-label="Paginación de pagos">
@if($paginator->onFirstPage())<span class="tw-button" aria-disabled="true">Anterior</span>@else<a class="tw-button" href="{{ $paginator->previousPageUrl() }}" rel="prev">Anterior</a>@endif
<span role="status">Página {{ $paginator->currentPage() }} de {{ $paginator->lastPage() }} · {{ $paginator->total() }} registros</span>
@if($paginator->hasMorePages())<a class="tw-button" href="{{ $paginator->nextPageUrl() }}" rel="next">Siguiente</a>@else<span class="tw-button" aria-disabled="true">Siguiente</span>@endif
</nav>
