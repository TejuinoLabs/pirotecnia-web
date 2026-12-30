import test from 'node:test';
import assert from 'node:assert/strict';
import {physicalCountMilli,physicalCountDifference} from '../../resources/js/physical-count.js';
test('physical preview accepts explicit zero and three decimals without floating point differences',()=>{assert.equal(physicalCountMilli('0'),0);assert.equal(physicalCountMilli('1,125'),1125);assert.equal(physicalCountDifference('1.1','1.101'),'Diferencia preliminar: +0.001');assert.match(physicalCountDifference(10,0),/-10$/);});
test('empty is not zero and unknown stock stays distinct from a registered balance',()=>{assert.equal(physicalCountDifference(0,''),'Captura el conteo físico');assert.match(physicalCountDifference(0,0,false),/^Primer registro/);for(const value of ['', '-1','1.0001','NaN','Infinity','1e3'])assert.throws(()=>physicalCountMilli(value));});
