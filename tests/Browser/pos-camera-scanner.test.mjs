import test from 'node:test';
import assert from 'node:assert/strict';
import {ScanValidator} from '../../resources/js/product-identification/ScanValidator.js';
import {RegionOfInterest} from '../../resources/js/product-identification/RegionOfInterest.js';
import {ScanSession} from '../../resources/js/product-identification/ScanSession.js';
import {ScannerStateMachine} from '../../resources/js/product-identification/ScannerStateMachine.js';
import {CameraManager} from '../../resources/js/product-identification/CameraManager.js';
import {QRCodeDecoder} from '../../resources/js/product-identification/QRCodeDecoder.js';
import {ProductResolver} from '../../resources/js/product-identification/ProductResolver.js';
import {posScanner} from '../../resources/js/pos-scanner.js';
const candidate = code => ({code, format: 'exact', eligible: true, points: [{x:20,y:20},{x:180,y:20},{x:180,y:180},{x:20,y:180}]});
const recognized = code => ({status: 'recognized', identity: {product_id: 1, presentation_id: 25}, product: {name: 'Producto de prueba', presentation: 'Paquete de 25', sku: code, requires_review: true}});
const size = {width: 200, height: 200};
function stable(gate, code, start = 0) { return [0,200,400].map(t => gate.observe([candidate(code)],start+t)).at(-1); }
test('400ms and three consecutive matching observations are both mandatory', () => {
    const g = new ScanValidator(); assert.equal(stable(g,'00001').code,'00001');
    const h = new ScanValidator(); h.observe([candidate('A')],0); assert.equal(h.observe([candidate('A')],500).code,undefined); assert.equal(h.observe([candidate('A')],600).code,'A');
    assert.throws(() => new ScanValidator({stableDetectionMs:10}),RangeError);
});
test('10 seconds of a held code yields exactly one identification', () => {
    const g = new ScanValidator(); let n = 0;
    for(let t=0;t<=10000;t+=100) if(g.observe([candidate('00001')],t).code)n++;
    assert.equal(n,1);
});
test('temporary failures, ambiguity and one blank frame cannot rearm a code', () => {
    const g = new ScanValidator(); stable(g,'A'); g.observe([],500);g.uncertain();
    assert.equal(stable(g,'A',1000).code,undefined);g.observe([candidate('A'),candidate('B')],1500);
    assert.equal(stable(g,'A',2000).code,undefined);
});
test('confirmed removal permits intentional rescan; different codes independently stabilize', () => {
    const g = new ScanValidator();stable(g,'A');[500,750,1000].forEach(t=>g.observe([],t));assert.equal(stable(g,'A',1100).code,'A');
    let n=0;for(let i=0;i<10;i++)if(stable(g,`000${i}`,2000+i*700).code)n++;assert.equal(n,10);
});
test('partial, competing and rapidly changing codes are rejected', () => {
    const g = new ScanValidator();for(let t=0;t<2000;t+=100)assert.equal(g.observe([candidate(String(t))],t).code,undefined);
    assert.equal(g.observe([candidate('A'),candidate('B')],2100).state,'AMBIGUOUS_CODE');
    assert.equal(g.observe([{...candidate('A'),eligible:false}],2200).code,undefined);
});
test('missed observation resets consecutive stability without clearing accepted identities', () => {
    const g = new ScanValidator();g.observe([candidate('A')],0);g.observe([candidate('A')],200);g.observe([],300);
    assert.equal(g.observe([candidate('A')],400).code,undefined);assert.equal(g.observe([candidate('A')],600).code,undefined);assert.equal(g.observe([candidate('A')],800).code,'A');
});
test('object-fit cover maps portrait, landscape, crop and mirroring correctly', () => {
    const a=RegionOfInterest.source({width:1920,height:1080,viewport:{left:0,top:0,width:400,height:400},guide:{left:100,top:100,width:200,height:200}});
    assert.deepEqual(a,{x:690,y:270,width:540,height:540});
    const b=RegionOfInterest.source({width:1080,height:1920,viewport:{left:0,top:0,width:400,height:400},guide:{left:100,top:100,width:200,height:200}});assert.deepEqual(b,{x:270,y:690,width:540,height:540});
    const source={width:1000,height:500,viewport:{left:0,top:0,width:1000,height:500},guide:{left:100,top:50,width:200,height:200}};
    assert.equal(RegionOfInterest.source({...source,mirrored:true}).x,700);
    assert.equal(RegionOfInterest.inside(candidate('A'),size),true);assert.equal(RegionOfInterest.inside({...candidate('A'),points:[{x:0,y:0},{x:180,y:20},{x:180,y:180},{x:20,y:180}]},size),false);
});
function session(lookup=async code=>recognized(code)) {
    let time=0, feedback=0; const state={};const s=new ScanSession({resolver:new ProductResolver(lookup),now:()=>time,state:c=>Object.assign(state,c),feedback:()=>feedback++});s.start();s.ready();
    return {s,state,feedback:()=>feedback,async observe(code,t){time=t;await s.observe(code===null?[]:[candidate(code)],size);}};
}
test('identification preserves leading zeros and package identity; mandatory physical review has no mutation capability', async () => {
    const e=session();for(const t of [0,200,400])await e.observe('0000000025',t);
    assert.equal(e.state.last.sku,'0000000025');assert.equal(e.state.last.identity.presentation_id,25);assert.equal(e.state.last.presentation,'Paquete de 25');assert.equal(e.feedback(),1);assert.equal(e.s.machine.state,'AWAITING_REVIEW');
    await e.observe('B',1000);assert.equal(e.s.history.length,1);e.s.review('verified');await e.observe('0000000025',1100);assert.equal(e.feedback(),1);assert.equal(e.state.history[0].review,'verified');assert.equal(e.s.opened,true);
});
test('unknown, malformed, rejected and failed lookups never produce identification success', async () => {
    let calls=0;const e=session(async()=>{calls++;return {status:'unknown',message:'Código no registrado'};});await e.s.identify('X');assert.equal(e.feedback(),0);assert.equal(e.s.history.length,0);
    await e.s.identify('');assert.equal(calls,1);assert.equal(e.feedback(),0);
    const f=session(async()=>{throw Error('Sin conexión');});await f.s.identify('00001');assert.equal(f.feedback(),0);assert.match(f.state.error,/conexión/);
});
test('slow lookup cannot overlap; closing and reopening ignores stale completion and stale finally', async () => {
    const pending=[];const e=session(code=>new Promise(done=>pending.push(()=>done(recognized(code)))));
    const first=e.s.identify('00001');await e.s.identify('00002');assert.equal(pending.length,1);
    e.s.close();e.s.start();e.s.ready();const second=e.s.identify('00003');pending.shift()();await first;assert.equal(e.state.busy,true);assert.equal(e.feedback(),0);
    pending.shift()();await second;assert.equal(e.state.last.sku,'00003');assert.equal(e.feedback(),1);
});
test('camera switching invalidates outstanding resolution; interruptions require restart', async () => {
    let finish;const e=session(code=>new Promise(done=>finish=()=>done(recognized(code))));const p=e.s.identify('00001');e.s.pause();e.s.resume();e.s.ready();finish();await p;assert.equal(e.s.history.length,0);assert.equal(e.s.machine.state,'SEARCHING');
});
test('invalid state transitions are rejected', () => {const m=new ScannerStateMachine();assert.throws(()=>m.move('AWAITING_REVIEW'));m.move('INITIALIZING_CAMERA');m.move('SEARCHING');m.move('RESOLVING_PRODUCT');assert.throws(()=>m.move('CANDIDATE_DETECTED'));m.move('CLOSED');});
test('camera resources stop after late permission grant and camera requests prefer 1080p rear', async () => {
    let finish,request,stops=0;const track={stop(){stops++;}};const c=new CameraManager({pause(){},srcObject:null},{secure:true,media:{getUserMedia:r=>{request=r;return new Promise(done=>finish=done);}}});
    const p=c.start();await Promise.resolve();c.stop();finish({getTracks:()=>[track]});await p;assert.equal(stops,1);assert.equal(request.video.width.ideal,1920);assert.equal(request.video.facingMode.ideal,'environment');
});
test('autofocus failures do not block camera; unsupported and bounded controls are safe', async () => {
    let stopped=0;const track={stop(){stopped++;},getCapabilities:()=>({focusMode:['continuous'],zoom:{min:1,max:3}}),getSettings:()=>({deviceId:'rear'}),applyConstraints:async r=>{if(r.advanced[0].focusMode)throw Error('unsupported');}};
    const camera=new CameraManager({pause(){},play:async()=>{}},{secure:true,media:{getUserMedia:async()=>({getTracks:()=>[track],getVideoTracks:()=>[track]}),enumerateDevices:async()=>[]}});
    assert.equal((await camera.start()).cameraActive,true);assert.equal(await camera.constrain('torch',true),false);assert.equal(await camera.constrain('zoom',8),false);assert.equal(await camera.constrain('zoom',2),true);camera.stop();assert.equal(stopped,1);
});
test('native absence and runtime failure use the existing compatible fallback', async () => {
    let loads=0;const fallback=async()=>{loads++;return {javascriptDecoder:async()=>({detectCandidates:async()=>[candidate('00001')]})};};
    const decoder=new QRCodeDecoder({native:null,loadFallback:fallback});assert.equal((await decoder.detect({}))[0].code,'00001');assert.equal(loads,1);
    class Native {static async getSupportedFormats(){return ['qr_code','code_39','code_128','ean_13','ean_8','upc_a','upc_e','data_matrix'];}async detect(){throw Error('native failure');}}
    const d=new QRCodeDecoder({native:Native,loadFallback:fallback});await d.detect({});assert.equal(loads,2);
});
test('POS adapter uses read-only endpoint and manual identification never invokes add or draft persistence', async () => {
    const old=globalThis.fetch;const model={...posScanner(1),base:'/panel-api/cashier',form:{items:[{count:3}]},add(){assert.fail('commercial mutation');},flushDraft(){assert.fail('draft mutation');}};
    try {globalThis.fetch=async(url,options)=>{assert.match(url,/\/panel-api\/products\/identify\?/);assert.equal(options.method,undefined);return {ok:true,json:async()=>({data:recognized('00001')})};};const r=await model.resolveScannerCode('00001');assert.equal(r.product.sku,'00001');assert.deepEqual(model.form.items,[{count:3}]);}finally{globalThis.fetch=old;}
});
test('interruption preserves the pending physical review until operator explicitly resolves it', async () => {
    const e=session();await e.s.identify('00001');e.s.pause();e.s.resume();e.s.ready();assert.equal(e.s.machine.state,'AWAITING_REVIEW');assert.equal(e.state.reviewPending,true);await e.s.identify('00002');assert.equal(e.s.history.length,1);e.s.review('not_found');assert.equal(e.state.history[0].review,'not_found');
});
test('QR quiet-zone near the crop edge is rejected even if decoder found all corners', () => {
    const c={...candidate('QR'),symbology:'qr_code'};assert.equal(RegionOfInterest.inside(c,size),false);
    assert.equal(RegionOfInterest.inside({...c,points:[{x:50,y:50},{x:150,y:50},{x:150,y:150},{x:50,y:150}]},size),true);
});
test('a failed decoding frame interrupts candidate stability but never confirms code removal', async () => {
    const e=session();await e.observe('00001',0);await e.observe('00001',200);e.s.failedFrame();await e.observe('00001',500);await e.observe('00001',700);assert.equal(e.s.history.length,0);await e.observe('00001',900);e.s.review('verified');e.s.failedFrame();await e.observe('00001',3000);assert.equal(e.s.history.length,1);
});
