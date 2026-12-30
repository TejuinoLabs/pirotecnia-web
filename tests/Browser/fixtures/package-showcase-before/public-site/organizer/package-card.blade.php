<article class="org-card">
@php($cover=collect($p['media'])->firstWhere('cover',true)??collect($p['media'])->firstWhere('image','!=',null))
@if($cover)<a href="{{ $p['url'] }}" @if(!empty($inWizard)) target="_blank" rel="noopener" @endif><img src="{{ $cover['image'] }}" alt="{{ $cover['alt'] }}" loading="lazy" decoding="async" width="640" height="480"></a>@endif
<div><h2><a href="{{ $p['url'] }}" @if(!empty($inWizard)) target="_blank" rel="noopener" @endif>{{ $p['name'] }}</a></h2><p>{{ $p['summary'] }}</p>
@if($p['price_cents']!==null)<p class="org-price">Desde ${{ \App\Services\Commercial\Fixed::money($p['price_cents']) }} MXN</p>@else<p>Precio sujeto a cotización</p>@endif
<ul>@foreach(array_slice($p['features'],0,4) as $feature)<li>{{ $feature }}</li>@endforeach</ul><p>{{ implode(' · ',array_column($p['event_types'],'name')) }}</p>
@if(!empty($inWizard))<button type="button" class="web-button" data-org-choose-package="{{ $p['package_id'] }}">Elegir este paquete</button>@else<a class="web-button" href="{{ route('organizer.form',['package'=>$p['package_id']]) }}">Solicitar este paquete</a>@endif
</div></article>
