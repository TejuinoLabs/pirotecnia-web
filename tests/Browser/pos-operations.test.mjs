import test from 'node:test';
import assert from 'node:assert/strict';
import {posOperations} from '../../resources/js/pos-operations.js';

test('opening approvals persists a non-retained cart before reading its requirements', async () => {
  const calls=[];
  const model={...posOperations(),canRecord:true,form:{items:[{product_id:9}]},draftUuid:'original-cart',draftCreated:false,draftClosed:false,
    async flushDraft(force){calls.push(['flush',force]);this.draftCreated=true;},
    async run(action){await action();},showDialog(name){calls.push(['dialog',name]);},
    async api(path){calls.push(['api',path]);return {data:path==='/operations'?{shift:null}:path==='/shifts'?{shifts:[]}:path==='/authorizations'?{requests:[]}:path==='/payments/pending'?{payments:[]}:{required_authorizations:[{permission:'sales.price.override'}]}};},
  };
  await model.openOperations();
  assert.deepEqual(calls[0],['flush',true]);
  assert.equal(model.operationNeeds[0].permission,'sales.price.override');
  assert.deepEqual(model.form.items,[{product_id:9}]);
  assert.ok(calls.some(c=>c[1]==='/drafts/original-cart'));
});

test('an API rejection keeps the original cart and never confirms a sale as a fallback',async()=>{
  const calls=[];
  const model={...posOperations(),form:{items:[{product_id:9,quantity:2}]},async run(action){try{await action();}catch(e){this.error=e.message;}},async api(path){calls.push(path);throw Error('La autorización venció');}};
  await model.operationCommand('/authorizations/7',{decision:'approve',reason:'Revisión ficticia'});
  assert.equal(model.error,'La autorización venció');
  assert.deepEqual(calls,['/authorizations/7']);
  assert.deepEqual(model.form.items,[{product_id:9,quantity:2}]);
});
