<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><title>Nota de venta {{ $receipt['folio'] }}</title>
<style>
@page { size: A4; margin: {{ $topMargin }}pt 38pt 164pt; }
body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #111; }
.header { position: fixed; top: -{{ $topMargin - 24 }}pt; left: 0; right: 0; height: 132pt; }
.brand { width: 108pt; height: 78pt; object-fit: contain; }
.identity { position: absolute; right: 0; top: 0; width: 265pt; border-collapse: collapse; }
.identity td { border: .6pt solid #111; padding: 5pt; }
.identity .label { width: 115pt; text-align: right; }
.customer { width: 100%; border-collapse: collapse; margin-top: 6pt; table-layout: fixed; }
.customer td { padding: 2pt 3pt; vertical-align: bottom; word-wrap: break-word; }
.customer .value { border-bottom: .6pt solid #111; }
.watermark { position: fixed; top: 65pt; left: 0; width: 100%; opacity: .1; z-index: -1; }
.cancelled { position: fixed; top: 130pt; left: 0; width: 100%; color: #b30000; text-align: center; font-weight: bold; font-size: 40pt; opacity: .5; }
.items { width: 100%; border-collapse: collapse; table-layout: fixed; }
.items th, .items td { border: .6pt solid #111; padding: 3pt 4pt; vertical-align: top; word-wrap: break-word; }
.items th { background: #ffff00; font-weight: normal; text-align: left; }
.items td { height: 12pt; }
.items tr { page-break-inside: avoid; }
.number { text-align: right; }
.presentation { font-size: 8pt; color: #333; }
.total { margin-top: 0; width: 100%; border-collapse: collapse; }
.total td { padding: 4pt; text-align: right; }
.total .amount { border: .6pt solid #111; width: 100pt; font-weight: bold; }
.note { font-size: 7pt; margin-top: 5pt; }
.footer { position: fixed; bottom: -138pt; left: 0; right: 0; height: 130pt; text-align: center; }
.footer h2 { font-size: 8pt; margin: 0 0 7pt; }
.footer .notice { font-family: 'DejaVu Serif', serif; font-size: 8pt; margin: 0 0 9pt; line-height: 1.3; }
.contact { font-size: 9pt; line-height: 1.4; }
</style></head>
<body>
<header class="header">
<img class="brand" src="{{ $logo }}" alt="San Rafael Pirotecnia">
<table class="identity"><tr><td class="label">Nota de venta No</td><td>{{ $receipt['folio'] }}</td></tr><tr><td class="label">Fecha</td><td>{{ \Carbon\Carbon::parse($sale['date'])->format('d/m/Y') }}</td></tr></table>
<table class="customer"><colgroup><col style="width:15%"><col style="width:38%"><col style="width:23%"><col style="width:24%"></colgroup>
<tr><td style="width:15%">Nombre</td><td class="value" colspan="3">{{ $customer['name'] }}</td></tr>
<tr><td>Dirección</td><td class="value" colspan="3">{{ $customer['address'] ?? '' }}</td></tr>
<tr><td style="width:15%">Teléfono</td><td class="value" style="width:38%">{{ $customer['phone'] ?? '' }}</td><td style="width:23%">Permiso General</td><td class="value" style="width:24%">{{ $customer['permit'] ?? '' }}</td></tr>
</table></header>
<img class="watermark" src="{{ $watermark }}" alt="">
@if(!empty($receipt['pending_account']) || ($receipt['payment_status'] ?? '') === 'pending')<div class="cancelled">PENDIENTE DE PAGO</div>@endif
@if($sale['status'] === 'cancelled')<div class="cancelled">CANCELADA</div>@endif
<footer class="footer"><h2>{{ config('cashier_receipt.notice_title') }}</h2><p class="notice">{{ config('cashier_receipt.notice') }}</p><div class="contact">{{ $issuer['name'] }}@if(!empty($issuer['rfc']))<br>RFC: {{ $issuer['rfc'] }}@endif<br>Tel. {{ $issuer['phone'] }}<br>{{ $issuer['permit'] }}<br>{{ $issuer['address'] }}</div></footer>
<table class="items">@if($showLineWeights)<colgroup><col style="width:11%"><col style="width:42%"><col style="width:9%"><col style="width:17%"><col style="width:21%"></colgroup>
<thead><tr><th style="width:11%">Piezas</th><th style="width:42%">Producto</th><th style="width:9%">Kg</th><th style="width:17%">Peso total Kg</th><th style="width:21%">Precio</th></tr></thead>
@else<colgroup><col style="width:11%"><col style="width:68%"><col style="width:21%"></colgroup><thead><tr><th>Piezas</th><th>Producto</th><th>Precio</th></tr></thead>@endif
<tbody>@foreach($lines as $line)<tr>
<td class="number">{{ rtrim(rtrim(number_format((float)$line['quantity'], 3, '.', ''), '0'), '.') }}</td>
<td>{{ preg_replace('/(\S{28})(?=\S)/u', '$1'."\u{200B}", $line['product_name']) }}<br><span class="presentation">{{ $line['presentation_label'] ?? $line['unit'] }} · ${{ number_format((float)$line['unit_price'], 2, '.', ',') }} c/u</span></td>
@if($showLineWeights)<td class="number">{{ $line['unit_weight_kg'] ?? '' }}</td><td class="number">{{ $line['total_weight_kg'] ?? '' }}</td>@endif<td class="number">${{ number_format((float)$line['subtotal'], 2, '.', ',') }}</td>
</tr>@endforeach
@for($i = 0; $i < $blankRows; $i++)<tr><td>&nbsp;</td><td></td>@if($showLineWeights)<td></td><td></td>@endif<td></td></tr>@endfor
</tbody></table>
@if(($receipt['shipping_cents'] ?? 0)>0)<p class="note">Envío: ${{ \App\Services\Commercial\Fixed::money($receipt['shipping_cents']) }} MXN · incluido en el total</p>@endif
@if(($receipt['payment_status'] ?? '') === 'pending')<p class="note">VENTA NO PAGADA · Saldo por cobrar: ${{ \App\Services\Commercial\Fixed::money($receipt['balance_due_cents']) }} MXN. El pago se registrará por separado.</p>@endif
<table class="total"><tr><td>@if($totalWeight !== null)Peso total: {{ $totalWeight }} kg · @endif Total MXN</td><td class="amount">${{ number_format(($receipt['total_cents'] ?? $receipt['amount_cents']) / 100, 2, '.', ',') }}</td></tr></table>
@if(!empty($receipt['payment_reference']))<p>Mercado Pago{{ ($receipt['payment_channel']??'online')==='point' ? ' Point' : '' }} · Acreditado · {{ $receipt['payment_reference'] }} · ${{ \App\Services\Commercial\Fixed::money($receipt['other_cents']??0) }} MXN</p>@if(!empty($receipt['payment_breakdown']))<p>Efectivo aplicado: ${{ \App\Services\Commercial\Fixed::money($receipt['payment_breakdown']['cash_cents']) }} · Transferencia: ${{ \App\Services\Commercial\Fixed::money($receipt['payment_breakdown']['transfer_cents']) }}</p>@endif@endif
@if(($receipt['method']??null)==='mercadopago')<p class="note">Pagado mediante Mercado Pago: ${{ \App\Services\Commercial\Fixed::money($receipt['other_cents']??$receipt['amount_cents']) }} MXN.</p>@elseif(($receipt['payment_recorded'] ?? true) === false)<p class="note">Esta nota no acredita un cobro: los medios de pago no están registrados en esta venta.</p>@else<p class="note">Efectivo: {{ \App\Services\Commercial\Fixed::money($receipt['cash_received_cents'] ?? 0) }} · Transferencia: {{ \App\Services\Commercial\Fixed::money($receipt['transfer_received_cents'] ?? 0) }}@if(($receipt['card_cents']??0)>0) · Tarjeta externa: {{ \App\Services\Commercial\Fixed::money($receipt['card_cents']) }}@endif · Cambio: {{ \App\Services\Commercial\Fixed::money($receipt['change_cents'] ?? 0) }}@if(!empty($receipt['customer_revision'])) · Cliente actualizado, revisión {{ $receipt['customer_revision'] }}@endif</p>@endif
@if(isset($historical_revision)||!empty($receipt['sale_revision']))<p class="note">@if(isset($historical_revision))Versión histórica {{ $historical_revision }}. @endif @if(!empty($receipt['sale_revision']))Corrección administrativa, revisión {{ $receipt['sale_revision'] }}. El total de esta nota sustituye el importe de la versión anterior. @endif</p>@endif
<p class="note">Precio: importe de la partida. @if($showLineWeights)Pesos no capturados: campos en blanco.@else El peso corresponde al total de la venta.@endif</p>
</body></html>
