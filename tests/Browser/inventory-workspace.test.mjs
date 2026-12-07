import test from 'node:test';
import assert from 'node:assert/strict';
import {stockCell,stockRegistrationLabel} from '../../resources/js/inventory-workspace.js';

test('inventory workspace distinguishes unknown, zero, partial, absent and not tracked',()=>{
 assert.equal(stockCell({stock_registration:'unknown',physical_stock:0},'physical_stock'),'Sin registro');
 assert.equal(stockCell({stock_registration:'registered',physical_stock:0},'physical_stock'),'0');
 assert.equal(stockCell({stock_registration:'partial',physical_stock:3},'physical_stock'),'Parcial: 3');
 assert.equal(stockCell({stock_registration:'not_tracked',tracks_inventory:false,physical_stock:0},'physical_stock'),'No aplica');
 assert.equal(stockCell({},'incoming_stock'),'—');
 assert.equal(stockCell({in_transit_stock:0},'in_transit_stock'),'0');
 assert.equal(stockCell({in_transit_stock:'2.500'},'in_transit_stock'),'2.5');
});

test('registration labels use the server state and never infer registration from an absent value',()=>{
 assert.equal(stockRegistrationLabel({stock_registration:'not_tracked'}),'No aplica');
 assert.equal(stockRegistrationLabel({stock_registration:'unknown'}),'Sin registro');
 assert.equal(stockRegistrationLabel({stock_registration:'registered'}),'Registrado');
 assert.equal(stockRegistrationLabel({}),'Sin información');
 assert.equal(stockCell({stock_registration:'not_tracked',physical_stock:0},'physical_stock'),'No aplica');
});
