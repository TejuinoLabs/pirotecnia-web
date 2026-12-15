@extends('templates.adminlte')
@push('styles')
@vite('resources/css/request-collaboration.css')
@endpush
@section('content')
<div class="p-4 sm:p-8"><a class="inline-flex min-h-12 items-center" href="/cashier/solicitudes#solicitud-{{ $requestId }}">← Volver a la solicitud</a><h1 class="text-2xl font-bold">Conversación con el cliente</h1>
@include('components.request-collaboration', ['collaborationStaff'=>true,'collaborationEndpoint'=>url('/inventory/operations/cashier/public-requests/'.$requestId.'/collaboration'),'collaborationEvents'=>url('/inventory/operations/cashier/public-requests/'.$requestId.'/collaboration/events')])
</div>
@endsection
