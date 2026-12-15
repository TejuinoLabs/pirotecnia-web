import test from 'node:test';
import assert from 'node:assert/strict';
import {posDraft} from '../../resources/js/pos-draft.js';
function model(api){return {...posDraft(),keepCart:true,api,form:{date:'2026-12-06',warehouse_location_id:1,client_name:'Prueba',items:[{product_id:3,name:'Artículo',price_tier:'unit',count:2,unit_price:'10.00'}]},offer:()=>({unit_price:'10.00'}),cents:p=>BigInt(String(p).replace('.','')),draftReady:true,draftUuid:'8ea21db1-a441-480a-aadb-ab9bde5f2ab2'};}
test('lost save response retries identical UUID/body and then persists edits made while awaiting response',async()=>{
 const calls=[];let attempt=0;
 const m=model(async(path,method,body)=>{if(method==='POST')return {data:{revision:0}};calls.push(structuredClone(body));if(++attempt===1)throw Error('lost');return {data:{revision:attempt}};});
 await assert.rejects(m.flushDraft());m.form.items[0].count=4;await m.flushDraft();assert.deepEqual(calls[0],calls[1]);assert.equal(calls[2].items[0].quantity,'4');assert.notEqual(calls[1].request_id,calls[2].request_id);assert.equal(m.draftUnsaved,false);
});
test('revision conflict preserves the local cart and request for explicit recovery',async()=>{
 const m=model(async(path,method)=>{if(method==='POST')return {data:{revision:0}};const e=Error('stale');e.status=409;throw e;});
 await assert.rejects(m.flushDraft());assert.equal(m.form.items[0].count,2);assert.match(m.draftError,/otra pestaña/);assert.ok(m.draftRequest);
});
test('server restoration keeps pending manual prices and stable presentation identities',async()=>{
 const m=model(async()=>{});await m.applyDraft({uuid:m.draftUuid,revision:2,status:'open',location_id:1,client_name:'Cliente',client_address:'Prueba',client_phone:'',client_permit:'',items:[{product_id:3,price_tier:'unit',quantity:'2.000',unit_price:'8.00',reference_price:'10.00',price_state:'manual',line_uuid:'line',captured_name:'Original',product:{id:3,name:'Canónico',price_options:[{key:'unit',units:1,unit_price:'10.00'}]}}]});
 assert.equal(m.form.items[0].entered_price,'8.00');assert.equal(m.form.items[0].expected_unit_price,'10.00');assert.equal(m.draftSnapshot().items[0].captured_name,'Original');assert.equal(m.draftUnsaved,false);
});
test('a new sale restores the server public default instead of the previous negotiated type',async()=>{
 const m=model(async()=>{});m.context={default_client_type_id:73};m.form.items=[];m.form.client_type_id=17;m.syncCurrentSeason=()=>{};let snapshot;
 m.flushDraft=async()=>{snapshot=m.draftSnapshot();};await m.resetDraft();assert.equal(m.form.client_type_id,73);assert.equal(snapshot.client_type_id,73);assert.equal(m.form.customer_id,null);
});
test('recovering an existing draft keeps its chosen type even when the public default differs',async()=>{
 const m=model(async()=>{});m.context={default_client_type_id:73};m.syncCurrentSeason=()=>{};
 await m.applyDraft({uuid:m.draftUuid,revision:2,status:'open',client_type_id:17,location_id:1,client_name:'',items:[]});assert.equal(m.form.client_type_id,17);
});

test('browser installation identity is shared across accounts but carts are fetched per authenticated device',async()=>{
 const values=new Map(),old=globalThis.localStorage;
 globalThis.localStorage={getItem:key=>values.get(key)||null,setItem:(key,value)=>values.set(key,value)};
 try{const a=model(async()=>({data:{draft:null}}));a.$watch=()=>{};await a.initDraft();const b=model(async()=>({data:{draft:null}}));b.$watch=()=>{};await b.initDraft();assert.equal(a.deviceId,b.deviceId);assert.match(a.deviceId,/^[a-f0-9-]{36}$/i);assert.equal(values.size,1);assert.equal(values.has('psr.pos.device'),true);}finally{globalThis.localStorage=old;}
});


