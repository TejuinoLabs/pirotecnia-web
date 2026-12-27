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
    assert.deepEqual(codes(state), ['location']);
    state.pointTerminal = { location_id: 3, busy: false };
    assert.deepEqual(codes(state), []);
    state.qrBusy = true;
    assert.deepEqual(codes(state), ['sending']);
    state.qrBusy = false;
    state.pointPaymentsEnabled = false;
    assert.deepEqual(codes(state), ['unavailable']);
});

test('Point exposes a failed lookup and clears that error after a successful retry', async () => {
    const state = model();
    state.api = async () => { throw new Error('Synthetic connection failure'); };
    await state.loadDecorationState();
    assert.deepEqual(codes(state), ['error']);
    assert.equal(state.pointStateLoading, false);
    state.api = async () => ({ data: { enabled: true, point_enabled: true, terminal: { location_id: 3, busy: false } } });
    await state.loadDecorationState();
    assert.equal(state.pointStateError, '');
    assert.deepEqual(codes(state), []);
});

test('presentation prioritizes one state even when several conditions coexist', () => {
    const state = model();
    Object.assign(state, { pointStateLoading: true, pointStateError: 'Old error', pointPaymentsEnabled: false });
    assert.equal(state.pointPaymentPresentation().code, 'loading');
    state.pointStateLoading = false;
    assert.equal(state.pointPaymentPresentation().code, 'error');
});

test('duplicate terminal lookups share a request and obsolete responses cannot replace the latest result', async () => {
    const state = model();
    const requests = [];
    state.api = () => new Promise(resolve => requests.push(resolve));
    const first = state.loadDecorationState();
    const duplicate = state.loadDecorationState();
    assert.equal(requests.length, 1);
    state.form.warehouse_location_id = 4;
    const second = state.loadDecorationState();
    assert.equal(requests.length, 2);
    requests[1]({ data: { enabled: true, point_enabled: true, terminal: { location_id: 4, busy: false } } });
    await second;
    requests[0]({ data: { enabled: false, point_enabled: false, terminal: null } });
    await Promise.all([first, duplicate]);
    assert.equal(state.pointTerminal.location_id, 4);
    assert.equal(state.pointStateLoading, false);
});

test('combined payment preview uses the existing amounts and hiding the fields clears only that draft plan', () => {
    const state = model();
    state.dueNow = 100000n;
    state.cents = value => BigInt(Math.round(Number(value) * 100));
    state.money = value => '$' + (Number(value) / 100).toFixed(2);
    state.setQrCombined(true);
    state.qrCashPlan = '300.00';
    state.qrTransferPlan = '200.00';
    assert.equal(state.pointElectronicAmountLabel(), '$500.00 MXN');
    state.setQrCombined(false);
    assert.equal(state.pointElectronicAmountLabel(), '$1000.00 MXN');
    assert.equal(state.qrCombined, false);
});
