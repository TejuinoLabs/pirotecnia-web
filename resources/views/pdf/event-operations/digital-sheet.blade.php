@php($sheet = $digital['sheet'])
<h2>Hoja digital {{ $sheet['folio'] }}</h2>
<p>Versión: {{ substr($sheet['version'],0,16) }} · Estado: {{ ['pending_preparation'=>'Pendiente de preparación','preparing'=>'En preparación','prepared'=>'Preparada','pending_review'=>'Pendiente de revisión','reviewing'=>'En revisión','differences'=>'Con diferencias','validated'=>'Validada','requires_review'=>'Requiere nueva revisión'][$sheet['status']] }}</p>
@if($sheet['status'] !== 'validated')
<p class="notice">PRELIMINAR · Pendiente de conciliación. Este documento no indica conformidad de ambas revisiones.</p>
@else
<p>Revisiones conciliadas en esta versión. La salida física requiere el pase vigente y su confirmación.</p>
@endif
<p>Primer llenado por #{{ $sheet['warehouse_review']['captured_by'] ?? 'Sin finalizar' }} · {{ $sheet['warehouse_review']['captured_at'] ?? 'Sin confirmar' }}</p>
<p>Técnico responsable: {{ $sheet['technician_name'] ?? 'Sin asignar' }} · Revisadas {{ $sheet['technician_progress']['reviewed'] }}/{{ $sheet['technician_progress']['total'] }} · Diferencias {{ $sheet['technician_progress']['differences'] }}</p>
@foreach($digital['handoffs'] as $handoff)
<h3>Entrega {{ $handoff['folio'] }} · Almacén #{{ $handoff['delivered_by'] }}</h3>
<table><thead><tr><th>Artículo</th><th>Entregado</th><th>Recibido</th><th>Diferencia / estado</th><th>Observaciones independientes</th></tr></thead><tbody>
@foreach($handoff['items'] as $item)
<tr><td>{{ $item['snapshot']['name'] }} @if($item['shared']) (compartido) @endif</td><td>{{ $item['quantity_delivered'] }}</td><td>{{ $item['quantity_received'] ?? 'Sin revisar' }}</td><td>{{ $item['difference'] ?? 'Pendiente' }}<br>{{ $item['condition'] === 'good' ? 'Bien' : 'Con daño' }}<br>{{ $item['review_current'] ? 'Revisión vigente' : 'Requiere revisión' }}</td><td>Revisó #{{ $item['received_by'] ?? 'Pendiente' }}<br>{{ $item['received_at'] ?? 'Sin confirmar' }}<br>Observaciones a continuación.</td></tr>
@endforeach
</tbody></table>
@foreach($handoff['items'] as $item)
<h3>Observaciones · {{ $item['snapshot']['name'] }}</h3>
<p class="notes">Almacén: {{ $item['warehouse_notes'] ?? 'Sin observación' }}</p>
<p class="notes">Técnico: {{ $item['technician_notes'] ?? 'Sin observación' }}</p>
@endforeach
@endforeach
