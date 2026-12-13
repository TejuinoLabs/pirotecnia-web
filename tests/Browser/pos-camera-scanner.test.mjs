import test from 'node:test';
import assert from 'node:assert/strict';
import {ScanPresence} from '../../resources/js/pos-scan-presence.js';
import {posScanner} from '../../resources/js/pos-scanner.js';
import {PosCameraScanner} from '../../resources/js/pos-camera-scanner.js';

test('a barcode held in hundreds of frames counts once; elapsed time alone never rearms it', () => {
    const gate = new ScanPresence(); let count = 0;
    for (let i = 0; i < 1000; i++) if (gate.observe('00002', i * 160) !== null) count++;
    assert.equal(count, 1);
    assert.equal(gate.observe(null, 160001), null); assert.equal(gate.observe('00002', 180000), null);
    assert.equal(gate.observe('00002', 190000), null);
});
test('removal and stable re-presentation permit intentional repeats and different codes retain zeros', () => {
    const gate = new ScanPresence(); assert.equal(gate.observe('00002', 0), null); assert.equal(gate.observe('00002', 160), '00002');
    for (const t of [320, 480, 640, 800]) gate.observe(null, t);
    assert.equal(gate.observe('00002', 960), null); assert.equal(gate.observe('00002', 1120), '00002');
    gate.observe('00003', 1280); assert.equal(gate.observe('00003', 1440), '00003');
});
test('unstable and multiple-code frames never silently rearm a held barcode', () => {
    const gate = new ScanPresence(); gate.observe('A', 0); gate.observe('A', 100);
    gate.observe(null, 200); gate.uncertain(); gate.observe(null, 1000); assert.equal(gate.observe('A', 1200), null);
    gate.observe('B', 1300); gate.observe('C', 1400); assert.equal(gate.observe('B', 1500), null);
});

function model() {
    const m = {...posScanner(7), form: {warehouse_location_id: 1, client_type_id: 2, items: []}, locked: false, keepCart: false, prefs: {}, error: '',
        add(p) { const o = p.price_options[0]; const result = {status: 'added', product: p.name, presentation: o.presentation, quantity: 1}; this.form.items.push(p); return result; },
        scannerFeedback() {}, flushDraft: async () => {},
    };
    return m;
}
const recognized = {scanContext: {location: 1, type: 2}, identity: {product_id: 9}, product: {id: 1, name: 'Producto', price_options: [{key: 'p:unit', product_id: 9, presentation_id: 4, price_tier: 'unit', presentation: 'Caja'}]}};
test('scans enter the existing add path with the exact presentation and cart-saving policy', async () => {
    const m = model(); let saved = 0; m.keepCart = true; m.flushDraft = async () => { saved++; };
    const result = await m.processScannedProduct(recognized, () => true, () => {});
    assert.equal(result.status, 'added'); assert.equal(m.form.items[0].selected_tier, 'p:unit'); assert.equal(m.form.items[0].price_options[0].presentation_id, 4); assert.equal(saved, 1);
});
test('a manual-price or inventory review must actually finish before reporting success', async () => {
    const m = model(); m.add = () => { m.priceDraft = {}; }; let paused = false, resolved = false;
    const processing = m.processScannedProduct(recognized, () => true, () => { paused = true; }).then(r => { resolved = true; return r; });
    await Promise.resolve(); assert.equal(paused, true); assert.equal(resolved, false);
    m.scannerLineProcessed(9, 'unit', {status: 'added', quantity: 2}); assert.equal((await processing).quantity, 2);
    const second = m.processScannedProduct(recognized, () => true, () => {}); m.finishScannerReview({status: 'cancelled'}); assert.equal((await second).status, 'cancelled');
});
test('changed point, locked cart, closed scanner and failed draft saves never replay cart additions', async () => {
    const m = model(); const changed = {...recognized, scanContext: {location: 99, type: 2}};
    assert.equal((await m.processScannedProduct(changed, () => true, () => {})).status, 'blocked');
    assert.equal((await m.processScannedProduct(recognized, () => false, () => {})).status, 'blocked'); assert.equal(m.form.items.length, 0);
    m.keepCart = true; m.flushDraft = async () => { throw Error('network'); };
    const result = await m.processScannedProduct(recognized, () => true, () => {}); assert.equal(result.status, 'added'); assert.match(result.warning, /no vuelvas a agregarlo/); assert.equal(m.form.items.length, 1);
});

