import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window = {innerWidth: 1000};
await import('../../resources/js/cashier-pos.js');

function checkout() {
    const pos = window.cashierPOS(1, false, true, true);
    pos.accountsEnabled = false;
    pos.draftReady = true;
    pos.draftUuid = 'checkout-test';
    Object.defineProperty(pos, 'locked', {get: () => false});
    pos.form.sale_mode = 'cash';
    pos.form.warehouse_location_id = 1;
    pos.form.items = [{line_uuid: 'line', product_id: 1, count: 2, unit_price: '25.00'}];
    pos.dialogs = [];
    pos.showDialog = name => pos.dialogs.push(name);
    pos.closeDialog = () => {};
    pos.$nextTick = callback => callback();
    pos.$refs = {};
    return pos;
}

test('Cobrar asks for customer details before receiving money, retaining name and phone', () => {
    const pos = checkout();
    pos.openPayment();
    assert.deepEqual(pos.dialogs, ['clientDialog']);
    assert.equal(pos.checkoutCustomerPending, true);
    pos.form.client_name = 'Cliente de prueba';
    pos.form.client_phone = '3125551234';
    pos.submitClient();
    assert.deepEqual(pos.dialogs, ['clientDialog', 'paymentDialog']);
    assert.equal(pos.cashReceived, '50.00');
    assert.equal(pos.form.client_phone, '3125551234');
    pos.cashReceived = '100.00';
    assert.equal(pos.change, 5000n);
});

test('cancelling customer capture returns to cart; editing a customer alone never starts charging', () => {
    const pos = checkout();
    pos.openPayment(); pos.closeClient();
    assert.equal(pos.paymentOpen, false);
    assert.equal(pos.checkoutCustomerPending, false);
    pos.submitClient();
    assert.deepEqual(pos.dialogs, ['clientDialog']);
});

test('credit retains customer validation and no cash while pending recovery skips editable customer data', () => {
    const pos = checkout(); pos.form.sale_mode = 'credit';
    pos.openPayment(); pos.submitClient();
    assert.equal(pos.dialogs.at(-1), 'clientDialog');
    assert.match(pos.error, /Identifica/);
    pos.form.client_name = 'Responsable'; pos.submitClient();
    assert.equal(pos.dialogs.at(-1), 'paymentDialog');
    assert.equal(pos.cashCents, 0n);
    pos.pending = {revision: 1}; pos.openPayment();
    assert.equal(pos.dialogs.at(-1), 'paymentDialog');
    assert.equal(pos.checkoutCustomerPending, false);
});

test('confirmation reserves printing synchronously, prints only the confirmed receipt and suppresses double clicks', async () => {
    const pos = checkout(); pos.cashReceived = '50.00';
    const actions = []; const preview = {close: () => actions.push('close')};
    pos.openReceiptPrintWindow = () => {actions.push('window'); return preview;};
    let complete;
    pos.save = async () => {actions.push('save'); await new Promise(resolve => {complete = resolve;}); pos.selected = {receipt: {folio: 'CAJ-1'}};};
    pos.downloadReceipt = async (print, popup) => {assert.equal(print, true); assert.equal(popup, preview); actions.push('print');};
    const pending = pos.confirmPayment();
    await pos.confirmPayment();
    assert.deepEqual(actions, ['window', 'save']);
    complete(); await pending;
    assert.deepEqual(actions, ['window', 'save', 'print']);
    assert.equal(pos.checkoutConfirming, false);
});

test('unconfirmed checkout closes the print window, and blocked popups never retry a sale', async () => {
    const pos = checkout(); pos.cashReceived = '50.00'; let closed = 0, saved = 0, printed = 0;
    pos.openReceiptPrintWindow = () => ({close: () => closed++});
    pos.save = async () => {saved++; pos.pending = {revision: 1};};
    pos.downloadReceipt = async () => printed++;
    await pos.confirmPayment();
    assert.equal(closed, 1); assert.equal(printed, 0);
    pos.openReceiptPrintWindow = () => null;
    pos.save = async () => {saved++; pos.pending = null; pos.selected = {receipt: {folio: 'CAJ-1'}};};
    await pos.confirmPayment();
    assert.equal(saved, 2); assert.equal(printed, 0); assert.match(pos.pdfError, /venta está confirmada/);
});

test('customer can receive the note digitally without opening a print window', async () => {
    const pos = checkout(); pos.cashReceived = '50.00'; pos.printReceiptOnConfirm = false;
    pos.openReceiptPrintWindow = () => {throw Error('No print requested');};
    pos.save = async () => {pos.selected = {receipt: {folio: 'CAJ-1'}};};
    await pos.confirmPayment();
    assert.equal(pos.paymentOpen, false);
    assert.equal(pos.pdfError, '');
});

