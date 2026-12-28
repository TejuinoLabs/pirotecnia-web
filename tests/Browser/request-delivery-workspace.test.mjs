import test from 'node:test';
import assert from 'node:assert/strict';
import {requestDeliveryWorkspace} from '../../resources/js/request-delivery-workspace.js';
globalThis.window = {confirm: () => true};
function state(revision = 1) {
    return {shipments: [{uuid: 'shipment-a', revision, mode: 'pickup', status: 'preparing', allowed_transitions: ['ready'], items: [{presentation_id: 9, quantity: 1}]}], items: [{presentation_id: 9, name: 'Cinta', confirmed: 2, unallocated: 1}], history_before: null};
}
function model() {
    const model = requestDeliveryWorkspace({requestId: 7, initial: state()});
    model.init(); model.choose('shipment-a'); return model;
}
const deferred = () => { let resolve; const promise = new Promise(r => { resolve = r; }); return {promise, resolve}; };

test('a lost response retries the exact operation without a second identifier or altered payload', async () => {
    const m = model(); const calls = [];
    m.api = async (path, method, body) => { calls.push(structuredClone({path, method, body})); throw new TypeError('offline'); };
    m.form.customer_note = 'Preparación en curso';
    await m.save();
    m.form.customer_note = 'Otra captura';
    await m.save();
    assert.deepEqual(calls[0], calls[1]);
    assert.ok(m.pending); assert.equal(m.dirty, true);
});

test('refresh preserves the captured revision so a newer remote revision cannot silently overwrite changes', async () => {
    const m = model(); m.form.customer_note = 'Mi captura'; m.markDirty();
    m.api = async () => state(2); await m.refresh();
    assert.equal(m.form.customer_note, 'Mi captura'); assert.equal(m.capturedRevision, 1);
    let body;
    m.api = async (_, method, input) => { if (method === 'POST') { body = input; const e = Error('Conflicto'); e.status = 409; throw e; } return state(2); };
    await m.save();
    assert.equal(body.revision, 1); assert.ok(m.pending); assert.equal(m.state.shipments[0].revision, 2);
    m.reviewPending();
    assert.equal(m.capturedRevision, 2); assert.equal(m.form.customer_note, 'Mi captura'); assert.equal(m.pending, null);
});

test('late refresh cannot replace a newer successful save', async () => {
    const m = model(); const get = deferred();
    m.api = async (_, method) => method === 'POST' ? state(2) : get.promise;
    const refresh = m.refresh(); await m.save(); get.resolve(state(1)); await refresh;
    assert.equal(m.state.shipments[0].revision, 2);
});

test('responses from a previous request and destroyed components cannot replace current state', async () => {
    const m = model(); const post = deferred(); m.api = async () => post.promise;
    const save = m.save(); m.syncRequest(8, state(9)); post.resolve(state(2)); await save;
    assert.equal(m.requestId, 8); assert.equal(m.state.shipments[0].revision, 9);
    const get = deferred(); m.api = async () => get.promise; const refresh = m.refresh(); m.destroy(); get.resolve(state(10)); await refresh;
    assert.equal(m.state.shipments[0].revision, 9);
});

test('history appends older events without duplicate identifiers', async () => {
    const m = model(); m.state.shipments[0].history = [{id: 2}]; m.state.history_before = 2;
    m.api = async () => ({history_before: null, shipments: [{uuid: 'shipment-a', history: [{id: 2}, {id: 1}]}]});
    await m.olderHistory(); assert.deepEqual(m.state.shipments[0].history.map(e => e.id), [2, 1]);
});
