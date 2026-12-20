<!doctype html>
<html lang="es-MX"><head><meta charset="utf-8"><title>{{ $snapshot['title'] }}</title>
<style>
@page{margin:34px 34px 48px}body{font-family:"DejaVu Sans",sans-serif;font-size:10px;color:#17213b;line-height:1.45}h1{font-size:19px;margin:0 0 8px}h2{font-size:13px;margin:18px 0 6px}h3{font-size:11px;margin:12px 0 4px}p{margin:4px 0;word-wrap:break-word}table{border-collapse:collapse;width:100%;table-layout:fixed;margin:8px 0}th,td{border:1px solid #adb6c8;padding:6px;vertical-align:top;word-wrap:break-word}th{background:#edf0f7;text-align:left}thead{display:table-header-group}tr{page-break-inside:avoid}.header{border-bottom:2px solid #17213b;padding-bottom:10px;min-height:94px}.qr{float:right;width:88px;height:88px;margin-left:10px}.small{font-size:8px;color:#4d5870}.notice{border:1px solid #be790c;padding:8px;background:#fff4df}.notes{border-left:3px solid #17213b;padding:8px;background:#f0f3f9;white-space:pre-wrap}.number{width:14%}.name{width:42%}.sign{margin-top:16px;border-top:1px solid #adb6c8;padding-top:8px}.muted{color:#56617b}
</style></head><body>
<header class="header"><img class="qr" src="{{ $qr }}" alt="QR de consulta autorizada"><p class="small">PIROTECNIA SAN RAFAEL · OPERACIÓN DE EVENTOS</p><h1>{{ $snapshot['title'] }}</h1><p>Documento #{{ $document->id }} · Revisión {{ $document->revision }}</p><p class="small">Generado: {{ \Carbon\CarbonImmutable::parse($document->created_at)->setTimezone(config('event_operations.timezone'))->locale('es')->translatedFormat('j \d\e F \d\e Y, H:i') }} · {{ config('event_operations.timezone') }}</p><p class="small">El QR consulta esta revisión con permisos vigentes y señala cambios posteriores.</p></header>
@if($outdated)<p class="notice"><strong>REVISIÓN ANTERIOR.</strong> La operación cambió después de esta impresión. Consulta el registro autorizado y regenera el documento.</p>@endif
@if(isset($snapshot['event']))
    @include('pdf.event-operations.event', ['event' => $snapshot['event']])
    @if($snapshot['collection_summary'])
        <h2>Importes por cobrar autorizados</h2><table><thead><tr><th>Precio total</th><th>Anticipo</th><th>Saldo por cobrar</th></tr></thead><tbody><tr>@foreach(['total','advance','balance'] as $field)<td>${{ number_format((float) $snapshot['collection_summary'][$field], 2) }} MXN</td>@endforeach</tr></tbody></table>
    @endif
    @if(!empty($snapshot['digital_sheet']))
        @include('pdf.event-operations.digital-sheet',['digital'=>$snapshot['digital_sheet']])
    @endif
    <h2>Materiales y equipo de la preparación</h2>
    @include('pdf.event-operations.requirements', ['rows' => $snapshot['requirements'], 'technician' => $snapshot['kind'] === 'technician','digital'=>$snapshot['digital_sheet']??null])
@elseif(isset($snapshot['departure']))
    <h2>Salida {{ $snapshot['departure']['folio'] }}</h2><p>Responsable #{{ $snapshot['departure']['technician_id'] }} · Versión de la salida {{ $snapshot['departure']['version'] }}</p><p>Salida física: {{ $snapshot['departure']['departed_at'] ?? 'Aún no confirmada' }}</p>
    <h2>Eventos incluidos</h2><table><thead><tr><th>Evento</th><th>Lugar y fecha</th></tr></thead><tbody>@foreach($snapshot['events'] as $event)<tr><td>#{{ $event['id'] }} · {{ $event['client_name'] }}</td><td>{{ $event['event_address'] }}<br>{{ \Carbon\CarbonImmutable::parse($event['event_date'], config('mobile.event_timezone'))->locale('es')->translatedFormat('j \d\e F, H:i') }}</td></tr>@endforeach</tbody></table>
    @forelse($snapshot['kits'] as $kit)<h2>Kit {{ $kit['loan']['snapshot']['folio'] }}</h2><p>Contenido inmutable de plantilla revisión {{ $kit['loan']['snapshot']['template_version'] }}. No se duplica como un producto adicional.</p><table><thead><tr><th>Artículo</th><th>Esperado</th><th>Existente</th><th>Faltante previo</th><th>Entregado</th><th>Por regresar</th></tr></thead><tbody>@foreach($kit['items'] as $item)<tr><td>{{ collect($kit['loan']['snapshot']['expected'])->firstWhere('product_id', $item['product_id'])['name'] ?? 'Componente #'.$item['product_id'] }}</td><td>{{ $item['quantity_expected'] }}</td><td>{{ $item['quantity_existing'] }}</td><td>{{ $item['quantity_prior_missing'] }}</td><td>{{ $item['quantity_issued'] }}</td><td>{{ $item['quantity_pending_return'] }}</td></tr>@endforeach</tbody></table>@empty<p class="muted">Sin kit compartido asignado a esta salida.</p>@endforelse
    @forelse($snapshot['handoffs'] as $handoff)<h2>Acuse {{ $handoff['folio'] }}</h2><p>Entregó #{{ $handoff['delivered_by'] }} · Recibió {{ $handoff['received_by'] ? '#'.$handoff['received_by'] : 'Sin verificar' }} · Estado {{ ['pending_confirmation'=>'Por verificar','quantity_mismatch'=>'Con diferencias','verified'=>'Recepción verificada','authorized'=>'Pase emitido','released'=>'Liberado','partially_released'=>'Liberación parcial','cancelled'=>'Cancelado'][$handoff['status']] ?? 'Por revisar' }}</p>
    @if(count($handoff['items']))
    <table><thead><tr><th class="name">Artículo / unidad</th><th>Entregado</th><th>Recibido</th><th>Diferencia</th><th>Liberado</th></tr></thead><tbody>@foreach($handoff['items'] as $item)<tr><td>{{ $item['snapshot']['name'] }} · {{ $item['snapshot']['unit'] }}@if($item['notes'])<br>{{ $item['notes'] }}@endif</td><td>{{ $item['quantity_delivered'] }}</td><td>{{ $item['quantity_received'] ?? 'Sin verificar' }}</td><td>{{ $item['quantity_received'] === null ? 'Pendiente' : ((\App\Services\Mobile\MobileContract::milli($item['quantity_delivered']) < \App\Services\Mobile\MobileContract::milli($item['quantity_received'])) ? '-' : '').\App\Services\Mobile\MobileContract::quantity(abs(\App\Services\Mobile\MobileContract::milli($item['quantity_delivered']) - \App\Services\Mobile\MobileContract::milli($item['quantity_received']))) }}</td><td>{{ $item['quantity_released'] }}</td></tr>@endforeach</tbody></table>
    @else
        <p class="muted">Sin partidas en este acuse histórico; consulta su estado y observaciones.</p>
    @endif
    @empty<p class="notice">No hay entrega registrada. Este documento no acredita recepción ni autoriza una salida.</p>@endforelse
    <h2>Comprobantes de recolección e ingreso vinculados</h2>
    @forelse($snapshot['collections'] ?? [] as $receipt)
        <p>{{ $receipt['folio'] }} · {{ \Carbon\CarbonImmutable::parse($receipt['collected_at'])->setTimezone(config('event_operations.timezone'))->locale('es')->translatedFormat('j \d\e F, H:i') }}</p>
    @empty
        <p>Sin recolecciones registradas.</p>
    @endforelse
    @foreach($snapshot['intakes'] ?? [] as $receipt)
        <p>{{ $receipt['folio'] }} · Recolección #{{ $receipt['collection_id'] }}</p>
    @endforeach
@else
    <h2>{{ $snapshot['collection']['folio'] }}</h2><p>Custodio anterior #{{ $snapshot['collection']['custodian_id'] }} · Recolector #{{ $snapshot['collection']['collector_id'] }}</p><p>Fecha de recolección: {{ $snapshot['collection']['collected_at'] }}</p><p>Lugar registrado: {{ $snapshot['collection']['location_note'] ?? 'Sin dato' }}. No es geolocalización en vivo.</p>
    @if($snapshot['intake'])<h2>{{ $snapshot['intake']['folio'] }}</h2><p>Ingreso recibido por #{{ $snapshot['intake']['received_by'] }} · {{ $snapshot['intake']['received_at'] }}</p>@endif
    <table><thead><tr><th>Artículo</th><th>Recogido</th><th>Ingresado útil</th><th>Con daño</th><th>Pendiente de ingreso</th></tr></thead><tbody>@foreach($snapshot['items'] as $item)@php($intakeItem = collect($snapshot['intake_items'])->firstWhere('collection_item_id', $item['id']))<tr><td>{{ $item['snapshot']['name'] }}</td><td>{{ $item['quantity'] }}</td><td>{{ $intakeItem['quantity_good'] ?? 'Consultar comprobantes de ingreso' }}</td><td>{{ $intakeItem['quantity_damaged'] ?? 'Sin ingreso en este comprobante' }}</td><td>{{ $item['quantity_pending_intake'] }}</td></tr>@endforeach</tbody></table>
    <p class="notice">Recoger no aumenta existencias disponibles. Solo un ingreso físico confirmado reincorpora equipo útil. Lo recogido sin ingresar permanece a cargo del recolector.</p>
@endif
<div class="sign"><p>Entregó / verificó: __________________________ &nbsp; Recibió / verificó: __________________________</p><p class="small">Espacio de verificación en papel. La firma o una marca en esta hoja no registra cantidades ni sustituye el acuse digital. Los faltantes y daños requieren revisión; este comprobante no determina responsabilidad ni autoriza cargos.</p></div>
</body></html>
