<!DOCTYPE html>
<html lang="es-MX">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('public-site.partials.seo')
    @vite(['resources/css/public-site.css', 'resources/js/public-site.js'])
    <x-public-favicon/>
</head>
<body class="public-site">
    @isset($previewContent) @include('panel.website.partials.preview-notice') @endisset
    <a class="psr-skip-link" href="#documento">Ir al contenido</a>
    <x-public-header/>
    <main id="documento" class="psr-legal-document">
        <p><a href="{{ url('/') }}">← Volver al inicio</a></p>
        <h1>{{ $title }}</h1>
        @if($document)
            <div class="psr-prose">{{ $document['body'] }}</div>
        @else
            <p>Este documento está pendiente de revisión y publicación.</p>
            <p>Consulta con Pirotecnia San Rafael antes de compartir información personal.</p>
        @endif
        <p><a href="{{ url('/').'#contacto' }}">Contacto institucional</a></p>
    </main>
</body>
</html>
