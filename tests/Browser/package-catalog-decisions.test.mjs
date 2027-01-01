import test from 'node:test';
import assert from 'node:assert/strict';
import {catalogDecisionIssues} from '../../resources/js/package-catalog-decisions.js';
const items = Array.from({length:14}, (_,index) => ({index,name:`Servicio ${index+1}`,duplicates:[{id:index+10,can_update:true,fingerprint:`fingerprint-${index}`,legacy_contracts:2}]}));
const decisions = () => Object.fromEntries(items.map(i => [i.index,{index:i.index,name:i.name,action:'update',package_id:i.duplicates[0].id,fingerprint:i.duplicates[0].fingerprint,preserve_legacy_observation:true}]));
test('all fourteen updates with two preserved legacy contracts can be submitted', () => {
    assert.deepEqual(catalogDecisionIssues(items, decisions()), []);
});
test('an unresolved earlier service identifies its row rather than silently blocking the bottom button', () => {
    const input = decisions();input[0].action='';
    assert.deepEqual(catalogDecisionIssues(items,input).map(i=>[i.index,i.field]),[[0,'action']]);
});
test('missing legacy confirmation identifies the correct checkbox', () => {
    const input=decisions();input[7].preserve_legacy_observation=false;
    assert.deepEqual(catalogDecisionIssues(items,input).map(i=>[i.index,i.field]),[[7,'legacy']]);
});
test('invalid saved names and stale or removed targets produce recoverable validation messages', () => {
    const input=decisions();delete input[0].name;input[1].fingerprint='stale';input[2].package_id=10000;
    assert.deepEqual(catalogDecisionIssues(items,input).map(i=>[i.index,i.field]),[[0,'name'],[1,'target'],[2,'target']]);
});
test('renaming detects normalized source names and duplicate names', () => {
    const input=decisions();input[0]={name:'Paquete SÉRVICIO 1',action:'rename'};
    input[1]={name:'Nuevo',action:'rename'};input[2]={name:'Núévo',action:'rename'};
    assert.deepEqual(catalogDecisionIssues(items,input).map(i=>i.index),[0,2]);
});
test('all skipped services cannot submit an empty import', () => {
    const input=decisions();for(const d of Object.values(input)) d.action='skip';
    assert.match(catalogDecisionIssues(items,input)[0].message,/al menos un servicio/);
});
