@extends('public-site.platform-layout')
@section('title',$profile['experience_details']['seo_title']??$profile['name'])
@section('description',$profile['experience_details']['seo_description']??\Illuminate\Support\Str::limit($profile['summary']??'',155,''))
@section('main-class','experience-page')
@if(!empty($preview)) @section('private','1') @endif
@php
$cover=$profile['cover']??collect($profile['media'])->first(fn($m)=>$m['cover']&&$m['image'])??collect($profile['media'])->first(fn($m)=>(bool)$m['image']);
$video=$profile['video']??collect($profile['media'])->first(fn($m)=>(bool)$m['video']);
$images=collect($profile['media'])->filter(fn($m)=>(bool)$m['image']);
$requestUrl=route('organizer.form',array_filter(['package'=>$profile['package_id']]));
@endphp
@if($cover) @section('image',$cover['image']) @endif
@include('public-site.organizer.assets')
@push('scripts')@vite(['resources/css/package-showcase.css','resources/js/package-showcase.js'])@endpush
@section('content')
@include('public-site.organizer.experiences.detail-content')
@endsection
