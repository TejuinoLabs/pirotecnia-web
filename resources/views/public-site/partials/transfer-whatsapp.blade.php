@php($businessPhone=preg_replace('/\D/', '', (string) config('public-website.phone')))
@if(preg_match('/^[0-9]{10,15}$/D', $businessPhone))
<div class="bank-transfer-whatsapp">
    <a class="shop-button" href="{{ 'https://wa.me/'.$businessPhone.'?text='.rawurlencode('Hola, quiero consultar mi pedido'.(!empty($reference)?' '.$reference: '').'.') }}" target="_blank" rel="noopener noreferrer">Abrir chat de WhatsApp</a>
    <a class="shop-button" data-transfer-proof-link href="{{ 'https://wa.me/'.$businessPhone.'?text='.rawurlencode('Hola, envío el comprobante de transferencia de mi pedido'.(!empty($reference)?' '.$reference:'').'.') }}" target="_blank" rel="noopener noreferrer">Enviar comprobante por WhatsApp</a>
    <p>Se abrirá el chat de la empresa. Adjunta la imagen o PDF del comprobante y envíalo con el folio de tu pedido. El equipo verificará el pago.</p>
</div>
@endif
