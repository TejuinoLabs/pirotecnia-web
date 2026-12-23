import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window = {innerWidth: 1440};
await import('../../resources/js/cashier-pos.js');

function fixture() {
    const pos = window.cashierPOS(1, false, true, true);
    pos.draftReady = true;
    pos.currentQrHeld = () => false;
    pos.form.items = [1, 2].map(id => ({
        line_uuid: 'line-' + id, id, product_id: id, name: 'Producto ' + id,
        price_tier: 'unit', selection_key: 'unit', count: 2, unit_price: '10.00',
        tracks_inventory: false,
        price_options: [{key: 'unit', price_tier: 'unit', unit_price: '10.00', tracks_inventory: false}],
    }));
    pos.$nextTick = action => action();
    pos.accountProductAdded = () => {};
    pos.recordPosAction = () => {};
    pos.protectPosState = () => {};
    return pos;
}
const inputEvent = value => ({target: {value}});

test('tapping a cart row selects only that UUID and focuses its quantity ready for replacement', () => {
    const pos = fixture(), calls = [];
    pos.$root = {querySelectorAll: () => pos.form.items.map(line => ({
        dataset: {cartQuantity: line.line_uuid},
        focus: () => calls.push('focus:' + line.line_uuid),
        select: () => calls.push('select:' + line.line_uuid),
    }))};
    pos.selectCartLine(pos.form.items[1]);
    assert.equal(pos.selectedCartLineUuid, 'line-2');
    assert.deepEqual(calls, ['focus:line-2', 'select:line-2']);
    assert.deepEqual(pos.form.items.map(line => line.count), [2, 2]);
});

test('typing a multi-digit quantity replaces the selected quantity without accumulating or changing other products', () => {
    const pos = fixture(), line = pos.form.items[1];
    pos.editCartQuantity(line, inputEvent('1'));
    pos.editCartQuantity(line, inputEvent('12'));
    assert.deepEqual(pos.form.items.map(line => line.count), [2, 12]);
    assert.equal(pos.total, 14000n);
    pos.editCartQuantity(line, inputEvent('3'));
    assert.deepEqual(pos.form.items.map(line => line.count), [2, 3]);
});

test('quantity changes target the exact line when the same presentation has independent conditions', () => {
    const pos = fixture(), original = pos.form.items[0];
    const manual = {...original, line_uuid: 'manual', count: 5, unit_price: '7.00', entered_price: '7.00', notes: 'Conservar'};
    pos.form.items.push(manual);
    pos.editCartQuantity(manual, inputEvent('6'));
    assert.equal(original.count, 2);
    assert.equal(manual.count, 6);
    assert.equal(manual.unit_price, '7.00');
    assert.equal(manual.notes, 'Conservar');
    pos.editCartQuantity(manual, inputEvent('3'));
    assert.equal(manual.count, 3);
    assert.equal(original.count, 2);
});

test('empty input is an intermediate edit, invalid quantities are rejected and blur restores the saved quantity', () => {
    const pos = fixture(), line = pos.form.items[0], event = inputEvent('');
    pos.editCartQuantity(line, event);
    assert.equal(line.count, 2);
    pos.finishCartQuantity(line, event);
    assert.equal(event.target.value, '2');
    for (const value of ['-1', '1.5', '1000000', 'abc']) {
        pos.editCartQuantity(line, inputEvent(value));
        assert.match(pos.error, /cantidad entera/);
        assert.equal(line.count, 2);
    }
    pos.editCartQuantity(line, inputEvent('2'));
    assert.equal(pos.error, '');
});

test('stock exceptions still require the existing resolution flow and retain the original quantity', () => {
    const pos = fixture(), line = pos.form.items[0], calls = [];
    line.tracks_inventory = true;
    Object.assign(line.price_options[0], {tracks_inventory: true, available_units: 3});
    pos.openResolution = (...args) => calls.push(args);
    pos.editCartQuantity(line, inputEvent('5'));
    assert.equal(line.count, 2);
    assert.equal(calls.length, 1);
    assert.equal(calls[0][0], line);
    assert.equal(calls[0][2], 3);
});

test('controls retain their action; locked or removed rows cannot be selected or edited', () => {
    const pos = fixture(), line = pos.form.items[0];
    pos.selectCartLine(line, {currentTarget: {matches: () => true}, target: {closest: () => ({})}});
    assert.equal(pos.selectedCartLineUuid, null);
    pos.pending = {};
    pos.selectCartLine(line);
    pos.editCartQuantity(line, inputEvent('4'));
    assert.equal(pos.selectedCartLineUuid, null);
    assert.equal(line.count, 2);
    pos.pending = null;
    pos.form.items = [];
    pos.selectCartLine(line);
    pos.editCartQuantity(line, inputEvent('4'));
    assert.equal(line.count, 2);
});

test('removal clears selection without moving it to another product', () => {
    const pos = fixture(), line = pos.form.items[0];
    pos.selectedCartLineUuid = line.line_uuid;
    pos.editCartQuantity(line, inputEvent('0'));
    pos.reconcileCartSelection();
    assert.equal(pos.selectedCartLineUuid, null);
    assert.deepEqual(pos.form.items.map(line => line.line_uuid), ['line-2']);
});

test('stock resolution uses the selected UUID and includes other lines of the same presentation', () => {
    const pos = fixture(), original = pos.form.items[0];
    const manual = {...original, line_uuid: 'manual', count: 5, entered_price: '7.00'};
    Object.assign(manual.price_options[0], {tracks_inventory: true, available_units: 8});
    pos.form.items.push(manual);
    pos.$refs = {priceDialog: {showModal() {}}, priceInput: {focus() {}}};
    pos.openResolution(manual, pos.offer(manual), 2, false);
    assert.equal(pos.priceDraft.originalLineUuid, 'manual');
    assert.equal(pos.priceDraft.originalLineCount, 5);
    assert.equal(pos.priceDraft.amount, 7);
    assert.equal(pos.priceDraft.stock.requested, 9);
    assert.equal(pos.priceDraft.stock.warning, true);
    assert.equal(original.count, 2);
    assert.equal(manual.count, 5);
});