function environment(media, overrides = {}) {
    const previous = Object.fromEntries(['document', 'window', 'MutationObserver'].map(k => [k, globalThis[k]]));
    const listeners = new Map(); globalThis.document = {body: {}, visibilityState: 'visible', createElement: () => ({width: 0, height: 0}), addEventListener: (n, f) => listeners.set(n, f), removeEventListener: n => listeners.delete(n)};
    globalThis.window = {addEventListener: (n, f) => listeners.set(n, f), removeEventListener: n => listeners.delete(n)};
    globalThis.MutationObserver = class {observe() {} disconnect() {}};
    const state = {}; const video = {srcObject: null, pause() {}, async play() {}}, root = {isConnected: true};
    const scanner = new PosCameraScanner({video, root, media, secure: true, state: change => Object.assign(state, change), resolve: async () => ({status: 'recognized'}), process: async () => ({status: 'added'}), loadDecoder: async () => ({javascriptDecoder: () => ({detect: async () => []})}), detector: null, ...overrides});
    scanner.schedule = () => {};
    return {scanner, state, video, listeners, cleanup() { scanner.destroy(); for (const [key, value] of Object.entries(previous)) { if (value === undefined) delete globalThis[key]; else globalThis[key] = value; } }};
}
function stream() {
    const track = {stopped: 0, stop() { this.stopped++; }, getSettings: () => ({deviceId: 'rear'}), getCapabilities: () => ({torch: true}), applyConstraints: async () => {}};
    return {track, getTracks: () => [track], getVideoTracks: () => [track]};
}
test('camera tracks stop on close, hidden page, navigation and destruction', async () => {
    const streams = []; const env = environment({async getUserMedia() { const s = stream(); streams.push(s); return s; }, enumerateDevices: async () => [{kind: 'videoinput', deviceId: 'rear', label: 'Trasera'}]});
    try {
        await env.scanner.open(); await env.scanner.torch(); assert.equal(env.state.torchOn, true); env.scanner.close(); assert.equal(streams[0].track.stopped, 1); assert.equal(env.video.srcObject, null);
        await env.scanner.open(); document.visibilityState = 'hidden'; env.listeners.get('visibilitychange')(); assert.equal(streams[1].track.stopped, 1);
        document.visibilityState = 'visible'; await env.scanner.open(); env.listeners.get('livewire:navigating')(); assert.equal(streams[2].track.stopped, 1);
        await env.scanner.open(); env.scanner.destroy(); assert.equal(streams[3].track.stopped, 1);
    } finally { env.cleanup(); }
});
test('permission denial is Spanish and late permission streams are released after close', async () => {
    const denied = environment({getUserMedia: async () => { throw {name: 'NotAllowedError'}; }});
    try { await denied.scanner.open(); assert.match(denied.state.error, /Autoriza/); assert.equal(denied.state.cameraActive, false); } finally { denied.cleanup(); }
    let permission; const late = stream(), env = environment({getUserMedia: () => new Promise(done => { permission = done; })});
    try { const opening = env.scanner.open(); await Promise.resolve(); env.scanner.close(); permission(late); await opening; assert.equal(late.track.stopped, 1); assert.equal(env.video.srcObject, null); } finally { env.cleanup(); }
});
test('lookup requests never overlap and close prevents a late response from mutating the cart', async () => {
    let done, lookups = 0, processed = 0;
    const env = environment({}, {resolve: () => { lookups++; return new Promise(resolve => { done = resolve; }); }, process: async () => { processed++; return {status: 'added'}; }});
    try { env.scanner.opened = true; const first = env.scanner.submit('00002', true); await env.scanner.submit('00003', true); assert.equal(lookups, 1); env.scanner.close(); done({status: 'recognized'}); await first; assert.equal(processed, 0); } finally { env.cleanup(); }
});
test('unknown, ambiguous and network failures leave the cart unchanged', async () => {
    let processed = 0, result = {status: 'unknown', message: 'Código no registrado'};
    const env = environment({}, {resolve: async () => { if (result instanceof Error) throw result; return result; }, process: async () => { processed++; }});
    try { env.scanner.opened = true; await env.scanner.submit('00002', true); assert.match(env.state.error, /no registrado/); result = {status: 'ambiguous', message: 'Varios registros'}; await env.scanner.submit('00003', true); result = Error('network'); await env.scanner.submit('00004', true); assert.match(env.state.error, /Sin conexión/); assert.equal(processed, 0); } finally { env.cleanup(); }
});
test('native detection is used only when all required formats are supported; otherwise JavaScript is mandatory', async () => {
    let loads = 0; class Native {static async getSupportedFormats() { return ['qr_code']; } async detect() { return []; }}
    const env = environment({}, {detector: Native, loadDecoder: async () => { loads++; return {javascriptDecoder: () => ({name: 'fallback'})}; }});
    try { assert.equal((await env.scanner.createDecoder()).name, 'fallback'); assert.equal(loads, 1); Native.getSupportedFormats = async () => ['code_39']; assert.equal((await env.scanner.createDecoder()).name, 'fallback'); Native.getSupportedFormats = async () => ['code_39', 'code_128', 'ean_13', 'ean_8', 'qr_code', 'upc_a', 'upc_e', 'data_matrix']; assert.equal((await env.scanner.createDecoder()).native, true); assert.equal(loads, 2); } finally { env.cleanup(); }
});

