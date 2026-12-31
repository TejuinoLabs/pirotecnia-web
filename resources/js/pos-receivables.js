export function posReceivables() {
    return {
        receivableRows: [], receivableLoading: false, receivableError: '',
        receivableSale: null, receivableMethod: 'cash', receivableCash: '',
        receivableTransfer: '0.00', receivableReference: '', receivableRequest: null,
        canDeferDeliveryPayment() {
            return !!this.context?.delivery_receivables_enabled && this.form.sale_mode === 'cash'
                && !this.consignmentMode && !this.pending && !this.draftOnlinePayment;
        },
        selectDeferredDeliveryPayment() {
            this.cashReceived = '0.00'; this.transferReceived = '0.00'; this.transferReference = '';
        },
        async openReceivables() {
            if (this.busy || this.receivableLoading) return;
            if (this.receivableRequest) { this.showDialog('receivablePaymentDialog'); return; }
            this.receivableLoading = true; this.receivableError = '';
            try {
                this.receivableRows = (await this.api('/receivables')).data;
                this.showDialog('receivablesDialog');
            } catch (error) { this.error = error.message; }
            finally { this.receivableLoading = false; }
        },
        async openReceivableSale(id) {
            if (this.receivableLoading) return;
            if (this.receivableRequest) {
                this.showDialog('receivablePaymentDialog');
                return;
            }
            this.receivableLoading = true; this.receivableError = '';
            try {
                const sale = (await this.api('/sales/' + id)).data;
                this.selected = sale;
                if (sale.receipt.payment_status !== 'pending') throw Error('La venta ya no está pendiente de pago. Consulta su comprobante.');
                if (this.receivableRequest && this.receivableSale?.sale.id !== sale.sale.id) throw Error('Recupera primero el cobro pendiente de confirmar.');
                this.receivableSale = sale;
                if (!this.receivableRequest) {
                    this.receivableMethod = 'cash'; this.receivableCash = (sale.receipt.balance_due_cents / 100).toFixed(2);
                    this.receivableTransfer = '0.00'; this.receivableReference = '';
                }
                this.closeDialog('receivablesDialog'); this.showDialog('receivablePaymentDialog', 'receivableCashInput');
            } catch (error) { this.receivableError = error.message; this.error = error.message; }
            finally { this.receivableLoading = false; }
        },
        async settleReceivable() {
            if (!this.receivableSale || this.receivableLoading) return;
            this.receivableLoading = true; this.receivableError = '';
            try {
                if (!this.receivableRequest) {
                    if (![this.receivableCash, this.receivableTransfer].every(value => /^\d{1,9}(?:\.\d{1,2})?$/.test(value))) throw Error('Captura importes válidos con hasta dos decimales.');
                    this.receivableRequest = {
                        request_id: crypto.randomUUID(), method: this.receivableMethod,
                        expected_total_cents: this.receivableSale.receipt.balance_due_cents,
                        cash_received_cents: Number(this.cents(this.receivableCash)),
                        transfer_received_cents: Number(this.cents(this.receivableTransfer)),
                        transfer_reference: this.receivableReference || null,
                    };
                }
                this.selected = (await this.api('/sales/' + this.receivableSale.sale.id + '/settle', 'POST', this.receivableRequest)).data;
                this.receivableRequest = null; this.receivableSale = null;
                this.closeDialog('receivablePaymentDialog');
                this.status = 'Pago registrado. La venta y la salida de inventario se conservaron.';
                this.$nextTick(() => this.$refs.receiptTitle?.focus());
            } catch (error) {
                if (error.status === 422) this.receivableRequest = null;
                this.receivableError = error.message;
            } finally { this.receivableLoading = false; }
        },
    };
}
