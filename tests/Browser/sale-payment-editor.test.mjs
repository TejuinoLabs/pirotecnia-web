import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window = {};
await import('../../resources/js/sale-editor.js');
const initial = {
    sale: {edit_revision: 2, client_name: 'Cliente sintético', total: '25.50', shipping_cost: '5.50', discount: '0.00', tax: '0.00'},
    items: [{product_id: 1, quantity: '2', unit_price: '10.00'}],
    payment: {cash_received_cents: 2000, other_cents: 550, card_cents: 0},
};
test('sale editor preserves shipping and sends payment corrections only when explicitly selected', () => {
    const editor = window.saleEditor(10); editor.apply(initial);
    assert.equal(editor.total(), 2550n);
    assert.equal(editor.dirty(), false);
    assert.equal(editor.payload().payment, undefined);
    editor.paymentEditing = true;
    editor.paymentForm.cash = '10.25'; editor.paymentForm.transfer = '9.75';
    assert.equal(editor.dirty(), true);
    assert.deepEqual(editor.payload().payment, {
        cash_received_cents: 1025, transfer_received_cents: 975, card_received_cents: 0,
        transfer_reference: '', card_reference: '', card_payment_confirmed: false,
    });
    assert.equal(editor.payload().expected_revision, 2);
    assert.equal(editor.payload().payment.other_cents, undefined);
});
test('reloading a saved correction clears stale external-card confirmation and pending changes', () => {
    const editor = window.saleEditor(10); editor.apply(initial);
    editor.paymentEditing = true; editor.paymentForm.card_payment_confirmed = true;
    editor.apply({...initial, payment: {...initial.payment, card_cents: 1000, card_reference: 'SYNTH-APPROVED'}});
    assert.equal(editor.paymentEditing, false);
    assert.equal(editor.paymentForm.card, '10.00');
    assert.equal(editor.paymentForm.card_payment_confirmed, false);
    assert.equal(editor.dirty(), false);
});
