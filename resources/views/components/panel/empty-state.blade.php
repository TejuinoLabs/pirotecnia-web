@props(['message' => 'No hay registros para esta consulta.'])
<div {{ $attributes->class(['admin-empty']) }} role="status"><p>{{ $message }}</p>{{ $slot }}</div>
