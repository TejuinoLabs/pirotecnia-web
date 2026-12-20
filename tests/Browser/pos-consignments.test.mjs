import test from 'node:test';
import assert from 'node:assert/strict';
import {posConsignments} from '../../resources/js/pos-consignments.js';
const model=()=>({...posConsignments(),form:{items:[{product_id:7,quantity:3}],customer_id:8,date:'2026-12-20'},consignmentSelected:4,async run(f){try{await f();}catch(e){this.error=e.message;}},async api(){throw new Error('Sin conexión');}});
test('a rejected payment preserves the original cart and the request for retry',async()=>{
 const m=model();await m.consignmentCommand('payment');const pending=structuredClone(m.consignmentPending);
 assert.equal(m.error,'Sin conexión');assert.deepEqual(m.form.items,[{product_id:7,quantity:3}]);
 m.consignmentMoney='123';await m.consignmentCommand('payment');assert.deepEqual(m.consignmentPending,pending);
});
test('a pending payment cannot be mistaken for a delivery response and clear the cart',async()=>{
 const m=model();m.consignment={account:{id:4}};await m.consignmentCommand('payment');
 await m.deliverConsignment();assert.equal(m.error,'Reintenta primero el movimiento pendiente.');assert.equal(m.form.items.length,1);
});
test('return search uses only exact deliveries provided by the server',()=>{
 const m=model();m.consignment={goods:[{id:1,product_name:'Cake Pachanga',sku:'P-100',presentation_label:'Caja'},{id:2,product_name:'Volcán',sku:'V-100'}]};
 m.consignmentQuery='p-100';assert.deepEqual(m.consignmentReturnRows().map(r=>r.id),[1]);
});
test('a definitive validation failure lets the user correct and submit a new request',async()=>{
 const m=model();m.api=async()=>{const e=new Error('Importe inválido');e.status=422;throw e;};
 await m.consignmentCommand('payment');assert.equal(m.consignmentPending,null);assert.equal(m.form.items.length,1);
});
test('an access revocation after a lost response preserves the frozen request',async()=>{
 const m=model();await m.consignmentCommand('payment');const pending=structuredClone(m.consignmentPending);
 m.api=async()=>{const e=new Error('Acceso revocado');e.status=403;throw e;};
 await m.consignmentCommand('payment');assert.deepEqual(m.consignmentPending,pending);assert.equal(m.form.items.length,1);
});

const deferred=()=>{let resolve,reject;const promise=new Promise((yes,no)=>{resolve=yes;reject=no;});return {promise,resolve,reject};};
test('changing customer cannot display a late account from the previous customer',async()=>{
 const m=model(),oldDetail=deferred();m.consignment={account:{id:99}};
 m.api=async path=>path.endsWith('client_id=8')?{data:{data:[{id:4,state:'open'}]}}:path.endsWith('/4')?oldDetail.promise:path.endsWith('client_id=9')?{data:{data:[{id:5,state:'open'}]}}:{data:{account:{id:5},goods:[]}};
 const old=m.refreshConsignments();await Promise.resolve();await Promise.resolve();
 m.form.customer_id=9;await m.refreshConsignments();
 oldDetail.resolve({data:{account:{id:4},goods:[]}});await old;
 assert.equal(m.consignment.account.id,5);assert.equal(m.consignmentSelected,5);
});
test('selecting another account invalidates an older detail response and its errors',async()=>{
 const m=model(),old=deferred();m.api=async path=>path.endsWith('/4')?old.promise:{data:{account:{id:5}}};
 const first=m.selectConsignment();assert.equal(m.consignment,null);
 m.consignmentSelected=5;await m.selectConsignment();old.reject(new Error('Cuenta anterior falló'));await first;
 assert.equal(m.consignment.account.id,5);assert.equal(m.error,undefined);
});
test('a payment preview cannot overwrite a later return or another account',async()=>{
 const m=model(),old=deferred();m.consignment={goods:[]};m.consignmentMoney='100';m.api=async()=>old.promise;
 const first=m.previewConsignment();m.prepareConsignment('return');
 old.resolve({data:{before_cents:10000,after_cents:0}});await first;
 assert.equal(m.consignmentPreview,null);assert.equal(m.consignmentAction,'return');
});
test('editing an amount invalidates an in-flight preview before the debounce expires',async()=>{
 const m=model(),old=deferred();m.consignment={goods:[]};m.consignmentMoney='100';m.api=async()=>old.promise;
 const first=m.previewConsignment();m.consignmentMoney='200';m.queueConsignmentPreview();clearTimeout(m.consignmentPreviewTimer);
 old.resolve({data:{after_cents:0}});await first;assert.equal(m.consignmentPreview,null);
});
test('refresh preserves a frozen pending operation and its account for retry',async()=>{
 const m=model();m.consignment={account:{id:4}};m.consignmentPending={path:'/consignment-accounts/4/payment',body:{request_id:'same'}};
 const before=structuredClone(m.consignmentPending);await m.refreshConsignments();
 assert.equal(m.consignment.account.id,4);assert.deepEqual(m.consignmentPending,before);
});
