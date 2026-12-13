<!doctype html><html lang="es-MX"><meta charset="utf-8"><style>body{font-family:DejaVu Sans;color:#142044;font-size:12px}table{width:100%;border-collapse:collapse}td,th{padding:12px;border-bottom:1px solid #ccc;text-align:left}</style>
<h1>Comprobante de pago a técnico</h1><p>Pirotecnia San Rafael · Folio {{ $payment->id }} · MXN</p>
@if($reversal)<h2>REVERTIDO</h2><p>Este pago fue revertido el {{ $reversal->created_at }} y no cuenta como recibido.</p>@endif
<p>Técnico: {{ $payment->employee_name }}</p><p>Fecha de pago: {{ $payment->paid_on }} · Método: {{ ['cash'=>'Efectivo','transfer'=>'Transferencia','other'=>'Otro'][$payment->method] }}</p>
<p>Referencia: {{ $payment->reference ?: 'Sin referencia' }}</p>
<h2>Total: ${{ \App\Services\Commercial\Fixed::money((int)$payment->amount_cents) }} MXN</h2>
<table><tr><th>Evento</th><th>Fecha</th><th>Importe MXN</th><th>Revisión del acuerdo</th></tr>@foreach($allocations as $a)<tr><td>{{ $a->event_id }}</td><td>{{ $a->event_date }}</td><td>${{ \App\Services\Commercial\Fixed::money((int)$a->amount_cents) }}</td><td>{{ $a->compensation_version }}</td></tr>@endforeach</table>
<p>El pago queda distribuido entre los eventos indicados. Un anticipo no confirma la realización del evento.</p></html>
