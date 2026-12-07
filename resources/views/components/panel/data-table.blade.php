@props(['label'])
<div class="iw-table-scroll admin-table-scroll" tabindex="0" role="region" aria-label="{{ $label }}"><table {{ $attributes->class(['iw-data-table','admin-data-table','responsive-stack-table-dark']) }} data-mobile-cards="off">{{ $slot }}</table></div>
