import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window = {innerWidth: 1440};
await import('../../resources/js/cashier-pos.js');

function fixture(price = '10.00', available = 0) {
    const pos = window.cashierPOS(1, false, true, true);
    pos.draftReady = true;
    pos.currentQrHeld = () => false;
    pos.form.items = [];
    pos.accountProductAdded = () => {};
    pos.protectPosState = () => {};
    pos.recordPosAction = () => {};
    const dialogs = [];
    pos.openResolution = (...args) => dialogs.push(args);
    const product = {id: 1, name: 'Producto sin saldo verificado', can_sell: true,
        price_options: [{key: 'unit', price_tier: 'unit', unit_price: price,
            tracks_inventory: true, inventory_registered: false, available_units: available}]};
    return {pos, product, dialogs};
}

for (const available of [0, 2, null]) {
    test(`priced item adds and changes quantity without a modal with stock ${available}`, () => {
        const {pos, product, dialogs} = fixture('10.00', available);
        pos.add(product);
        pos.setCardQuantity(product, '5');
        assert.equal(dialogs.length, 0);
        assert.equal(pos.form.items.length, 1);
        assert.equal(pos.form.items[0].count, 5);
        assert.equal(pos.form.items[0].unit_price, '10.00');
        assert.equal(pos.draftSnapshot().items[0].unit_price, '10.00');
    });
}

test('a real missing price still requests a price and never invents a zero-price sale', () => {
    const {pos, product, dialogs} = fixture('0.00');
    pos.add(product);
    assert.equal(dialogs.length, 1);
    assert.equal(pos.form.items.length, 0);
});

test('a captured sale-only price stays intact while increasing a zero-stock line', () => {
    const {pos, product, dialogs} = fixture();
    pos.appendLine(product, pos.offer(product), 1, {price: '8.25', manual: true});
    pos.setCardQuantity(pos.form.items[0], '6');
    assert.equal(dialogs.length, 0);
    assert.equal(pos.form.items[0].count, 6);
    assert.equal(pos.form.items[0].entered_price, '8.25');
    assert.equal(pos.form.items[0].unit_price, '8.25');
});
