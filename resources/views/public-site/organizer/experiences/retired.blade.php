@extends('public-site.platform-layout')
@section('title','Encuentra tu próxima experiencia')
@section('private','1')
@section('main-class','experience-page')
@push('scripts')@vite('resources/css/package-showcase.css')@endpush
@section('content')
<section class="experience-empty"><span class="experience-empty__icon"><x-public-icon/></span><h1>Sigamos imaginando tu celebración</h1><p>Esta experiencia ya no está disponible en esta dirección. Conoce otras opciones o cuéntanos qué tienes en mente.</p><div class="experience-actions"><a class="experience-button-secondary" href="{{ route('organizer.packages') }}">Explorar experiencias</a><a class="web-button" href="{{ route('organizer.form',['experience'=>'custom']) }}">Solicitar propuesta personalizada</a></div></section>
@endsection
