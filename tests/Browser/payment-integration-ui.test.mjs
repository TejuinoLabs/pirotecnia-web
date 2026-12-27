import test from 'node:test';
import assert from 'node:assert/strict';
import { paymentIntegrationUi } from '../../resources/js/payment-integration-ui.js';

test('local aliases survive reload for the same user without changing provider data', () => {
    const storage = new Map();
    globalThis.localStorage = { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) };
    const state = paymentIntegrationUi(1, 'test');
    state.init();
    state.saveAlias('terminal', 10, ' Mostrador ');
    const reloaded = paymentIntegrationUi(1, 'test');
    reloaded.init();
    assert.equal(reloaded.alias('terminal', 10, 'Terminal'), 'Mostrador');
    const other = paymentIntegrationUi(2, 'test');
    other.init();
    assert.equal(other.alias('terminal', 10, 'Terminal'), 'Terminal');
});

test('sensitive actions wait for confirmation and cancellation never submits', () => {
    const state = paymentIntegrationUi(1, 'test');
    let submitted = 0, opened = 0;
    state.$refs = { confirmation: { showModal() { opened++; }, close() {} } };
    const form = { isConnected: true, requestSubmit() { submitted++; } };
    let prevented = 0;
    state.confirmAction({ target: form, preventDefault() { prevented++; } }, 'Cambiar', 'Consecuencia', 'Confirmar');
    assert.equal(opened, 1);
    assert.equal(prevented, 1);
    assert.equal(submitted, 0);
    state.cancelConfirmation();
    assert.equal(submitted, 0);
    state.confirmAction({ target: form, preventDefault() {} }, 'Cambiar', 'Consecuencia', 'Confirmar');
    state.submitConfirmation();
    assert.equal(submitted, 1);
    state.confirmAction({ target: form, preventDefault() { throw Error('Already confirmed'); } });
    assert.equal(state.confirmedForm, null);
});
