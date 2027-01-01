<!doctype html>
<html lang="es" class="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><meta name="robots" content="noindex,nofollow">
    <title>{{ $initial['document']['name'] }} · Presentación artística</title>
    @vite(['resources/css/app.css','resources/js/app.js'])
</head>
<body class="sd-presentation-body">@yield('main-content')
    @livewireScriptConfig
</body>
</html>
