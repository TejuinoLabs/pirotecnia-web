@extends('public-site.platform-layout')
@section('title',$event['title'])
@section('description',\Illuminate\Support\Str::limit($event['description']??'',155,''))
@if(!empty($preview)) @section('private','1') @endif
@include('public-site.organizer.assets')
@section('content')
@if(!empty($preview))<p class="web-notice">Vista previa privada. Comprueba derechos de imagen y revisa únicamente los datos autorizados para publicación.</p>@endif
<a href="{{ route('organizer.gallery') }}">Volver a galería</a><header class="web-platform-heading"><p class="web-eyebrow web-eyebrow--dark">{{ $event['event_type'] }} {{ $event['category']?' · '.$event['category']:'' }}</p><h1>{{ $event['title'] }}</h1>@if($event['public_location'])<p>{{ $event['public_location'] }}</p>@endif<p class="org-preline">{{ $event['description'] }}</p><a class="web-button" href="{{ route('organizer.form',['similar'=>$event['id']]) }}">Quiero un evento similar</a></header>
@include('public-site.organizer.media',['media'=>$event['media']])
@if($related->isNotEmpty())<section><h2>Más inspiración</h2><div class="org-card-grid">@foreach($related as $entry)@include('public-site.organizer.portfolio-card',['entry'=>$entry])@endforeach</div></section>@endif
@unless(!empty($preview))<script type="application/ld+json">{!! json_encode(['@'.'context'=>'https://schema.org','@type'=>'CreativeWork','name'=>$event['title'],'description'=>$event['description'],'url'=>$event['url'],'creator'=>['@type'=>'Organization','name'=>'Pirotecnia San Rafael']],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE) !!}</script>@endunless
@endsection
