import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={};
await import('../../resources/js/consignment-admin.js');

test('a confirmed consignment command refreshes administrative rows and totals',async()=>{
 const m=window.consignmentAdmin(),calls=[];m.consignmentSelected=4;m.consignmentReason='Reapertura revisada';
 m.api=async(path,method,body)=>{
  calls.push({path,method,body});
  return method==='POST'?{data:{account:{summary:{state:'open'},goods:[]},receipt:{folio:'COM-1'},status:'confirmed'}}:{data:{data:[{id:4,state:'open'}],totals:{active:1},last_page:1}};
 };
 await m.consignmentCommand('reopen');
 assert.equal(m.totals.active,1);assert.equal(m.rows[0].state,'open');assert.equal(calls.length,2);
 assert.equal(calls[0].body.reason,'Reapertura revisada');assert.equal(m.consignmentPending,null);
});
test('a lost response preserves its pending command without announcing refreshed totals',async()=>{
 const m=window.consignmentAdmin();m.consignmentSelected=4;m.totals={active:0};let calls=0;
 m.api=async()=>{calls++;throw new Error('Sin red');};
 await m.consignmentCommand('reopen');
 assert.equal(calls,1);assert.equal(m.totals.active,0);assert.ok(m.consignmentPending);assert.equal(m.error,'Sin red');
});
