import test from 'node:test';
import assert from 'node:assert/strict';
import {parsePurchasePaste,captureSummary,blankLine} from '../../resources/js/purchase-capture-data.js';

test('TSV preserves missing values, explicit zero and separate commercial lines',()=>{
 const rows=parsePurchasePaste('Descripción\tPresentación\tCantidad\tCosto unitario\tImporte\nCinta\tPaquete\t2\t0\t0\nCinta\tCaja\t3\t\t15.00');
 assert.equal(rows.length,2);assert.notEqual(rows[0].key,rows[1].key);assert.equal(rows[0].unit_cost,'0');assert.equal(rows[1].unit_cost,'');assert.equal(rows[1].presentation,'Caja');assert.equal(rows[1].reviewed,false);assert.equal(rows[1].presentation_id,null);
});
test('quoted CSV and semicolon decimal commas are parsed without guessing thousands',()=>{
 const rows=parsePurchasePaste('Descripción;Cantidad;Costo unitario\n"Cinta; celebración";2,5;4,20');
 assert.equal(rows[0].name,'Cinta; celebración');assert.equal(rows[0].quantity,'2.5');assert.equal(rows[0].unit_cost,'4.20');
 const csv=parsePurchasePaste('Descripción,Cantidad,Costo unitario\n"Cinta, cumpleaños",2,5.00');assert.equal(csv[0].name,'Cinta, cumpleaños');
 assert.throws(()=>parsePurchasePaste('Descripción\tCantidad\nCinta\t1,000.00'));
});
test('ambiguous headers, malformed rows and unterminated quotes are rejected',()=>{
 for(const text of ['Cinta\t2\t5','Descripción\tProducto\nA\tB','Descripción,Cantidad\nA,2,3','Descripción,Cantidad\n"A,2'])assert.throws(()=>parsePurchasePaste(text));
});
test('known subtotal remains visible while pending lines or missing tax leave total incomplete',()=>{
 const rows=[{quantity:'2',unit_cost:'5.25'},blankLine(),{quantity:'1',unit_cost:'0'}];
 assert.deepEqual(captureSummary(rows,''),{known:1050n,pending:1,total:null});
 assert.deepEqual(captureSummary([{quantity:'2',unit_cost:'',amount:'12.00'}],'0'),{known:1200n,pending:0,total:1200n});
 assert.deepEqual(captureSummary([{quantity:'2',unit_cost:'0'}],'0'),{known:0n,pending:0,total:0n});
});
