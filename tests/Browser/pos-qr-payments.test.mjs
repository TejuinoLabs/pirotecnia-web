import test from 'node:test';
import assert from 'node:assert/strict';
import { posQrPayments } from '../../resources/js/pos-qr-payments.js';
const a='10000000-0000-4000-8000-000000000001',b='10000000-0000-4000-8000-000000000002';
globalThis.localStorage={getItem:()=>null,setItem(){}};
const model=()=>({...posQrPayments(1),money:value=>'$'+value.toString(),cents:value=>BigInt(Math.round(Number(value)*100)),draftUuid:a});
test('an asynchronous QR response stays with its original account after the cashier changes tabs',async()=>{
    const state=model();let resolve;const response=new Promise(r=>resolve=r);const frame={draftRevision:7};let request,opened=0;
    Object.assign(state,{qrEnabled:true,accountsEnabled:true,captureAccount:()=>frame,saveAccountFrame:async()=>{},api:async(path,method,body)=>{request={path,method,body};return response;},closePayment:()=>opened++,openQrPayment:()=>opened++});
    const generating=state.generateQrPayment();await Promise.resolve();assert.equal(state.currentQrHeld(),true);
    state.draftUuid=b;assert.equal(state.currentQrHeld(),false);
    resolve({data:{uuid:'intent-a',account_uuid:a,status:'created',amount_cents:125000}});await generating;
    assert.equal(request.path,'/drafts/'+a+'/qr-payment');assert.equal(request.body.revision,7);assert.equal(state.qrPayments[a].uuid,'intent-a');assert.equal(state.draftUuid,b);assert.equal(opened,0);assert.equal(state.qrBusy,false);
});
test('payment notification updates its account without changing the active account or selected QR',()=>{
    const state=model();state.draftUuid=b;state.qrInitialized=true;state.qrPayments={[a]:{uuid:'a',account_uuid:a,status:'created'}};state.qrSelected={uuid:'b',account_uuid:b};
    state.receiveQrPayments([{uuid:'a',account_uuid:a,account_number:11,amount_cents:125000,status:'approved',paid_at:'2026-12-21T12:00:00Z',applied_at:'2026-12-21T12:00:01Z'}]);
    assert.equal(state.draftUuid,b);assert.equal(state.qrSelected.uuid,'b');assert.match(state.qrNotice,/Cuenta 11/);assert.equal(state.currentQrHeld(),false);
});
test('unknown payments stay protected and expired checkout links cannot be shared',()=>{
    const state=model();state.qrPayments={[a]:{status:'unknown'}};assert.equal(state.currentQrHeld(),true);
    state.qrPayments[a].status='cancelled';assert.equal(state.currentQrHeld(),false);
    state.qrSelected={checkout_url:'https://evil.test/checkout/a'};assert.throws(()=>state.qrShareUrl());
    state.qrSelected={checkout_url:'https://www.mercadopago.com.mx/checkout/a',expires_at:'2020-01-01T00:00:00Z'};assert.throws(()=>state.qrShareUrl());
});
test('the private QR image carries the POS device identity and is not loaded as an anonymous image',async()=>{
    const previousFetch=globalThis.fetch,previousDocument=globalThis.document;let captured;
    globalThis.document={querySelector:()=>null};
    globalThis.fetch=async(url,options)=>{captured={url,options};return{ok:true,headers:{get:()=> 'image/svg+xml'},blob:async()=>new Blob(['<svg/>'],{type:'image/svg+xml'})};};
    const state=model();state.deviceId='synthetic-device';state.qrSelected={uuid:'a',qr_url:'http://localhost/cashier/qr-payments/a/qr.svg'};
    try{await state.loadQrImage();assert.equal(captured.options.headers['X-POS-Device'],'synthetic-device');assert.equal(captured.options.credentials,'same-origin');assert.ok(state.qrImageUrl.startsWith('blob:'));}
    finally{if(state.qrImageUrl)URL.revokeObjectURL(state.qrImageUrl);globalThis.fetch=previousFetch;globalThis.document=previousDocument;}
});
