import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window = {innerWidth: 1440};
await import('../../resources/js/cashier-pos.js');
const {posPriceTier} = await import('../../resources/js/pos-price-tier.js');

function fixture() {
    const pos = window.cashierPOS(1, false, true, true);
    pos.draftUuid = crypto.randomUUID();
    pos.form.items = [];
    pos.accountProductAdded = () => {};
    pos.protectPosState = () => {};
    pos.recordPosAction = () => {};
    const offer = {key: 'presentation:123:unit', presentation_id: 123,
        product_id: 12, unit_price: '10.00', units: 1, label: 'Caja'};
    return {pos, offer, product: {id: 12, name: 'Presentación nueva', price_options: [offer]}};
}

test('new presentation without explicit tier can be added and repriced for this sale', () => {
    const {pos, product, offer} = fixture();
    pos.appendLine(product, offer, 2);
    assert.equal(pos.form.items[0].price_tier, 'unit');
    pos.appendLine(pos.form.items[0], offer, 2, {edit: true, manual: true, price: '8.25'});
    const snapshot = pos.draftSnapshot();
    assert.equal(snapshot.items.length, 1);
    assert.equal(snapshot.items[0].price_tier, 'unit');
    assert.equal(snapshot.items[0].unit_price, '8.25');
    assert.equal(snapshot.items[0].reference_price, '10.00');
    assert.equal(snapshot.items[0].price_state, 'manual');
    assert.equal(snapshot.items[0].presentation_id, 123);
});

test('a recovered cart with a compound tier can be saved without losing its quote or UUID', () => {
    const {pos, product, offer} = fixture();
    pos.appendLine(product, offer, 2, {manual: true, price: '8.25'});
    const line = pos.form.items[0];
    line.price_tier = 'presentation:123:unit';
    const saved = pos.draftSnapshot().items[0];
    assert.equal(saved.price_tier, 'unit');
    assert.equal(saved.line_uuid, line.line_uuid);
    assert.equal(saved.unit_price, '8.25');
    pos.appendLine(product, offer, 1);
    assert.equal(pos.form.items.length, 1);
    assert.equal(pos.form.items[0].count, 3);
    assert.equal(pos.form.items[0].unit_price, '8.25');
});

test('canonical package tier is retained when the offer key identifies a presentation', () => {
    const {pos, product, offer} = fixture();
    offer.key = 'presentation:123:package';
    offer.units = 12;
    pos.appendLine(product, offer, 1);
    assert.equal(pos.draftSnapshot().items[0].price_tier, 'package');
    assert.equal(pos.form.items[0].offer_units, 12);
});

test('editing the price through its dialog retains the selected presentation and saves the quote', async () => {
    const {pos, product, offer} = fixture();
    pos.context = {can_override_prices: true};
    pos.draftReady = true;
    pos.pending = null;
    pos.queueDraftSave = () => {};
    pos.$nextTick = fn => fn();
    pos.$refs = {priceDialog: {showModal() {}, close() {}}, priceInput: {focus() {}}};
    pos.appendLine(product, offer, 2);
    const uuid = pos.form.items[0].line_uuid;
    pos.flushDraft = async () => {};
    pos.api = async () => ({data: {items: [{line_uuid: uuid, product_id:12, presentation_id:123, price_tier:'unit', product:{price_options:[offer]}}]}});
    await pos.editPrice(pos.form.items[0]);
    assert.ok(pos.priceDraft);
    pos.priceInput = '7.50';
    await pos.confirmPrice(false);
    assert.equal(pos.priceDraft, null);
    assert.equal(pos.form.items.length, 1);
    const saved = pos.draftSnapshot().items[0];
    assert.equal(saved.line_uuid, uuid);
    assert.equal(saved.price_tier, 'unit');
    assert.equal(saved.presentation_id, 123);
    assert.equal(saved.unit_price, '7.50');
    assert.equal(saved.reference_price, '10.00');
});

test('every known rate recovers from its own selection key without masking invalid identities', () => {
    for (const rate of ['unit', 'package', 'wholesale_package', 'distributor']) {
        assert.equal(posPriceTier({price_tier: `presentation:123:${rate}`, presentation_id: 123}), rate);
        assert.equal(posPriceTier({key: `presentation:123:${rate}`, presentation_id: 123}), rate);
    }
    for (const value of ['presentation:124:unit', 'presentation:123:invalid', 'invalid']) {
        assert.equal(posPriceTier({price_tier: value, presentation_id: 123}), value);
    }
});

