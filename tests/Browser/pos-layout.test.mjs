import test from 'node:test';import assert from 'node:assert/strict';
import {posCatalogColumns} from '../../resources/js/pos-layout.js';
import {posPreferences} from '../../resources/js/pos-preferences.js';
test('columns use actual catalog width and density rather than whole viewport',()=>{
 assert.equal(posCatalogColumns({width:790}),3);assert.equal(posCatalogColumns({width:350}),1);assert.equal(posCatalogColumns({width:790,density:'compact'}),4);assert.equal(posCatalogColumns({width:790,density:'accessible'}),2);assert.equal(posCatalogColumns({width:1400,density:'list'}),1);
});
test('text enlargement and explicit column caps never force inaccessible narrow cards',()=>{
 assert.equal(posCatalogColumns({width:790,textScale:2}),1);assert.equal(posCatalogColumns({width:790,columns:6}),3);assert.equal(posCatalogColumns({width:790,columns:2}),2);assert.equal(posCatalogColumns({width:0}),1);
});
test('density is a validated visual preference and preserves legacy accessibility settings',()=>{
 assert.equal(posPreferences({}).density,'normal');assert.equal(posPreferences({density:'bogus'}).density,'normal');for(const density of ['compact','normal','accessible','list'])assert.equal(posPreferences({density}).density,density);
 const old=posPreferences({enabled:true,size:2,text:1.5,contrast:true});assert.equal(old.enabled,true);assert.equal(old.size,2);assert.equal(old.text,1.5);assert.equal(old.contrast,true);
});
