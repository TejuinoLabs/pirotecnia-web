@extends('templates.adminlte')
@section('main-content')
@php
    $money=fn($v)=>$v===null?'Por determinar':'$'.number_format(intdiv(abs($v),100),0,'.',',').'.'.str_pad((string)(abs($v)%100),2,'0',STR_PAD_LEFT).' MXN';
    $date=fn($v)=>$v?\Carbon\Carbon::parse($v)->locale('es')->translatedFormat('d M Y'):'Fecha desconocida';
    $url=fn($changes=[])=>route('technicians.index',array_replace(request()->except(['page','reset','export']),$changes));
    $labels=['technicians'=>'Por técnico','events'=>'Por evento','unreviewed'=>'Sin revisar','upcoming'=>'Próximos eventos','history'=>'Historial de pagos'];
    $title=$labels[$view]??(['payment'=>'Registrar pago','advance'=>'Registrar anticipo','configure'=>'Asignar remuneraciones','reconcile'=>'Conciliar históricos'][$view]??'Pagos a técnicos');
    $unknown=$report['summary']['unknown_balances'];
@endphp
<main class="technician-payments tw-workspace" data-technician-workspace>
<header class="tw-header"><div><h1>Pagos a técnicos</h1><p>Deudas confirmadas, pagos e históricos separados.</p></div><div class="tw-actions">@can('technicians.pay')<a class="tw-button tw-primary" href="{{ $url(['view'=>'payment','period'=>'all','from'=>null,'to'=>null,'status'=>null]) }}">Registrar pago</a><a class="tw-button" href="{{ $url(['view'=>'advance','period'=>'all','from'=>null,'to'=>null,'status'=>null]) }}">Anticipo</a>@endcan</div></header>
@if(session('status'))<p role="status" class="tw-notice">{{ session('status') }}</p>@endif
@if($errors->any())<div role="alert" class="tw-error"><strong>No se guardó la operación</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul><p>Revisa los campos y vuelve a confirmar.</p></div>@endif
<section class="tw-metrics" aria-label="Resumen financiero">
@foreach(['outstanding'=>'Saldo confirmado por pagar','period_paid'=>'Pagado en el periodo','estimated'=>'Estimado de próximos eventos'] as $k=>$label)<article><h2>{{ $label }}</h2><strong>{{ $money($report['summary'][$k]) }}</strong>@if($k==='outstanding' && $unknown)<small>+ {{ $unknown }} asignaciones con saldo por determinar</small>@endif</article>@endforeach
<article><h2>Eventos completados pendientes</h2><strong>{{ ($report['events']['unpaid']??0)+($report['events']['partial']??0) }}</strong><small>Eventos únicos · {{ $report['events']['partial']??0 }} con abonos</small></article>
<article><h2>Eventos liquidados</h2><strong>{{ $report['events']['paid']??0 }}</strong><small>Eventos únicos · todos sus técnicos</small></article>
<article><h2>Históricos sin revisar</h2><strong>{{ $report['summary']['historical_unreviewed'] }}</strong><small>Asignaciones de técnicos · no son deuda</small></article>
</section>
<form method="GET" class="tw-filters" aria-label="Filtros de pagos"><input type="hidden" name="view" value="{{ $view }}">
<label>Técnico<select name="employee_id"><option value="">Todos</option>@foreach($employees as $e)<option value="{{ $e->id }}" @selected(($filters['employee_id']??null)==$e->id)>{{ $e->name }}</option>@endforeach</select></label>
<label>Evento o folio<input type="search" name="q" value="{{ $filters['q']??'' }}" placeholder="Nombre del evento o #folio"></label>
<label>Estado<select name="status"><option value="">Todos</option>@foreach($statuses as $key=>$label)<option value="{{ $key }}" @selected(($filters['status']??null)===$key)>{{ $label }}</option>@endforeach</select></label>
<label>Periodo<select name="period" data-period>@foreach(['all'=>'Todos','week'=>'Esta semana','month'=>'Este mes','last_month'=>'Mes anterior','year'=>'Este año','custom'=>'Personalizado'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['period']??'all')===$key)>{{ $label }}</option>@endforeach</select></label>
<div class="tw-custom-dates" data-custom-dates @if(($filters['period']??'all')!=='custom') hidden @endif><label>Eventos desde<input type="date" name="from" value="{{ $filters['from']??'' }}" @disabled(($filters['period']??'all')!=='custom')></label><label>Eventos hasta<input type="date" name="to" value="{{ $filters['to']??'' }}" @disabled(($filters['period']??'all')!=='custom')></label></div>
<div class="tw-actions"><button class="tw-button tw-primary">Consultar</button><a class="tw-button" href="{{ route('technicians.index',['reset'=>1]) }}">Limpiar</a><details class="tw-advanced"><summary class="tw-button">Más filtros</summary><div><label>Pagos desde<input type="date" name="payment_from" value="{{ request('payment_from','') }}"></label><label>Pagos hasta<input type="date" name="payment_to" value="{{ request('payment_to','') }}"></label><label>Método<select name="method"><option value="">Todos</option>@foreach(['cash'=>'Efectivo','transfer'=>'Transferencia','other'=>'Otro'] as $key=>$label)<option value="{{ $key }}" @selected(($filters['method']??null)===$key)>{{ $label }}</option>@endforeach</select></label></div></details></div>
</form>
<div class="tw-scope"><span>Eventos: {{ isset($filters['from'])?$date($filters['from']):'desde siempre' }} — {{ isset($filters['to'])?$date($filters['to']):'sin límite' }}.</span><span>Pagado en el periodo usa fechas de pago: {{ isset($filters['payment_from'])?$date($filters['payment_from']):'desde siempre' }} — {{ isset($filters['payment_to'])?$date($filters['payment_to']):'sin límite' }}. Excluye saldos históricos.</span>@if($filters['employee_id']??false)<span class="tw-chip">{{ $selected->name }}</span>@endif @if($filters['q']??false)<span class="tw-chip">Búsqueda: {{ $filters['q'] }}</span>@endif @if($filters['status']??false)<span class="tw-chip">{{ $statuses[$filters['status']] }} · filtra el listado; el resumen conserva todos los estados</span>@endif</div>
<nav class="tw-tabs" aria-label="Vistas de pagos">@foreach($labels as $key=>$label)<a href="{{ $url(['view'=>$key,'status'=>null]) }}" @if($view===$key) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
<div class="tw-section-heading"><h2>{{ $title }}@if($selected) · {{ $selected->name }}@endif</h2><div class="tw-actions">@if($view==='unreviewed')@can('technicians.reconcile')<a class="tw-button" href="{{ $url(['view'=>'reconcile']) }}">Conciliar seleccionados</a>@endcan @endif<a href="{{ $url(['export'=>'csv']) }}" class="tw-button">CSV</a><a href="{{ $url(['export'=>'pdf']) }}" class="tw-button">PDF</a></div></div>
@if($view==='unreviewed' || $view==='reconcile')
@php
    $reviewTotal=$report['summary']['historical_unreviewed']+$report['summary']['historical_reviewed'];
    $reviewPercent=$reviewTotal?intdiv($report['summary']['historical_reviewed']*100,$reviewTotal):0;
