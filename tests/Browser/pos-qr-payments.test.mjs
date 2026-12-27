import test from 'node:test';
import assert from 'node:assert/strict';
import { posQrPayments } from '../../resources/js/pos-qr-payments.js';
const a='10000000-0000-4000-8000-000000000001',b='10000000-0000-4000-8000-000000000002';
globalThis.localStorage={getItem:()=>null,setItem(){}};
const model=()=>({...posQrPayments(1),qrBusy:false,money:value=>'$'+value.toString(),cents:value=>BigInt(Math.round(Number(value)*100)),draftUuid:a});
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
test('QR loading ignores a proxy HTTP host and bypasses static SVG paths',async(t)=>{
    const previousFetch=globalThis.fetch,previousDocument=globalThis.document;t.after(()=>{globalThis.fetch=previousFetch;globalThis.document=previousDocument;});
    globalThis.document={querySelector:()=>null};
    const state=model();let url;
    state.qrSelected={uuid:a,qr_url:`http://proxy.internal/cashier/qr-payments/${a}/qr.svg`};
    globalThis.fetch=async path=>{url=path;return new Response('<svg xmlns="http://www.w3.org/2000/svg"/>',{headers:{'Content-Type':'image/svg+xml'}});};
    await state.loadQrImage();
    assert.equal(url,`/cashier/qr-payments/${a}/qr`);assert.ok(state.qrImageUrl);assert.equal(state.qrImageError,'');
    URL.revokeObjectURL(state.qrImageUrl);
});
test('failed QR fetch retries the same intent without creating a payment or clearing action errors',async(t)=>{
    const previousFetch=globalThis.fetch,previousDocument=globalThis.document;t.after(()=>{globalThis.fetch=previousFetch;globalThis.document=previousDocument;});
    globalThis.document={querySelector:()=>null};
    const state=model(),requests=[];state.qrSelected={uuid:a,qr_url:`/cashier/qr-payments/${a}/qr`};state.qrError='Consulta pendiente';
    globalThis.fetch=async(path,options)=>{requests.push({path,options});return requests.length===1?new Response('Not found',{status:404}):new Response('<svg/>',{headers:{'Content-Type':'image/svg+xml'}});};
    await state.loadQrImage();assert.match(state.qrImageError,/No se pudo/);assert.equal(state.qrImageUrl,null);assert.equal(state.qrImageLoading,false);
    await state.loadQrImage(true);assert.equal(requests.length,2);assert.equal(requests[0].path,requests[1].path);assert.ok(requests.every(r=>!r.options.method||r.options.method==='GET'));
    assert.ok(state.qrImageUrl);assert.equal(state.qrImageError,'');assert.equal(state.qrError,'Consulta pendiente');assert.equal(state.qrSelected.uuid,a);
    URL.revokeObjectURL(state.qrImageUrl);
});
test('HTML login pages and expired QR responses never become QR images',async(t)=>{
    const previousFetch=globalThis.fetch,previousDocument=globalThis.document;t.after(()=>{globalThis.fetch=previousFetch;globalThis.document=previousDocument;});
    globalThis.document={querySelector:()=>null};
    for(const response of [new Response('<html>login</html>',{headers:{'Content-Type':'text/html'}}),new Response('{}',{status:409,headers:{'Content-Type':'application/json'}})]){
        const state=model();state.qrSelected={uuid:a,qr_url:'/qr'};globalThis.fetch=async()=>response;
        await state.loadQrImage();assert.equal(state.qrImageUrl,null);assert.ok(state.qrImageError);assert.equal(state.qrImageLoading,false);
    }
});
test('switching accounts while an image is loading cannot display the previous account QR',async(t)=>{
    const previousFetch=globalThis.fetch,previousDocument=globalThis.document;t.after(()=>{globalThis.fetch=previousFetch;globalThis.document=previousDocument;});
    globalThis.document={querySelector:()=>null};
    let firstResolve;let first=true;globalThis.fetch=async()=>first?(first=false,await new Promise(resolve=>{firstResolve=resolve;})):new Response('<svg/>',{headers:{'Content-Type':'image/svg+xml'}});
    const state=model();state.qrSelected={uuid:a,qr_url:'/qr-a'};const pending=state.loadQrImage();
    state.qrSelected={uuid:b,qr_url:'/qr-b'};await state.loadQrImage();const selectedImage=state.qrImageUrl;
    firstResolve(new Response('old',{status:404}));await pending;
    assert.equal(state.qrImageUrl,selectedImage);assert.equal(state.qrImageError,'');assert.equal(state.qrImageLoading,false);assert.equal(state.qrSelected.uuid,b);
    URL.revokeObjectURL(state.qrImageUrl);
});
test('returning to the payment list clears the previous image error',async()=>{
    const state=model();state.qrImageError='No se pudo cargar el QR.';state.qrSelected=null;
    await state.loadQrImage();assert.equal(state.qrImageError,'');assert.equal(state.qrImageLoading,false);assert.equal(state.qrImageUrl,null);
});
test('Point uses the shared intent flow and leaves amount and terminal selection to the server',async()=>{
    const state=model();let request,opened;
    Object.assign(state,{paymentMethod:'point',pointPaymentsEnabled:true,decorationPaymentsEnabled:true,qrEnabled:false,accountsEnabled:true,captureAccount:()=>({draftRevision:3}),saveAccountFrame:async()=>{},closePayment(){},openQrPayment:p=>{opened=p;},api:async(path,method,body)=>{request={path,method,body};return{data:{uuid:'point-payment',account_uuid:a,payment_channel:'point',amount_cents:2000,status:'created'}};}});
    await state.generateQrPayment();
    assert.equal(request.path,'/drafts/'+a+'/point-payment');assert.equal(request.method,'POST');assert.equal(request.body.revision,3);assert.equal(request.body.amount_cents,undefined);assert.equal(request.body.terminal_id,undefined);assert.equal(opened.payment_channel,'point');assert.equal(state.currentQrHeld(),true);
    state.receiveQrPayments([{...opened,status:'failed'}]);assert.equal(state.currentQrHeld(),false);
});
test('OAuth decoration uses its own server eligibility entry point while preserving legacy QR',async()=>{
    const state=model();let path;
    Object.assign(state,{paymentMethod:'decoration_qr',decorationPaymentsEnabled:true,accountsEnabled:false,flushDraft:async()=>{},closePayment(){},openQrPayment(){},api:async value=>{path=value;return{data:{uuid:'decoration',account_uuid:a,status:'created'}};}});
    await state.generateQrPayment();assert.equal(path,'/drafts/'+a+'/decoration-payment');
});
