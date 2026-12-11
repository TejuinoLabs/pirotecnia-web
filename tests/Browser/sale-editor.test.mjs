import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={};
await import('../../resources/js/sale-editor.js');
function data(){return {sale:{edit_revision:0,client_name:'Cliente',total:'0.30',discount:'0',tax:'0'},items:[{product_id:1,quantity:'1',unit_price:'0.10'},{product_id:2,quantity:'1',unit_price:'0.20'}],products:[],presentations:[],prices:[],history:[]};}
test('sale totals use decimal cents and quantities without binary rounding',()=>{
 const m=window.saleEditor(7);m.apply(data());assert.equal(m.subtotal(),30n);assert.equal(m.total(),30n);m.form.items[0].quantity='0.05';assert.equal(m.lineAmount(m.form.items[0]),1n);m.form.discount='0.25';assert.equal(m.total(),-4n);assert.equal(m.money(m.total()),'−$0.04 MXN');
});
test('lost response keeps identical correction body and idempotency key',async()=>{
 const m=window.saleEditor(7);m.apply(data());m.form.client_name='José';const calls=[];let count=0;m.api=async(path,method,body,key)=>{calls.push({path,method,body:structuredClone(body),key});if(++count===1)throw new TypeError('network');return {...data(),sale:{...data().sale,edit_revision:1,client_name:'José'}};};
 await m.save();assert.ok(m.pending);assert.equal(m.form.client_name,'José');await m.save();assert.deepEqual(calls[0],calls[1]);assert.equal(m.pending,null);assert.equal(m.dirty(),false);
});
test('new product starts with its actual presentation price or an empty amount requiring capture',()=>{
 const m=window.saleEditor(7);m.apply({...data(),presentations:[{id:9,inventory_product_id:2,name:'Caja'}],prices:[{presentation_id:9,price:'25.50'}]});m.add();const line=m.form.items.at(-1);line.product_id='2';m.chooseProduct(line);assert.equal(line.presentation_id,'9');assert.equal(line.unit_price,'25.50');line.product_id='3';m.chooseProduct(line);assert.equal(line.unit_price,'');
});
