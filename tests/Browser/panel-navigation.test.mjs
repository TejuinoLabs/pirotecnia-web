import test from 'node:test';
import assert from 'node:assert/strict';
import { navigationPreferences } from '../../resources/js/panel-navigation.js';

test('navigation preferences tolerate invalid storage and unknown modes', () => {
    for (const raw of ['{', 'null', '42', '{"mode":"invisible","groups":null}']) assert.deepEqual(navigationPreferences(raw), {mode:'expanded', groups:{}, accessible:false});
});
test('current route always expands its group while keeping user preferences', () => {
    assert.deepEqual(navigationPreferences('{"mode":"compact","groups":{"catalogue":false,"inventory":true,"bad-key":true,"events":"yes"},"accessible":true}', 'catalogue'), {mode:'compact', groups:{catalogue:true,inventory:true},accessible:true});
});
