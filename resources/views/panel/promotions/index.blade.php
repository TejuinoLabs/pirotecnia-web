@extends('templates.adminlte')
@section('main-content')
    @php
        $configuration = array_replace($configuration, old('configuration', []));
        $views = ['resumen'=>'Resumen','promociones'=>'Promociones','segmentos'=>'Segmentos dinámicos','grupos'=>'Grupos de clientes','simulador'=>'Simulador','resultados'=>'Resultados','auditoria'=>'Auditoría'];
        $context = old('form_context');
        if ($context === 'promotion') {
            foreach (['product_ids','segment_ids','weekdays','channels','placements'] as $key) $configuration[$key] = old('configuration.'.$key, []);
        }
        $screen = $context === 'segment' ? 'segmentos' : ($context === 'group' ? 'grupos' : ($context === 'promotion' ? 'editor' : request('view', request()->has('edit') || request()->has('duplicate') ? 'editor' : 'resumen')));
        if (!array_key_exists($screen, $views) && $screen !== 'editor') $screen = 'resumen';
        if (request('view') === 'nueva') $screen = 'editor';
        $title = $screen === 'editor' ? (($selected->id ?? null) ? 'Editar promoción' : 'Nueva promoción') : $views[$screen];
    @endphp
    <div class="catalog-page promotion-workspace" data-promotion-workspace data-screen="{{ $screen }}">
        <nav class="promo-breadcrumb" aria-label="Ruta de navegación"><a href="/panel/promociones">Promociones y recomendaciones</a><span aria-hidden="true">/</span><span>{{ $title }}</span></nav>
        <x-panel.page-header :title="$title" context="Promociones y clientes"><x-slot:actions>
            @if($screen !== 'editor')<a class="pc-button pc-primary" href="/panel/promociones?view=nueva">+ Nueva promoción</a>@endif
            <a class="pc-button" href="/promociones" target="_blank" rel="noopener">Ver sitio ↗</a>
        </x-slot:actions></x-panel.page-header>
        <nav class="promo-navigation" aria-label="Administración de promociones">
            @foreach($views as $key=>$label)<a href="/panel/promociones?view={{ $key }}" @if($screen===$key || ($screen==='editor' && $key==='promociones')) aria-current="page" @endif>{{ $label }}</a>@endforeach
        </nav>
        @if(session('status'))<p role="status" class="promo-notice">{{ session('status') }}</p>@endif
        @if($errors->any())<div class="promo-notice promo-error" role="alert"><strong>Revisa los siguientes datos</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @if(!app(\App\Services\Promotions\CustomerIdentityResolver::class)->indexed())<details class="promo-notice"><summary>El historial de clientes está pendiente de actualizar</summary><p>Los beneficios personales permanecerán pendientes de verificación hasta que termine la actualización del historial.</p></details>@endif
        @if($screen==='resumen')
            <div class="promo-kpis">
                <article><span>Promociones guardadas</span><strong>{{ $promotions->total() }}</strong><a href="?view=promociones">Ver promociones →</a></article>
                <article><span>Usos confirmados</span><strong>{{ $totals->uses }}</strong><a href="?view=resultados">Consultar resultados →</a></article>
                <article><span>Ahorro de clientes</span><strong>${{ number_format($totals->discounts / 100, 2) }}</strong><small>En usos confirmados</small></article>
                <article><span>Margen estimado</span><strong>${{ number_format($totals->margin / 100, 2) }}</strong><small>Con costos registrados; no equivale a utilidad contable.</small></article>
            </div>
            <div class="promo-dashboard-grid"><section class="admin-section"><header class="promo-section-heading"><h2>Promociones recientes</h2><a href="?view=promociones">Ver todas →</a></header>
                @forelse($promotions->take(5) as $p)<a class="promo-recent" href="?edit={{ $p->id }}"><span><strong>{{ $p->name }}</strong><small>Versión {{ $p->version }}</small></span><span class="promo-badge" data-state="{{ $p->publication_state }}">{{ $config->state($p) }}</span><span aria-hidden="true">↗</span></a>@empty<div class="promo-empty"><h3>Prepara tu primera promoción</h3><p>Define participantes, beneficio y vigencia en cinco pasos.</p><a class="pc-button pc-primary" href="?view=nueva">Crear promoción</a></div>@endforelse
            </section><section class="admin-section"><h2>Actividad reciente</h2>@forelse($redemptions->take(5) as $use)<div class="promo-recent"><span><strong>{{ $use->name }}</strong><small>{{ $use->created_at }} · {{ $use->status==='confirmed' ? 'Confirmado':'Cancelado' }}</small></span><strong>${{ number_format($use->discount_cents/100,2) }}</strong></div>@empty<p class="promo-empty">Los usos de promociones aparecerán aquí cuando se registren.</p>@endforelse<a href="?view=simulador" class="pc-button">Probar una promoción →</a></section></div>
        @elseif($screen==='promociones')
            @include('panel.promotions.partials.list')
        @elseif($screen==='editor')
            @include('panel.promotions.partials.editor')
        @elseif($screen==='segmentos')
            @include('panel.promotions.partials.segments')
        @elseif($screen==='grupos')
            @include('panel.promotions.partials.groups')
        @elseif($screen==='simulador')
            @include('panel.promotions.partials.simulator')
        @elseif($screen==='resultados')
            @include('panel.promotions.partials.results')
            <section class="admin-section"><h2>Participación de clientes</h2>@forelse($audiences as $audience)<p>{{ $audience->account_status==='registered'?'Registrados':($audience->account_status==='guest'?'Invitados verificados':'Sin identidad verificada') }} · {{ $audience->first_purchase===null?'Historial sin confirmar':($audience->first_purchase?'Primera compra elegible':'Clientes recurrentes') }}: {{ $audience->uses }} usos</p>@empty<p class="promo-empty">No hay usos confirmados para mostrar.</p>@endforelse<p class="promo-muted">Las estimaciones no son ventas. Los usos cancelados se conservan y no restituyen beneficios de un solo uso.</p></section>
        @elseif($screen==='auditoria')
            @include('panel.promotions.partials.audit')
        @endif
    </div>
    @push('styles') @vite('resources/css/promotions.css') @endpush
    <script type="application/json" id="promotion-field-errors">@json($errors->getMessages())</script>
    @section('extra-script') @vite('resources/js/promotion-builder.js') @endsection
@endsection
