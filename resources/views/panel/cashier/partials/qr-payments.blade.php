<dialog x-ref="qrDialog" class="qr-dialog" :class="{ 'qr-has-selection': !!qrSelected }" aria-labelledby="qr-payment-title"
    @cancel.prevent="closeDialog('qrDialog')">
    <header>
        <h2 id="qr-payment-title" x-text="qrSelected?.payment_channel==='point' ? 'Cobro con tarjeta' : 'Cobros con Mercado Pago'">Cobros con Mercado Pago</h2><button @click="closeDialog('qrDialog')">Continuar
            atendiendo</button><button x-show="qrSelected" @click="qrSelected=null">Otros pagos</button>
    </header>
    <button @click="enableQrSound()" :aria-pressed="qrSound"
        x-text="qrSound?'Desactivar sonido':'Activar sonido de pagos'"></button>
    <nav class="qr-account-list" aria-label="Pagos por cuenta"><template x-for="p in Object.values(qrPayments)"
            :key="p.uuid"><button @click="openQrPayment(p)" :aria-pressed="qrSelected?.uuid === p.uuid"><strong
                    x-text="qrAccountName(p)"></strong><span x-text="p.label"></span></button></template></nav>
    <p x-show="!Object.keys(qrPayments).length">Aún no hay cobros electrónicos. Elige tarjeta o Mercado Pago al cobrar una cuenta.</p>
    <template x-if="qrSelected">
        <div>
            <section x-ref="qrCustomer" class="qr-customer" :data-state="qrSelected.status">
                <p class="qr-brand">Pirotecnia San Rafael</p>
                <h3 x-text="qrAccountName(qrSelected)"></h3>
                <p x-show="qrSelected.payment_channel!=='point'" x-text="qrSelected.reference"></p><strong class="qr-amount"
                    x-text="money(BigInt(qrSelected.amount_cents))+' MXN'"></strong>
                <p x-show="qrSelected.payment_channel!=='point'">Escanea con la cámara de tu teléfono para pagar</p>
                <p x-show="qrSelected.payment_channel==='point'">Sigue las indicaciones en la terminal. La venta se
                    finalizará cuando se verifique el pago.</p>
                <details class="qr-payment-details" x-show="qrSelected.payment_channel==='point'">
                    <summary>Detalles del cobro</summary><p x-text="qrSelected.terminal_name || 'Terminal asignada a la caja'"></p><p x-text="qrSelected.reference"></p>
                </details>
                <p x-show="qrImageLoading" role="status">Cargando QR…</p><img x-show="qrImageUrl"
                    :src="qrImageUrl || ''" width="360" height="360" alt="Código QR de pago Mercado Pago">
                <p class="qr-state-label" role="status" x-text="qrSelected.label"></p>
                <p x-show="qrSelected.payment_channel!=='point' && !qrSelected.checkout_url && !qrSelected.paid_at">El
                    código no está disponible. El personal verificará el estado del pago.</p>
            </section>
            <div class="actions" x-show="qrSelected.checkout_url"><button @click="fullscreenQr()">Ampliar
                    QR</button><button @click="shareQr('copy')">Copiar enlace</button><button
                    @click="shareQr('whatsapp')">WhatsApp</button><button x-show="!!navigator.share"
                    @click="shareQr('share')">Compartir</button></div>
            <p x-show="qrSelected.reconciliation_reason" role="status">El pago necesita revisión. Los fondos
                registrados se conservan; no vuelvas a cobrar al cliente.</p>
            <div
                x-show="qrSelected.can_finalize && (qrSelected.cash_component_cents || qrSelected.transfer_component_cents)">
                <p>QR acreditado. Confirma los importes restantes antes de registrar la venta.</p>
                <p
                    x-text="'Efectivo por cobrar: '+money(BigInt(qrSelected.cash_component_cents))+' · Transferencia: '+money(BigInt(qrSelected.transfer_component_cents))">
                </p><label>Efectivo recibido<input x-model="qrCashReceived"
                        inputmode="decimal"></label><label>Transferencia verificada<input x-model="qrTransferReceived"
                        inputmode="decimal"></label><label>Referencia<input x-model="qrReference"
                        maxlength="150"></label>
            </div>
            <div x-show="qrSelected.can_refund"><label>Motivo del reembolso completo<input x-model="qrRefundReason"
                        minlength="5" maxlength="500"></label><button @click="refundPoint()"
                    :disabled="qrBusy || qrRefundReason.trim().length & lt;
                    5">Solicitar reembolso completo</button></div>
            <div class="actions"><button @click="qrAction('refresh')" :disabled="qrBusy">Consultar
                    estado</button><button x-show="qrSelected.can_cancel" @click="qrAction('cancel')"
                    :disabled="qrBusy">Solicitar cancelación</button><button x-show="qrSelected.can_finalize"
                    @click="qrAction('finalize')" :disabled="qrBusy">Finalizar venta</button><button
                    x-show="qrSelected.applied_at" @click="openQrReceipt()">Ver comprobante</button></div>
        </div>
    </template>
    <ol><template x-for="(event,index) in qrEvents" :key="index">
            <li x-text="event.created_at+' · '+event.kind+' · '+event.status"></li>
        </template></ol>
    <p role="status" x-text="qrImageError"></p><button type="button" x-show="qrImageError && qrSelected?.qr_url"
        :disabled="qrImageLoading" @click="loadQrImage(true)">Reintentar cargar QR</button>
    <p role="status" x-text="qrError"></p>