test('WhatsApp uses the completed receipt phone, MX prefix and signed link; invalid input never targets another phone', async () => {
    const pos = checkout();
    pos.selected = {sale: {id: 7}, receipt: {customer: {phone: '(312) 555-1234'}}};
    pos.form.client_phone = '9999999999';
    pos.api = async () => ({data: {folio: 'CAJ-7', url: 'https://example.test/nota?signature=test'}});
    await pos.shareReceipt();
    let url = new URL(pos.receiptWhatsapp());
    assert.equal(url.pathname, '/523125551234');
    assert.match(url.searchParams.get('text'), /CAJ-7.*signature=test/);
    pos.receiptSharePhone = '+1 (312) 555-1234';
    assert.equal(new URL(pos.receiptWhatsapp()).pathname, '/13125551234');
    pos.receiptSharePhone = '+45 12 34 56 78';
    assert.equal(new URL(pos.receiptWhatsapp()).pathname, '/4512345678');
    pos.receiptSharePhone = 'ext. 123'; assert.equal(pos.receiptWhatsapp(), null);
    pos.receiptSharePhone = ''; assert.equal(new URL(pos.receiptWhatsapp()).pathname, '/');
});

test('switching accounts while confirming never prints the next account receipt', async () => {
    const pos = checkout(); pos.cashReceived = '50.00'; let closed = 0, printed = 0;
    pos.openReceiptPrintWindow = () => ({close: () => closed++});
    pos.save = async () => {pos.draftUuid = 'another-account'; pos.selected = {receipt: {folio: 'OTHER'}};};
    pos.downloadReceipt = async () => printed++;
    await pos.confirmPayment();
    assert.equal(closed, 1); assert.equal(printed, 0);
});

test('printing fetches the immutable checkout PDF and print failures preserve the sale for manual retry', async t => {
    const pos = checkout();
    pos.selected = {checkout: {uuid: 'credit-checkout'}, receipt: {folio: 'POS-1'}};
    let requested, load, frame, focused = 0, printed = 0;
    const preview = {document: {createElement: () => ({style: {}, contentWindow: {focus: () => focused++, print: () => printed++}, addEventListener: (event, callback) => {load = callback;}}), body: {replaceChildren: value => {frame = value;}}}, close() {}};
    t.mock.method(globalThis, 'fetch', async path => {requested = path; return new Response(new Blob(['%PDF-test']), {headers: {'Content-Type': 'application/pdf'}});});
    t.mock.method(globalThis, 'setTimeout', () => 0);
    await pos.downloadReceipt(true, preview);
    assert.ok(requested.endsWith('/checkouts/credit-checkout/receipt.pdf'));
    assert.ok(frame.src.startsWith('blob:')); load();
    assert.equal(focused, 1); assert.equal(printed, 1);
    t.mock.method(globalThis, 'fetch', async () => new Response('unavailable', {status: 503}));
    await pos.downloadReceipt(true, preview);
    assert.match(pos.pdfError, /venta está confirmada/);
    assert.equal(pos.selected.receipt.folio, 'POS-1');
    assert.equal(pos.pdfBusy, false);
});

test('one decimal weight describes the entire sale and accepts decimal comma without multiplying by units', () => {
    const pos = checkout();
    pos.form.total_weight_kg = ' 2,750 ';
    assert.equal(pos.saleWeightValid(), true);
    assert.equal(pos.draftSnapshot().total_weight_kg, '2.750');
    pos.form.items[0].count = 5;
    assert.equal(pos.draftSnapshot().total_weight_kg, '2.750');
    pos.openPayment(); pos.submitClient();
    assert.equal(pos.dialogs.at(-1), 'paymentDialog');
    pos.form.total_weight_kg = '-1'; pos.openPayment(); pos.submitClient();
    assert.equal(pos.dialogs.at(-1), 'clientDialog');
    assert.match(pos.error, /peso total válido/);
    pos.form.total_weight_kg = '1.1234'; assert.equal(pos.saleWeightValid(), false);
    pos.form.total_weight_kg = ''; assert.equal(pos.draftSnapshot().total_weight_kg, null);
    pos.form.total_weight_kg = '0'; assert.equal(pos.draftSnapshot().total_weight_kg, '0');
});

test('recovering a draft restores its total sale weight instead of any historical line weight', async () => {
    const pos = checkout();
    await pos.applyDraft({uuid:'recovered-weight',revision:2,status:'open',location_id:1,client_name:'Cliente',total_weight_kg:'1.375',items:[]});
    assert.equal(pos.form.total_weight_kg, '1.375');
    assert.equal(pos.draftSnapshot().total_weight_kg, '1.375');
    await pos.applyDraft({uuid:'other-weight',revision:0,status:'open',location_id:1,client_name:'Otro',items:[]});
    assert.equal(pos.form.total_weight_kg, '');
});


test('multiple payments include external card in change and shortage without contaminating other methods', () => {
    const pos = checkout();
    pos.paymentMethod = 'multiple'; pos.cashReceived = '10.00'; pos.transferReceived = '5.00'; pos.cardReceived = '20.00';
    assert.equal(pos.cashShortage, 1500n);
    assert.equal(pos.change, 0n);
    pos.cashReceived = '30.00';
    assert.equal(pos.cashShortage, 0n);
    assert.equal(pos.change, 500n);
    assert.equal(pos.cashSuggestions[0], '2500');
    pos.paymentMethod = 'cash';
    assert.equal(pos.cardCents, 0n);
});
