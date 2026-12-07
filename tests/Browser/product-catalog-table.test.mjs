import test from 'node:test';
import assert from 'node:assert/strict';
import {catalogPreferences,stockLabel} from '../../resources/js/product-catalog-table.js';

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
