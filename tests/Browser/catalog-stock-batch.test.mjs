import test from 'node:test';
import assert from 'node:assert/strict';
import {stockBatchReview} from '../../resources/js/catalog-stock-batch.js';
test('a receipt sums quantities instead of replacing the known stock',()=>{assert.match(stockBatchReview({quantity:'10.000'},'receipt','3.500'),/Saldo conocido 13.500/);});
test('a physical count computes the difference and accepts an explicit zero',()=>{assert.match(stockBatchReview({quantity:'10'},'count','7'),/Diferencia -3.000/);assert.match(stockBatchReview({quantity:'10'},'count','0'),/Diferencia -10.000/);});
test('a known receipt with unknown opening stock stays pending until a physical count',()=>{assert.match(stockBatchReview({quantity:null},'receipt','3'),/Saldo inicial por conciliar/);assert.match(stockBatchReview({quantity:'3',initial_balance_pending:true},'receipt','2'),/Saldo conocido 5.000.*Saldo inicial por conciliar/);assert.doesNotMatch(stockBatchReview({quantity:'3',initial_balance_pending:true},'count','5'),/por conciliar/);});
test('receipts reject zero, negative, blank or excess precision',()=>{for(const q of ['0','-1','','1.0001'])assert.throws(()=>stockBatchReview({quantity:'1'},'receipt',q));});
