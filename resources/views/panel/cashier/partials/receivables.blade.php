<dialog x-ref="receivablesDialog" aria-labelledby="pos-receivables-title">
    <h2 id="pos-receivables-title">Ventas pendientes de pago</h2>
    <p>Envíos registrados con deuda por cobrar. Se muestran hasta 100 ventas, empezando por las más antiguas.</p>
    <p role="alert" class="error" x-text="receivableError"></p>
    <p x-show="!receivableRows.length">No hay ventas pendientes de pago en tu ámbito.</p>
    <template x-for="row in receivableRows" :key="row.sale_id">
        <div class="receipt">
            <p x-text="'Venta #'+row.sale_id+' · '+row.client_name+' · '+money(row.total_cents)+' MXN'"></p>
            <button type="button" @click="openReceivableSale(row.sale_id)" :disabled="receivableLoading">Revisar y cobrar</button>
        </div>
    </template>
    <button type="button" @click="closeDialog('receivablesDialog')">Cerrar</button>
</dialog>
<dialog x-ref="receivablePaymentDialog" aria-labelledby="pos-receivable-payment-title">
    <form @submit.prevent="settleReceivable()">
        <h2 id="pos-receivable-payment-title">Registrar pago de una venta</h2>
        <p x-text="receivableSale ? receivableSale.receipt.folio+' · '+receivableSale.sale.client_name : ''"></p>
        <p class="total" x-text="'Saldo por cobrar: '+money(receivableSale?.receipt.balance_due_cents||0)+' MXN'"></p>
        <p>Registra el saldo completo cuando recibas el pago. La mercancía ya fue descontada de inventario.</p>
        <fieldset :disabled="receivableLoading || !!receivableRequest">
            <label>Método de pago<select x-model="receivableMethod" @change="if(receivableMethod==='cash')receivableTransfer='0.00';if(receivableMethod==='transfer') {receivableCash='0.00';receivableTransfer=(receivableSale.receipt.balance_due_cents/100).toFixed(2)}">
                <option value="cash">Efectivo</option><option value="transfer">Transferencia</option><option value="mixed">Efectivo + transferencia</option>
            </select></label>
            <label x-show="receivableMethod!=='transfer'">Efectivo recibido (MXN)<input x-ref="receivableCashInput" x-model="receivableCash" inputmode="decimal" required></label>
            <label x-show="receivableMethod!=='cash'">Transferencia recibida (MXN)<input x-model="receivableTransfer" inputmode="decimal" required></label>
            <label x-show="receivableMethod!=='cash'">Referencia opcional<input x-model="receivableReference" maxlength="255"></label>
        </fieldset>
        <p class="error" role="alert" x-text="receivableError"></p>
        <p x-show="receivableRequest">Hay un cobro por confirmar. Recupera el mismo resultado antes de registrar otro pago.</p>
        <div class="dialog-actions">
            <button type="button" @click="closeDialog('receivablePaymentDialog')" :disabled="receivableLoading">Cerrar</button>
            <button type="submit" class="primary" :disabled="receivableLoading" x-text="receivableLoading?'Registrando…':(receivableRequest?'Recuperar mismo pago':'Confirmar pago recibido')"></button>
        </div>
    </form>
</dialog>
