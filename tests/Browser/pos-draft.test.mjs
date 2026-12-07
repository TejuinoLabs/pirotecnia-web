import test from 'node:test';
import assert from 'node:assert/strict';
import {posDraft} from '../../resources/js/pos-draft.js';
function model(api){return {...posDraft(),api,form:{date:'2026-12-06',warehouse_location_id:1,client_name:'Prueba',items:[{product_id:3,name:'Artículo',price_tier:'unit',count:2,unit_price:'10.00'}]},offer:()=>({unit_price:'10.00'}),cents:p=>BigInt(String(p).replace('.','')),draftReady:true,draftUuid:'8ea21db1-a441-480a-aadb-ab9bde5f2ab2'};}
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
