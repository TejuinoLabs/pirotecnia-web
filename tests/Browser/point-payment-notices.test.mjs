import test from 'node:test';
import assert from 'node:assert/strict';
import { posQrPayments } from '../../resources/js/pos-qr-payments.js';

const model = () => ({ ...posQrPayments(1), qrBusy: false, form: { warehouse_location_id: '3' } });
const codes = state => state.pointPaymentNotices().map(notice => notice.code);

test('Point identifies loading without showing a misleading missing terminal warning', () => {
    const state = model();
    state.pointStateLoading = true;
    assert.deepEqual(codes(state), ['loading']);
});

test('Point distinguishes missing terminal, occupied terminal and location mismatch', () => {
    const state = model();
    assert.deepEqual(codes(state), ['missing']);
    state.pointTerminal = { location_id: 4, busy: true };
    assert.deepEqual(codes(state), ['busy', 'location']);
    state.pointTerminal = { location_id: 3, busy: false };
    assert.deepEqual(codes(state), []);
    state.qrBusy = true;
    assert.deepEqual(codes(state), ['sending']);
    state.qrBusy = false;
    state.pointPaymentsEnabled = false;
    assert.deepEqual(codes(state), ['disabled']);
});

test('Point exposes a failed lookup and clears that error after a successful retry', async () => {
    const state = model();
    state.api = async () => { throw new Error('Synthetic connection failure'); };
    await state.loadDecorationState();
    assert.deepEqual(codes(state), ['connection']);
    assert.equal(state.pointStateLoading, false);
    state.api = async () => ({ data: { enabled: true, point_enabled: true, terminal: { location_id: 3, busy: false } } });
    await state.loadDecorationState();
    assert.equal(state.pointStateError, '');
    assert.deepEqual(codes(state), []);
});