@endphp
<div class="tw-progress"><label for="review-progress">Revisión histórica: {{ $report['summary']['historical_reviewed'] }} de {{ $reviewTotal }} asignaciones · {{ $reviewPercent }}%</label><progress id="review-progress" max="100" value="{{ $reviewPercent }}"></progress><p>Sin revisar no significa sin pagar. Registra lo que se conoce; los importes y fechas desconocidos se conservan como tales.</p></div>
@endif
@if($view==='technicians') @include('technicians.partials.technicians')
@elseif($view==='history') @include('technicians.partials.history')
@elseif(in_array($view,['payment','advance','configure','reconcile'],true)) @include('technicians.partials.operation')
@else @include('technicians.partials.events') @endif
@if($page->hasPages())<div class="tw-pagination">{{ $page->links('technicians.partials.pagination') }}</div>@endif
@if(in_array($view,['events','upcoming','unreviewed'],true)) @include('technicians.partials.edit-dialog') @endif
<dialog class="tw-dialog" data-financial-confirm aria-labelledby="financial-confirm-title"><form method="dialog"><h2 id="financial-confirm-title">Revisar antes de guardar</h2><div data-confirm-preview></div><p data-confirm-explanation></p><div class="tw-actions"><button class="tw-button" value="cancel">Volver</button><button class="tw-button tw-primary" value="confirm">Confirmar y guardar</button></div></form></dialog>
</main>
@endsection