test('cart saving is off by default; payment preparation can persist its recovery record',async()=>{
 let writes=0;const m=model(async(path,method,body)=>{writes++;if(method==='POST')return {data:{revision:0}};assert.equal(body.preserve_cart,false);return {data:{revision:1}};});
 m.keepCart=false;await m.flushDraft();assert.equal(writes,0);m.queueDraftSave();assert.equal(m.draftTimer,null);
 await m.flushDraft(true);assert.equal(writes,2);assert.equal(m.keepCart,false);
});
test('ordinary unretained carts are not restored while pending payment is always recovered',async()=>{
 const old=globalThis.localStorage;globalThis.localStorage={getItem:()=>crypto.randomUUID(),setItem(){}};
 try{
  const calls=[];const m=model(async(path,method)=>{calls.push([path,method]);return {data:{draft:{uuid:'8ea21db1-a441-480a-aadb-ab9bde5f2ab2',status:'open',preserve_cart:false}}};});m.keepCart=false;m.$watch=()=>{};let restored=false;m.applyDraft=async()=>{restored=true;};await m.initDraft();assert.equal(restored,false);assert.ok(calls.some(([path])=>path.endsWith('/suspend')));
  const pending=model(async()=>({data:{draft:{uuid:'8ea21db1-a441-480a-aadb-ab9bde5f2ab2',status:'payment_pending',preserve_cart:false}}}));pending.$watch=()=>{};pending.applyDraft=async d=>{restored=d.status==='payment_pending';};await pending.initDraft();assert.equal(restored,true);
 }finally{globalThis.localStorage=old;}
});

test('applying a code recalculates an unretained cart and refreshes an unchanged saved snapshot',async()=>{
 let saves=0;
 const m=model(async(path,method,body)=>{if(method==='POST')return {data:{revision:0}};saves++;return {data:{revision:saves,promotion_summary:{discount_cents:200},discount_summary:{total_cents:1800,lines:{}},promotion_code_result:{status:'applied',message:'Código válido. Promoción aplicada.'}}};});
 m.keepCart=false;m.locked=false;m.form.sale_mode='cash';m.form.promotion_code='DECORA';
 await m.applyPromotion();assert.equal(m.keepCart,false);assert.equal(saves,1);assert.equal(m.promotionFeedback.status,'applied');assert.match(m.promotionMessage(),/Promoción aplicada/);
 await m.applyPromotion();assert.equal(saves,2,'Apply explicitly recalculates even without cart edits');
 m.form.items[0].count=3;assert.match(m.promotionMessage(),/cambió/);
});
test('promotion application prevents repeated submissions and clears stale amounts on failure',async()=>{
 let release;const m=model(async(path,method)=>{if(method==='POST')return {data:{revision:0}};await new Promise(resolve=>{release=resolve;});throw Error('offline');});
 m.keepCart=false;m.locked=false;m.form.sale_mode='cash';m.form.promotion_code='DECORA';m.draftPromotion={discount_cents:200};m.draftPromotionSummary={total_cents:1800};
 const pending=m.applyPromotion();await new Promise(resolve=>setTimeout(resolve,0));assert.equal(m.promotionApplying,true);await m.applyPromotion();assert.equal(m.draftPromotion,null);assert.equal(m.draftPromotionSummary,null);release();await pending;assert.equal(m.promotionFeedback.status,'error');assert.equal(m.promotionApplying,false);
});

test('promotion labels show the configured name and percentage only for the current valid quote',()=>{
 const m=model(async()=>{});m.form.sale_mode='cash';m.money=value=>'$'+(Number(value)/100).toFixed(2);
 m.draftPromotion={discount_cents:200,benefits:[{name:'Bienvenida',title:'Oferta pública',discount_type:'percent',percentage:12.5,discount_cents:200}]};m.draftPromotionSummary={total_cents:1800};m.draftSavedJson=JSON.stringify(m.draftSnapshot());
 assert.equal(m.appliedPromotions().length,1);assert.equal(m.promotionBenefitLabel(m.appliedPromotions()[0]),'Bienvenida · 12.5% de descuento');
 assert.equal(m.promotionBenefitLabel({title:'Descuento fijo',discount_type:'fixed',percentage:null,discount_cents:150}),'Descuento fijo · $1.50 de descuento');
 m.form.items[0].count=4;assert.deepEqual(m.appliedPromotions(),[]);
});
