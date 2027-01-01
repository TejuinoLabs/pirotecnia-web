@extends('public-site.platform-layout')
@if($preview ?? false)
@section('private','1')
@endif
@section('title',$profile['name'])
@section('description',\Illuminate\Support\Str::limit($profile['summary']??'',155,''))
@push('scripts')@vite(['resources/css/product-content.css','resources/js/product-content-viewer.js'])@endpush
@section('content')
<article class="web-section pc-public-product">
    <nav class="pc-product-breadcrumb" aria-label="Ruta de navegación"><a href="{{ url('/catalogo') }}"><span aria-hidden="true">←</span> Volver al catálogo</a><span aria-current="page">{{ $profile['name'] }}</span></nav>
    <header class="pc-product-header"><div><p class="pc-product-eyebrow">Conoce el producto</p><h1>{{ $profile['name'] }}</h1>@if($profile['category'])<p class="pc-product-category">{{ $profile['category'] }}</p>@endif</div>
        @if($videoCount=collect($profile['media'])->filter(fn($media)=>!empty($media['video']))->count())<a class="pc-product-video-jump" href="#product-videos"><span class="pc-product-play" aria-hidden="true">▶</span><span>Ver demostración<small>{{ $videoCount === 1 ? '1 video del producto' : $videoCount.' videos del producto' }}</small></span><span aria-hidden="true">↓</span></a>@endif
    </header>
    @include('components.product-content-view',['content'=>$profile])
    @if(count($profile['event_types']))<h2>Celebraciones recomendadas</h2><ul class="pc-view-tags">@foreach($profile['event_types'] as $type)<li>{{ $type['name'] }}</li>@endforeach</ul>@endif
    <a class="web-button" href="{{ route('organizer.form',['experience'=>'custom']) }}">Solicitar una propuesta</a>
    @if(!empty($related))<section><h2>Productos relacionados</h2><div class="pc-view-gallery">@foreach($related as $item)<article><a href="{{ $item['url'] }}"><h3>{{ $item['name'] }}</h3>@if($image=collect($item['media'])->first(fn($m)=>$m['image']))<img src="{{ $image['image'] }}" alt="{{ $image['alt'] }}" width="480" height="360" loading="lazy">@endif</a>@if($item['summary'])<p>{{ $item['summary'] }}</p>@endif</article>@endforeach</div></section>@endif
</article>
@endsection
