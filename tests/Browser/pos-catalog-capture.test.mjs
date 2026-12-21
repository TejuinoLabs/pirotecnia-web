import test from 'node:test';
import assert from 'node:assert/strict';
import {posCatalogCapture} from '../../resources/js/pos-catalog-capture.js';

const saved={product_id:42,catalog_product_id:40,presentation_id:7,sku:'NEW'};
const card={id:40,name:'Producto',price_options:[{key:'7:unit',price_tier:'unit',product_id:42,presentation_id:7,unit_price:'25.50'}]};
function model(){
 const m={...posCatalogCapture(),q:'Producto nuevo',context:{can_configure_products:true},form:{warehouse_location_id:3,items:[{product_id:1,count:2}]},shown:[],closed:[],added:[],showDialog(n){this.shown.push(n);},closeDialog(n){this.closed.push(n);},add(p,n){assert.equal(this.locked,false);this.added.push({p,n});},api:async()=>({data:[]})};
 Object.defineProperty(m,'locked',{get(){return this.captureDraft!==null;}});
 return m;
}
async function fill(m){await m.openCapture();Object.assign(m.captureDraft,{sku:'NEW',unit:'caja',unit_price:'25.50',product_role_id:1,identity_confirmed:true,quantity:3});}

test('cancel returns to the same cart and prefilled search remains editable',async()=>{
 const m=model();await m.openCapture();assert.equal(m.captureDraft.name,'Producto nuevo');m.closeCapture();assert.deepEqual(m.form.items,[{product_id:1,count:2}]);assert.equal(m.captureDraft,null);
});
test('save adds the exact created presentation with the requested quantity and preserves existing lines',async()=>{
 const m=model();await fill(m);const calls=[];
 m.api=async(path,method,body)=>{calls.push({path,method,body});return {data:method==='POST'?saved:{products:{data:[card]}}};};
 await m.saveCapture();assert.equal(calls[0].body.identity_confirmed,true);assert.equal(m.added[0].p.selected_tier,'7:unit');assert.equal(m.added[0].n,3);assert.equal(m.form.items.length,1);assert.equal(m.captureDraft,null);
});
test('lost create response can be closed and reopened with the identical recovery request',async()=>{
 const m=model();await fill(m);const requests=[];let fail=true;
 m.api=async(path,method,body)=>{if(method==='POST'){requests.push(structuredClone(body));if(fail){fail=false;throw Error('network');}return {data:saved};}return {data:{products:{data:[card]}}};};
 await m.saveCapture();const recovery=m.captureDraft;m.closeCapture();assert.equal(m.captureDraft,null);assert.ok(m.captureOperations.includes(recovery));m.reopenCaptureOperation(recovery);await m.saveCapture();assert.deepEqual(requests[0],requests[1]);assert.equal(m.added.length,1);
});
test('catalog lookup failure after creation recovers without creating a second product',async()=>{
 const m=model();await fill(m);let posts=0,gets=0;
 m.api=async(path,method)=>{if(method==='POST'){posts++;return {data:saved};}if(gets++===0)throw Error('network');return {data:{products:{data:[card]}}};};
 await m.saveCapture();assert.equal(m.captureResult,saved);await m.saveCapture();assert.equal(posts,1);assert.equal(m.added.length,1);
});
test('validation errors allow correcting the input without losing the sale',async()=>{
 const m=model();await fill(m);m.api=async()=>{const e=Error('Revisa el SKU');e.status=422;throw e;};await m.saveCapture();assert.equal(m.captureRequest,null);assert.equal(m.captureError,'Revisa el SKU');assert.equal(m.form.items.length,1);
});
test('linking a candidate selects its root without automatically creating or selling anything',async()=>{
 const m=model();await fill(m);await m.reuseCapture({id:40,name:'Existente'},true);assert.equal(m.captureDraft.product_id,40);assert.equal(m.captureDraft.name,'');assert.equal(m.added.length,0);assert.equal(m.form.items.length,1);
});
