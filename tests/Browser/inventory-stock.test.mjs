import test from 'node:test';
import assert from 'node:assert/strict';
import { inventoryStockValue } from '../../resources/js/inventory-stock.js';
test('missing physical records are distinct from a verified zero', () => {
    assert.equal(inventoryStockValue({stock_registration:'unknown',physical_stock:0},'physical_stock'),'Sin registro');
    assert.equal(inventoryStockValue({stock_registration:'registered',physical_stock:0},'physical_stock'),0);
    assert.equal(inventoryStockValue({stock_registration:'unknown',available_stock:0},'available_stock'),'Sin registro');
});
test('aggregate partial stock labels the known subtotal without changing reservations', () => {
    const row={stock_registration:'partial',physical_stock:12,available_stock:9,reserved_stock:3};
    assert.equal(inventoryStockValue(row,'physical_stock'),'Parcial: 12');
    assert.equal(inventoryStockValue(row,'available_stock'),'Parcial: 9');
    assert.equal(inventoryStockValue(row,'reserved_stock'),3);
});