test('catalog price requests also send the canonical rate from a recovered price review', async () => {
    const {pos, product, offer} = fixture();
    pos.context = {can_override_prices: true, can_save_prices: true};
    pos.pending = null;
    pos.$nextTick = fn => fn();
    pos.$refs = {priceDialog: {showModal() {}, close() {}}, priceInput: {focus() {}}};
    pos.queueDraftSave = () => {};
    pos.form.warehouse_location_id = 1;
    offer.unit_price = '0.00';
    offer.requires_price = true;
    pos.openResolution(product, offer, 2);
    pos.priceInput = '8.25';
    const calls = [];
    pos.api = async (path, method, body) => {
        calls.push({path, method, body});
        return {data: {product_id: 12, presentation_id: 123, price_tier: 'unit', unit_price: '8.25'}};
    };
    await pos.confirmPrice(true);
    assert.equal(calls.length, 1);
    assert.equal(calls[0].body.price_tier, 'unit');
    assert.equal(calls[0].body.presentation_id, 123);
    assert.equal(pos.draftSnapshot().items[0].price_tier, 'unit');
});

test('cart price review uses the latest server reference and keeps the entered sale price separate', async () => {
    const {pos, product, offer} = fixture();
    pos.context = {can_override_prices: true};
    pos.draftReady = true;
    pos.form.warehouse_location_id = 1;
    pos.form.client_type_id = 17;
    pos.form.sale_mode = 'cash';
    pos.queueDraftSave = () => {};
    pos.$nextTick = fn => fn();
    pos.$refs = {priceDialog: {showModal() {}, close() {}}, priceInput: {focus() {}}};
    pos.appendLine(product, offer, 2);
    const line = pos.form.items[0], calls = [];
    pos.flushDraft = async () => calls.push('save');
    pos.api = async path => {
        calls.push(path);
        return {data: {items: [{line_uuid: line.line_uuid, product_id:12, presentation_id:123, price_tier:'unit', product:{price_options:[{...offer, unit_price:'12.00'}]}}]}};
    };
    await pos.editPrice(line);
    assert.equal(pos.priceDraft.offer.unit_price, '12.00');
    assert.equal(line.unit_price, '10.00', 'opening the editor never changes the cart price');
    pos.priceInput = '8.25'; await pos.confirmPrice(false);
    let snapshot = pos.draftSnapshot().items[0];
    assert.equal(snapshot.unit_price, '8.25');
    assert.equal(snapshot.reference_price, '12.00');
    assert.equal(pos.offer(line).unit_price, '12.00');
    assert.equal(line.count, 2);
    assert.deepEqual(calls, ['save', '/drafts/'+pos.draftUuid]);
    await pos.editPrice(line); pos.priceInput = '8.00'; await pos.confirmPrice(false);
    snapshot = pos.draftSnapshot().items[0];
    assert.equal(snapshot.unit_price, '8.00'); assert.equal(snapshot.reference_price, '12.00');
    assert.equal(product.price_options[0].unit_price, '10.00', 'catalog source is never mutated by the cart review');
});

test('a late reference response never opens the editor in another account', async () => {
    const {pos, product, offer} = fixture();
    pos.draftReady = true;
    pos.form.warehouse_location_id = 1;
    pos.context = {can_override_prices:true};
    pos.appendLine(product, offer, 2);
    pos.flushDraft = async () => {};
    let release;
    pos.api = async () => new Promise(resolve => {release = resolve;});
    const pending = pos.editPrice(pos.form.items[0]);
    await Promise.resolve(); await Promise.resolve();
    pos.draftUuid = crypto.randomUUID();
    release({data:{items:[]}});
    await pending;
    assert.equal(pos.priceDraft, null);
    assert.equal(pos.form.items[0].unit_price, '10.00');
    assert.equal(pos.busy, false);
});

test('an unavailable price reference preserves the cart and never starts a payment', async () => {
    const {pos, product, offer} = fixture();
    pos.draftReady = true;
    pos.context = {can_override_prices:true};
    pos.appendLine(product, offer, 2, {manual:true, price:'8.25'});
    const before = structuredClone(pos.form.items);
    pos.flushDraft = async () => {};
    pos.api = async () => {throw Object.assign(Error('No se pudo consultar la tarifa vigente.'), {status:503});};
    await pos.editPrice(pos.form.items[0]);
    assert.deepEqual(pos.form.items, before);
    assert.match(pos.error, /tarifa vigente/);
    assert.equal(pos.priceDraft, null);
    assert.equal(pos.pending, null);
    assert.equal(pos.busy, false);
});
