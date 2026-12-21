import test from 'node:test';
import assert from 'node:assert/strict';
import {catalogPreferences,stockLabel,createCatalogRowOperation} from '../../resources/js/product-catalog-table.js';

test('catalog preferences survive malformed storage and preserve mandatory identity/actions',()=>{
 assert.equal(catalogPreferences('broken').density,'compact');
 assert.deepEqual(catalogPreferences('{"density":"accessible","columns":["inventory","invalid"]}'),{density:'accessible',columns:['product','inventory','actions']});
 assert.deepEqual(catalogPreferences('null'),catalogPreferences('{}'));
 assert.equal(catalogPreferences('{"density":"giant"}').density,'compact');
});
test('stock labels distinguish unknown, partial, recorded zero and non-applicable',()=>{
 assert.equal(stockLabel({registration:'unknown',physical:0,unit:'pz'}),'Sin registro');
 assert.equal(stockLabel({registration:'registered',physical:0,unit:'pz'}),'0 pz');
 assert.equal(stockLabel({registration:'partial',physical:0,unit:'pz'}),'Parcial: 0 pz');
 assert.equal(stockLabel({registration:'not_tracked',physical:0}),'No aplica · sin control');
 assert.match(stockLabel({registration:'registered',physical:3,unit:'pz',pending:true}),/Por conciliar/);
});

test('legacy category column preference becomes sales group without restoring category controls',()=>{
 const preferences=catalogPreferences('{"columns":["category","families"]}');
 assert.deepEqual(preferences.columns,['product','sales_group','families','actions']);
 assert.ok(!catalogPreferences('{}').columns.includes('category'));
});

test('SKU generation suppresses double clicks for one row',async()=>{
 let finish,calls=0;
 const generator=createCatalogRowOperation(async(id,body)=>{calls++;assert.equal(id,7);assert.equal(body.request_id,'same-operation');return new Promise(resolve=>finish=resolve);},()=> 'same-operation');
 const first=generator.assign(7);assert.equal(generator.state(7).busy,true);
 assert.equal(await generator.assign(7),null);assert.equal(calls,1);
 finish({id:7,sku:'0000012345'});assert.equal((await first).sku,'0000012345');assert.equal(generator.state(7),undefined);
});
test('an uncertain SKU response keeps the same request UUID for retry',async()=>{
 const sent=[];let attempt=0;
 const generator=createCatalogRowOperation(async(id,body)=>{sent.push(structuredClone(body));if(++attempt===1)throw Error('Sin conexión');return {id,sku:'0000012345'};},()=> 'frozen-operation');
 await assert.rejects(generator.assign(7),/Sin conexión/);assert.equal(generator.state(7).busy,false);
 await generator.assign(7);assert.deepEqual(sent[0],sent[1]);assert.equal(generator.state(7),undefined);
});
test('a definite SKU conflict clears the operation and does not block other rows',async()=>{
 let count=0;
 const generator=createCatalogRowOperation(async id=>{if(id===7){const error=Error('Revisar referencias');error.status=409;throw error;}return {id,sku:'0000000010'};},()=> 'operation-'+(++count));
 await assert.rejects(generator.assign(7),/Revisar/);assert.equal(generator.state(7),undefined);
 assert.equal((await generator.assign(8)).sku,'0000000010');
});

test('known receipts explicitly retain the pending opening balance in catalog stock labels',()=>{assert.match(stockLabel({registration:'partial',physical:10,unit:'c/12',pending:true,initial_balance_pending:true}),/10 c\/12 · Saldo inicial por conciliar/);});
