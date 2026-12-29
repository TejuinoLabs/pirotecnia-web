import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={addEventListener(){},removeEventListener(){}};
globalThis.localStorage={setItem(){},removeItem(){}};
await import('../../resources/js/purchase-quick-capture.js');
function model(){const m=window.purchaseQuickCapture();m.localKey='test';m.id=crypto.randomUUID();m.payload.items=[{key:crypto.randomUUID(),presentation_id:1,name:'Cinta',presentation:'Paquete',quantity:'2',unit_cost:'5.00',amount:'',source_description:'Cinta',reviewed:true,matches:[{private:'transient'}],open:true}];return m;}
function deferred(){let resolve;const promise=new Promise(r=>{resolve=r;});return{resolve,promise};}

test('draft request strips transient autocomplete data and never locks typing while autosaving',async()=>{
 const m=model(),response=deferred();let body;m.api=async(_,method,data)=>{body=data;return response.promise;};
 const save=m.saveDraft();assert.equal(m.saving,true);assert.equal(m.locked,false);assert.equal('matches' in body.payload.items[0],false);response.resolve({revision:1});await save;assert.equal(m.revision,1);
});
test('lost response retries the exact operation then retains newly typed capture for the next revision',async()=>{
 const m=model(),calls=[];m.api=async(_,method,body)=>{calls.push(structuredClone(body));throw new TypeError('offline');};
 await m.saveDraft();m.localVersion++;m.payload.items[0].quantity='3';await m.saveDraft();assert.deepEqual(calls[0],calls[1]);
 m.api=async()=>({revision:1});await m.saveDraft();clearTimeout(m.timer);assert.equal(m.dirty,true);assert.equal(m.payload.items[0].quantity,'3');assert.equal(m.pending,null);
});
test('repeated add-row requests never create multiple empty rows',()=>{
 const m=model();m.changed=()=>{};m.$nextTick=()=>{};m.addLine();assert.equal(m.payload.items.length,2);for(let i=0;i<5;i++)m.addLine();assert.equal(m.payload.items.length,2);
});
test('conflicts retain capture until the user explicitly selects the server version',async()=>{
 const m=model();m.api=async()=>{const e=Error('conflict');e.status=409;throw e;};await m.saveDraft();assert.equal(m.conflict,true);assert.equal(m.payload.items[0].quantity,'2');m.remote={revision:2,payload:{items:[{quantity:'4'}]}};m.useRemote();assert.equal(m.conflict,false);assert.equal(m.payload.items[0].quantity,'4');
});

test('inline product creation preserves captured values and selects the new presentation',async()=>{
 const m=model(),line=m.payload.items[0];m.config.can_create_product=true;m.$nextTick=()=>{};m.changed=()=>{};
 m.openProductCreate(line);assert.equal(m.locked,true);assert.equal(m.productCreate.name,'Cinta');
 m.api=async()=>({id:25,name:'Cinta nueva',presentation:'Paquete de 10',equivalence:'Sin equivalencia verificada'});
 await m.createProduct();assert.equal(line.presentation_id,25);assert.equal(line.quantity,'2');assert.equal(line.unit_cost,'5.00');assert.equal(line.source_description,'Cinta');assert.equal(m.productCreate,null);assert.equal(m.locked,false);
});
test('lost product response retries the same payload',async()=>{
 const m=model();m.config.can_create_product=true;m.$nextTick=()=>{};m.changed=()=>{};m.openProductCreate(m.payload.items[0]);
 const calls=[];m.api=async(_,method,body)=>{calls.push(structuredClone(body));throw new TypeError('offline');};
 await m.createProduct();assert.ok(m.productPending);m.closeProductCreate();assert.ok(m.productCreate);
 m.productCreate.name='Changed after request';m.api=async(_,method,body)=>{calls.push(structuredClone(body));return{id:30,name:'Cinta',presentation:'Paquete'};};
 await m.createProduct();assert.deepEqual(calls[0],calls[1]);assert.equal(m.payload.items[0].presentation_id,30);
});
test('creating from preview keeps source values and requires review before incorporation',async()=>{
 const m=model();m.config.can_create_product=true;m.$nextTick=()=>{};m.preview=[structuredClone(m.payload.items[0])];m.preview[0].presentation_id=null;
 m.openProductCreate(m.preview[0],true);m.api=async()=>({id:31,name:'Cinta',presentation:'Caja'});await m.createProduct();
 assert.equal(m.preview[0].presentation_id,31);assert.equal(m.preview[0].reviewed,false);assert.equal(m.preview[0].quantity,'2');assert.equal(m.payload.items[0].presentation_id,1);
});
test('validation errors keep the product form editable and cancellation preserves the row',async()=>{
 const m=model();m.config.can_create_product=true;m.$nextTick=()=>{};const original=structuredClone(m.payload.items[0]);m.openProductCreate(m.payload.items[0]);
 m.api=async()=>{const error=Error('SKU duplicado');error.status=422;throw error;};await m.createProduct();assert.equal(m.productPending,null);assert.equal(m.productError,'SKU duplicado');m.closeProductCreate();assert.equal(m.productCreate,null);assert.equal(m.payload.items[0].quantity,original.quantity);
});

test('quick registration requires destination without discarding captured values',async()=>{
 const m=model();m.reviewConfirmed=true;let requests=0;m.api=async()=>{requests++;};
 await m.confirmPurchase();assert.equal(requests,0);assert.equal(m.confirmPending,false);assert.match(m.error,/ubicación destino/);assert.equal(m.payload.items[0].quantity,'2');
});