</dialog>
<dialog x-ref="qrReportDialog" class="qr-dialog" aria-labelledby="qr-report-title"
    @cancel.prevent="closeDialog('qrReportDialog')">
    <h2 id="qr-report-title">Pagos electrónicos</h2>
    <form @submit.prevent="loadQrReport()">
        <div class="actions"><label>Desde<input type="date" x-model="qrFilters.from"></label><label>Hasta<input
                    type="date" x-model="qrFilters.to"></label><label>Estado<select x-model="qrFilters.status">
                    <option value="">Todos</option>
                    <option value="created">Pendiente</option>
                    <option value="processing">Procesando</option>
                    <option value="approved">Acreditado</option>
                    <option value="failed">Rechazado</option>
                    <option value="unknown">Desconocido</option>
                    <option value="refunded">Reembolsado</option>
                    <option value="partially_refunded">Reembolso parcial</option>
                    <option value="charged_back">Contracargo</option>
                </select></label><label>Sucursal (ID)<input x-model="qrFilters.location_id"
                    inputmode="numeric"></label><label>Vendedor (ID)<input x-model="qrFilters.seller_id"
                    inputmode="numeric"></label><label>Método<select x-model="qrFilters.method">
                    <option value="">Todos</option>
                    <option value="mercadopago">Mercado Pago</option>
                    <option value="mixed">Mixto</option>
                    <option value="point">Point</option>
                    <option value="oauth_online">OAuth</option>
                </select></label><label>Referencia u orden<input x-model="qrFilters.reference"
                    maxlength="100"></label><button>Filtrar</button><button type="button"
                @click="qrFilters.from=posReportToday();qrFilters.to=posReportToday();loadQrReport()">Hoy</button><button
                type="button"
                @click="qrFilters.from=posReportToday(6);qrFilters.to=posReportToday();loadQrReport()">7 días</button>
        </div>
    </form><template x-if="qrReport">
        <section>
            <p
                x-text="'Bruto electrónico acreditado: '+money(BigInt(qrReport.summary.accredited_gross_cents||0))+' · Efectivo físico aplicado: '+money(BigInt(qrReport.summary.physical_cash_cents||0))+' · Transferencias: '+money(BigInt(qrReport.summary.transfer_cents||0))">
            </p>
            <p
                x-text="'Reembolsos electrónicos confirmados: '+money(BigInt(qrReport.summary.refunded_electronic_cents||0))+' · Ventas por finalizar: '+qrReport.summary.unapplied+' · Reversiones para conciliar: '+qrReport.summary.reversals">
            </p>
            <p x-text="qrReport.fees_note"></p>
            <div class="qr-report-list"><template x-for="p in qrReport.payments.data" :key="p.uuid"><button
                        @click="inspectQrReport(p)"><strong
                            x-text="p.reference+' · '+money(BigInt(p.amount_cents))+' · '+p.label"></strong><span
                            x-text="p.created_at+' · '+p.seller_name+' · '+p.location_name+' · Caja '+(p.register_id||'—')+' · Turno '+(p.shift_id||'—')"></span><small
                            x-text="'Orden '+(p.provider_order_id||'por confirmar')+' · Pago '+(p.provider_payment_id||'por confirmar')+' · Venta '+(p.sale_id||'pendiente')"></small></button></template>
            </div>
            <div class="actions"><button :disabled="qrReport.payments.current_page <= 1"
                    @click="loadQrReport(qrReport.payments.current_page-1)">Anterior</button><span
                    x-text="qrReport.payments.current_page+' / '+qrReport.payments.last_page"></span><button
                    :disabled="qrReport.payments.current_page >= qrReport.payments.last_page"
                    @click="loadQrReport(qrReport.payments.current_page+1)">Siguiente</button></div>
        </section>
    </template><button @click="closeDialog('qrReportDialog')">Volver</button>
</dialog>
