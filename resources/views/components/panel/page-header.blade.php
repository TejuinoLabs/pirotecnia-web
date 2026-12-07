@props(['title', 'context' => ''])
<header class="settings-header-compact admin-page-header">
    <div><nav aria-label="Ruta de navegación">{{ $breadcrumb ?? 'Administración' }}</nav><h1>{{ $title }}</h1>@if($context)<p>{{ $context }}</p>@endif</div>
    <div class="admin-header-actions">{{ $actions ?? '' }}</div>
</header>
