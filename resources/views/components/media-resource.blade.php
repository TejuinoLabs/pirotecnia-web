@props(['resource','label'=>'Visualizar recurso'])
<button type="button" {{ $attributes->class(['media-resource-trigger']) }} data-media-open="{{ json_encode($resource,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) }}" aria-label="{{ $label }}: {{ $resource['title']??'Contenido multimedia' }}">
@if(!empty($resource['poster'])||!empty($resource['image']))<img src="{{ $resource['poster']??$resource['image'] }}" alt="{{ $resource['alt']??$resource['title']??'' }}" loading="lazy" decoding="async">@endif
<span>{{ $label }}</span></button>

@if($original=$resource['video']['url']??$resource['image']??null)<noscript><a href="{{ $original }}" target="_blank" rel="noopener noreferrer">Abrir {{ $resource['title']??'recurso multimedia' }}</a></noscript>@endif