test('manual input remains functional even when the lazy camera module could not load', async () => {
    const m = model(); m.scannerOpen = true; m.scanner.continuous = false; m.scanner.manual = '00002'; m.$root = {}; m.closeScanner = () => { m.scannerOpen = false; };
    let code; m.resolveScannerCode = async value => { code = value; return {...recognized, status: 'recognized'}; };
    await m.scannerManual(); assert.equal(code, '00002'); assert.equal(m.form.items.length, 1); assert.equal(m.scannerOpen, false);
});

test('a cart limit rejected after a price review resolves without marking a scan successful', async () => {
    const m = model(); m.add = () => { m.priceDraft = {}; };
    const waiting = m.processScannedProduct(recognized, () => true, () => {});
    m.scannerLineProcessed(9, 'unit', {status: 'blocked', message: 'Máximo 50 presentaciones distintas por venta.'});
    const result = await waiting; assert.equal(result.status, 'blocked'); assert.equal(m.form.items.length, 0);
});


test('rapid different camera scans are queued and resolved serially without losing their intent', async () => {
    const requested = [], pending = []; let concurrent = 0, maximum = 0;
    const env = environment({}, {resolve: code => { requested.push(code); concurrent++; maximum = Math.max(maximum, concurrent); return new Promise(resolve => pending.push(() => { concurrent--; resolve({status:'recognized'}); })); }, process: async () => ({status:'added'})});
    try {
        env.scanner.opened = true; env.scanner.continuous = true;
        const first = env.scanner.submit('00002'); await env.scanner.submit('00003'); await env.scanner.submit('00004');
        assert.deepEqual(requested, ['00002']); assert.equal(env.state.queued, 2);
        pending.shift()(); await first; await Promise.resolve(); assert.deepEqual(requested, ['00002','00003']);
        pending.shift()(); await new Promise(done=>setTimeout(done,0)); assert.deepEqual(requested, ['00002','00003','00004']);
        pending.shift()(); await new Promise(done=>setTimeout(done,0)); assert.equal(maximum, 1); assert.equal(env.state.queued, 0);
    } finally { env.cleanup(); }
});

test('continuous scanning is the default and explicit repeat adds through the same resolver', async () => {
    assert.equal(posScanner(1).scanner.continuous, true);
    const codes = [];
    const env = environment({}, {resolve: async code => { codes.push(code); return {status: 'recognized'}; }, process: async () => ({status: 'added'})});
    try {
        env.scanner.opened = true; env.scanner.continuous = true;
        await env.scanner.submit('0523480123');
        assert.equal(env.scanner.opened, true); assert.equal(env.state.repeatAvailable, true);
        await env.scanner.repeat(); assert.deepEqual(codes, ['0523480123', '0523480123']);
        env.scanner.close(); await env.scanner.repeat(); assert.equal(codes.length, 2);
    } finally { env.cleanup(); }
});
test('zoom is optional, bounded, and constraint failures leave the scanner usable', async () => {
    const applied = [];
    const env = environment();
    try {
        env.scanner.opened = true;
        env.scanner.stream = {getVideoTracks: () => [{getCapabilities: () => ({zoom: {min: 1, max: 3}}), applyConstraints: async value => applied.push(value)}], getTracks: () => []};
        await env.scanner.zoom(2); assert.deepEqual(applied, [{advanced: [{zoom: 2}]}]);
        await env.scanner.zoom(4); assert.equal(applied.length, 1);
        env.scanner.stream.getVideoTracks = () => [{getCapabilities: () => ({}), applyConstraints: async () => assert.fail('unsupported zoom')}];
        await env.scanner.zoom(2); assert.equal(env.scanner.opened, true);
    } finally { env.cleanup(); }
});

test('decoder startup failures release the camera and retain manual resolution', async () => {
    const mediaStream = stream();
    const env = environment({getUserMedia: async () => mediaStream, enumerateDevices: async () => []}, {loadDecoder: async () => ({javascriptDecoder: async () => { throw {name: 'DecoderLoadError'}; }})});
    try {
        await env.scanner.open(); assert.equal(mediaStream.track.stopped, 1); assert.equal(env.video.srcObject, null);
        assert.match(env.state.error, /lector local/); assert.equal(env.state.starting, false);
        await env.scanner.submit('0523480123', true); assert.equal(env.state.last.status, 'added');
    } finally { env.cleanup(); }
});
test('queued and explicit repeat scans retain barcode format without normalizing QR strings', async () => {
    const seen = []; let finish;
    const env = environment({}, {resolve: (code, signal, format) => { seen.push([code, format]); return new Promise(done => { finish = done; }); }});
    try {
        env.scanner.opened = true; env.scanner.continuous = true;
        const first = env.scanner.submit('0012345678905', false, 'ean_13');
        await env.scanner.submit('0523480123', false, 'exact');
        finish({status: 'recognized'}); await first;
        assert.deepEqual(seen, [['0012345678905', 'ean_13'], ['0523480123', 'exact']]);
        finish({status: 'recognized'}); await new Promise(done => setTimeout(done, 0));
        const repeated = env.scanner.repeat(); assert.deepEqual(seen[2], ['0523480123', 'exact']);
        finish({status: 'recognized'}); await repeated;
    } finally { env.cleanup(); }
});
