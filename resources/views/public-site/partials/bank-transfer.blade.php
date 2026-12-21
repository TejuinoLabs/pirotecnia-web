<section class="bank-transfer" aria-label="Datos para transferencia bancaria">
    <h3>Datos para transferir</h3>
    <dl>
        <div><dt>Banco</dt><dd>{{ $transfer['bank'] }}</dd></div>
        <div><dt>Beneficiario</dt><dd>{{ $transfer['beneficiary'] }}</dd></div>
        @if(!empty($transfer['clabe']))<div><dt>CLABE</dt><dd>{{ $transfer['clabe'] }}</dd></div>@endif
        @if(!empty($transfer['account']))<div><dt>Número de cuenta</dt><dd>{{ $transfer['account'] }}</dd></div>@endif
        <div><dt>Referencia</dt><dd data-transfer-reference>{{ $reference ?? 'Usa el folio que recibirás al enviar tu pedido.' }}</dd></div>
    </dl>
    @if(!empty($transfer['instructions']))<p class="bank-transfer-instructions">{{ $transfer['instructions'] }}</p>@endif
    <p>El equipo verificará la recepción de la transferencia. Elegir este método no confirma el pago. Si ya transferiste, no repitas el pago; espera la validación.</p>
    @include('public-site.partials.transfer-whatsapp', ['reference'=>$reference??null])
</section>
