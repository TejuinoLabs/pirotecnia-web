import test from 'node:test';
import assert from 'node:assert/strict';
import { navigationPreferences } from '../../resources/js/panel-navigation.js';

test('navigation preferences tolerate invalid storage and unknown modes', () => {
    for (const raw of ['{', 'null', '42', '{"mode":"invisible","groups":null}']) assert.deepEqual(navigationPreferences(raw), {mode:'expanded', groups:{}, accessible:false});
});
test('current route always expands its group while keeping user preferences', () => {
    assert.deepEqual(navigationPreferences('{"mode":"compact","groups":{"catalogue":false,"inventory":true,"bad-key":true,"events":"yes"},"accessible":true}', 'catalogue'), {mode:'compact', groups:{catalogue:true,inventory:true},accessible:true});
});

test('changing to an unmatched URL clears the previous selected module', async () => {
    globalThis.window = {};
    await import('../../resources/js/panel-navigation.js?interaction-tests');
    const attributes = { 'aria-current': 'page' };
    const link = { href: 'http://localhost/inventory', dataset: {}, removeAttribute: key => delete attributes[key] };
    globalThis.document = { querySelectorAll: () => [link] };
    try {
        window.panelNavigation(1, '').syncActive(new URL('http://localhost/not-a-module'));
        assert.equal(attributes['aria-current'], undefined);
    } finally {
        delete globalThis.window;
        delete globalThis.document;
    }
});

test('keyboard navigation includes account-switch disclosure and returns from the last control', async () => {
    globalThis.window = {};
    await import('../../resources/js/panel-navigation.js?keyboard-tests');
    let focused = false;
    const summary = { getClientRects: () => [1], focus: () => { focused = true; } };
    const last = { getClientRects: () => [1] };
    globalThis.document = { activeElement: last, querySelectorAll: selector => {
        assert.ok(selector.includes('#app-sidebar summary'));
        return [summary, last];
    } };
    try {
        const shell = window.panelNavigation(1, ''); shell.mobile = true;
        let prevented = false;
        shell.keyboard({ key: 'Tab', target: { dataset: {} }, preventDefault: () => { prevented = true; } });
        assert.ok(focused && prevented);
    } finally {
        delete globalThis.window;
        delete globalThis.document;
    }
});
