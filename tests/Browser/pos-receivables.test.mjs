import test from 'node:test';
import assert from 'node:assert/strict';
import {posReceivables} from '../../resources/js/pos-receivables.js';
globalThis.window = {innerWidth: 1280};
await import('../../resources/js/cashier-pos.js');

function checkout() {
    const pos = window.cashierPOS(1, false, true, true);
    pos.context = {delivery_receivables_enabled: true};
    pos.accountsEnabled = false; pos.draftReady = true; pos.printReceiptOnConfirm = false;
    pos.form.sale_mode = 'cash'; pos.paymentMethod = 'pending';
    Object.assign(pos.form, {client_name: 'Cliente', client_phone: '3125550000', client_address: 'Domicilio', items: [{product_id: 1, count: 2, unit_price: '10.00'}]});
    pos.$nextTick = fn => fn(); pos.$refs = {}; pos.closeDialog = () => {};
    return pos;
}
test('deferred delivery confirms without asking for cash and keeps payment controls at zero', async () => {
    const pos = checkout(); pos.cashReceived = '100.00'; pos.transferReceived = '5.00';
    pos.selectDeferredDeliveryPayment();
    assert.equal(pos.cashReceived, '0.00'); assert.equal(pos.transferReceived, '0.00');
    let saved = 0;
    pos.save = async () => { saved++; pos.selected = {receipt: {payment_status: 'pending'}}; };
    await pos.confirmPayment();
    assert.equal(saved, 1); assert.equal(pos.paymentOpen, false);
});
test('deferred payment requires delivery contact and cannot be selected for seasonal credit or prepaid orders', async () => {
    const pos = checkout(); pos.form.client_address = '';
    pos.save = async () => {throw Error('No debe confirmar');};
    await pos.confirmPayment(); assert.match(pos.paymentError, /dirección/);
    pos.form.sale_mode = 'credit'; assert.equal(pos.canDeferDeliveryPayment(), false);
    pos.form.sale_mode = 'cash'; pos.draftOnlinePayment = {status: 'approved'};
    assert.equal(pos.canDeferDeliveryPayment(), false);
});
test('lost settlement responses retry the exact operation and do not allow opening another payment', async () => {
    const m = {...posReceivables(), cents: value => BigInt(Math.round(Number(value) * 100)),
        $refs: {}, $nextTick: fn => fn(), dialogs: [], showDialog(name) {this.dialogs.push(name);}, closeDialog() {}};
    m.receivableSale = {sale: {id: 1}, receipt: {balance_due_cents: 2200}};
    m.receivableCash = '25.00';
    const requests = [];
    m.api = async (path, method, body) => {requests.push(structuredClone(body)); if (requests.length === 1) throw Error('network'); return {data: {sale: {id: 1}, receipt: {payment_status: 'paid'}}};};
    await m.settleReceivable(); const original = structuredClone(m.receivableRequest);
    assert.ok(original.request_id);
    await m.openReceivableSale(2);
    assert.equal(m.receivableSale.sale.id, 1);
    await m.settleReceivable();
    assert.deepEqual(requests, [original, original]); assert.equal(m.receivableRequest, null);
    assert.equal(m.selected.receipt.payment_status, 'paid');
});
