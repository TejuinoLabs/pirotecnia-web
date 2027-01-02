{{-- The shared viewer is mounted on demand by media-viewer.js. Only authorized DTOs enter its collection. --}}
@if(isset($profile['media']))<script type="application/json" data-experience-media>{!! json_encode($profile['media'],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>@endif
