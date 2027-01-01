import test from 'node:test';
import assert from 'node:assert/strict';
import {WorkspaceFullscreen, workspacePreferences, storeWorkspace, inspectorProperties} from '../../resources/js/show-designer/workspace.js';

function environment() {
    const doc = new EventTarget(), notices = [], modes = [];
    let focus = 0;
    doc.body = {style: {overflow: 'auto'}};
    doc.activeElement = {focus() { focus++; }};
    doc.fullscreenEnabled = true;
    doc.fullscreenElement = null;
    const sibling = {tagName: 'NAV', inert: false};
    const root = {parentElement: doc.body};
    doc.body.children = [root, sibling];
    root.requestFullscreen = async () => { doc.fullscreenElement = root; doc.dispatchEvent(new Event('fullscreenchange')); };
    doc.exitFullscreen = async () => { doc.fullscreenElement = null; doc.dispatchEvent(new Event('fullscreenchange')); };
    const workspace = new WorkspaceFullscreen(root, {document: doc, onChange: mode => modes.push(mode), onNotice: text => notices.push(text)});
    return {doc, root, workspace, sibling, modes, notices, focus: () => focus};
}

test('native fullscreen targets the entire workspace and tracks browser Escape without touching composition', async () => {
    const e = environment();
    await e.workspace.toggle();
    assert.equal(e.doc.fullscreenElement, e.root);
    assert.equal(e.workspace.mode, 'native');
    e.doc.fullscreenElement = null;
    e.doc.dispatchEvent(new Event('fullscreenchange'));
    assert.equal(e.workspace.mode, 'normal');
    assert.equal(e.focus(), 1);
    for (let i = 0; i < 3; i++) { await e.workspace.toggle(); await e.workspace.toggle(); }
    assert.equal(e.workspace.mode, 'normal');
    assert.equal(e.notices.length, 0);
    e.workspace.destroy();
});

test('rejected fullscreen falls back to CSS, preserves page state and restores focus on exit', async () => {
    const e = environment();
    e.root.requestFullscreen = async () => { throw Error('denied'); };
    await e.workspace.toggle();
    assert.equal(e.workspace.mode, 'expanded');
    assert.equal(e.doc.body.style.overflow, 'hidden');
    assert.equal(e.sibling.inert, true);
    assert.match(e.notices[0], /expandido/);
    await e.workspace.exit();
    assert.equal(e.doc.body.style.overflow, 'auto');
    assert.equal(e.sibling.inert, false);
    assert.equal(e.focus(), 1);
    e.workspace.destroy();
});

test('unavailable fullscreen and component destruction restore existing inert state', async () => {
    const e = environment();
    e.doc.fullscreenEnabled = false;
    e.sibling.inert = true;
    await e.workspace.toggle();
    assert.equal(e.workspace.mode, 'expanded');
    e.workspace.destroy();
    assert.equal(e.sibling.inert, true);
    assert.equal(e.doc.body.style.overflow, 'auto');
    e.doc.fullscreenElement = e.root;
    e.doc.dispatchEvent(new Event('fullscreenchange'));
    assert.deepEqual(e.modes, ['expanded']);
});

test('a pending rejected request cannot expand a destroyed editor', async () => {
    const e = environment(); let reject;
    e.root.requestFullscreen = () => new Promise((_, fail) => { reject = fail; });
    const pending = e.workspace.toggle();
    e.workspace.destroy(); reject(Error('denied')); await pending;
    assert.equal(e.doc.body.style.overflow, 'auto');
    assert.equal(e.notices.length, 0);
});

test('CSS expansion keeps Tab focus inside the workspace and leaves modal focus to the dialog', async () => {
    const e = environment(); e.doc.fullscreenEnabled = false;
    let firstFocus = 0, lastFocus = 0, prevented = 0, modal = false;
    const first = {getClientRects: () => [{}], focus: () => firstFocus++};
    const last = {getClientRects: () => [{}], focus: () => lastFocus++};
    e.root.querySelector = () => modal;
    e.root.querySelectorAll = () => [first, last];
    e.root.contains = element => [first, last].includes(element);
    await e.workspace.toggle();
    e.doc.activeElement = first;
    e.workspace.trapTab({key: 'Tab', shiftKey: true, preventDefault: () => prevented++});
    e.doc.activeElement = last;
    e.workspace.trapTab({key: 'Tab', shiftKey: false, preventDefault: () => prevented++});
    assert.equal(lastFocus, 1); assert.equal(firstFocus, 1); assert.equal(prevented, 2);
    modal = true;
    e.workspace.trapTab({key: 'Tab', shiftKey: false, preventDefault: () => prevented++});
    assert.equal(prevented, 2);
    e.workspace.destroy();
});

test('preference persistence contains only bounded UI preferences, separated by user key', () => {
    const map = new Map(), storage = {getItem: key => map.get(key), setItem: (key, value) => map.set(key, value)};
    const settings = {zoom: 1, grid: true, snap: true, timeline_zoom: 60, pan_x: 10, pan_y: 20};
    const state = workspacePreferences(storage, 'user:1', settings);
    assert.equal(state.leftWidth, 300);
    Object.assign(state, {leftOpen: false, rightWidth: 9999, timeHeight: -100, viewZoom: 2, composition: 'private', fullscreenMode: 'native'});
    storeWorkspace(storage, 'user:1', state);
    assert.equal(JSON.parse(map.get('user:1')).composition, undefined);
    assert.equal(JSON.parse(map.get('user:1')).fullscreenMode, undefined);
    const restored = workspacePreferences(storage, 'user:1', settings);
    assert.equal(restored.rightWidth, 420); assert.equal(restored.timeHeight, 100); assert.equal(restored.viewZoom, 2);
    assert.equal(restored.leftOpen, false);
    assert.equal(workspacePreferences(storage, 'user:2', settings).leftOpen, true);
    assert.equal(workspacePreferences(storage, 'user:2', settings, 390).leftOpen, false);
});

test('unavailable or malformed preference storage retains usable defaults', () => {
    const settings = {zoom: 1, grid: true, snap: true, timeline_zoom: 60};
    for (const storage of [{getItem() { throw Error('blocked'); }}, {getItem() { return '{invalid'; }}]) {
        assert.equal(workspacePreferences(storage, 'user', settings).viewZoom, 1);
    }
});

test('inspector rounds display without reducing stored precision and marks mixed properties', () => {
    const item = {x: .30000000000000004, rotation: 25.123456789, start_ms: 1250, duration_ms: 3333, name: 'Uno'};
    const single = inspectorProperties(item);
    assert.equal(single.props.x, .3); assert.equal(single.props.rotation, 25.123457);
    assert.equal(single.props.start_seconds, 1.25); assert.equal(item.rotation, 25.123456789);
    const multiple = inspectorProperties(item, [item, {...item, x: .7, name: 'Dos'}]);
    assert.equal(multiple.props.x, ''); assert.equal(multiple.props.rotation, 25.123457);
    assert.ok(multiple.mixed.includes('x'));
});
