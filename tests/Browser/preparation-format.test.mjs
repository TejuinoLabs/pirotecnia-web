import {test} from 'node:test';
import assert from 'node:assert/strict';
import {preparationQuantity,preparationUnits,meaningfulPresentation} from '../../resources/js/preparation-format.js';
test('Display preserves significant decimals and hides only empty presentations',()=>{
 for(const [input,expected] of [['1.000','1'],['1.500','1.5'],['0.001','0.001'],['10000000000000000.125','10000000000000000.125']]) assert.equal(preparationQuantity(input),expected);
 for(const marker of [null,undefined,'N/A','n/a','null','undefined','']) assert.equal(meaningfulPresentation(marker),'');
 assert.equal(meaningfulPresentation('CAKE N/A PLUS'),'CAKE N/A PLUS');
 assert.equal(preparationUnits('1.000','N/A'),'1 unidad');
 assert.equal(preparationUnits('2.000','unidades'),'2 unidades');
 assert.equal(preparationUnits('1.500','pza'),'1.5 pza');
});
