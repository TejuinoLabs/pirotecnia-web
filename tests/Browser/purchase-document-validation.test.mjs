import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window ??= {};
await import('../../resources/js/purchases-workspace.js');
const state = items => {
    const vm=window.purchaseWorkspace();
    vm.mode='import';vm.step=2;vm.form.items=items;vm.form.supplier_name='Proveedor de prueba';vm.form.warehouse_location_id='1';
    return vm;
};
test('unlinked PDF concepts are missing mappings, never duplicate products',()=>{
    const vm=state([{description:'MINI MINA',product_id:''},{description:'COMETA',product_id:null},{description:'LUZ',product_id:''}]);
    assert.equal(vm.documentIssues.length,3);
    assert.deepEqual(vm.documentIssueRows.map(i=>i.key),['missing-0','missing-1','missing-2']);
    assert.ok(vm.documentIssues[0].includes('MINI MINA'));
    assert.ok(vm.documentIssues[2].includes('Concepto 3'));
    assert.equal(vm.documentIssues.some(i=>i.includes('mismo producto')),false);
});
test('shared-stock catalog selections remain separate without blocking import',()=>{
    const vm=state([{description:'A',product_id:7},{description:'B',product_id:''},{description:'C',product_id:'7'},{description:'D',product_id:''}]);
    assert.deepEqual(vm.documentIssueRows.map(i=>i.key),['missing-1','missing-3']);
    assert.deepEqual(vm.sharedDocumentProducts[0].concepts.map(c=>c.index),[0,2]);
    assert.equal(vm.sharedDocumentProducts[0].productId,'7');
    vm.form.items[2].product_id=8;
    assert.deepEqual(vm.sharedDocumentProducts,[]);
});
test('unresolved mappings block confirmation with a short summary instead of repeating the full list',async()=>{
    const vm=state([{description:'A',product_id:''},{description:'B',product_id:''}]);
    vm.form.supplier_name='';vm.taxReviewed=true;
    await vm.nextStep();
    assert.equal(vm.step,2);assert.equal(vm.pending,null);
    assert.match(vm.error,/3 pendientes/);assert.ok(vm.error.length<150);
    assert.equal(vm.documentIssueRows[0].field,'supplier');
});
test('reviewing an issue returns to its editable field and focuses it after the step changes',()=>{
    const vm=state([{description:'A',product_id:''}]);let focused=0,scrolled=0,selector;
    const input={focus(){focused++;},scrollIntoView(){scrolled++;}};
    vm.$nextTick=fn=>fn();vm.$refs={supplierInput:input};vm.$root={querySelector:value=>{selector=value;return input;}};
    vm.error='Pendientes';vm.resolveDocumentIssue(vm.documentIssueRows[0]);
    assert.equal(vm.step,1);assert.equal(vm.error,'');assert.equal(focused,1);assert.equal(scrolled,1);assert.match(selector,/data-purchase-line="0"/);
    vm.form.supplier_name='';vm.resolveDocumentIssue(vm.documentIssueRows[0]);assert.equal(focused,2);
});
test('a reviewed document with unique catalog mappings can advance to confirmation',async()=>{
    const vm=state([{description:'A',product_id:1},{description:'B',product_id:2}]);vm.taxReviewed=true;
    assert.deepEqual(vm.documentIssues,[]);await vm.nextStep();assert.equal(vm.step,3);
});

test('aliases mapped to shared stock can advance without merging their source concepts',async()=>{
    const vm=state([{description:'CAÑON GARRA',product_id:7,quantity:'3',unit_cost:'140'},{description:'CAÑON HULK',product_id:7,quantity:'3',unit_cost:'140'}]);vm.taxReviewed=true;
    await vm.nextStep();assert.equal(vm.step,3);assert.equal(vm.form.items.length,2);assert.equal(vm.sharedDocumentProducts.length,1);
});
test('editing shared-stock purchase lines preserves separate costs and original descriptions',async()=>{
    const vm=state([{product_id:7,quantity:'2',unit_cost:'140',source_description:'CAÑON GARRA'},{product_id:7,quantity:'3',unit_cost:'150',source_description:'CAÑON HULK'}]);
    vm.mode='edit';vm.recordId=12;vm.form.purchase_date='2026-12-21';vm.form.tax='0';let body;
    vm.sendPending=async()=>{body=vm.pending.body;};await vm.saveDocument();
    assert.equal(body.items.length,2);assert.equal(body.items[1].source_description,'CAÑON HULK');assert.equal(body.items[1].unit_cost,'150');assert.equal(vm.error,'');
});

test('new purchase registration includes destination and received state without a separate receipt request',async()=>{
    const vm=state([{product_id:7,quantity:'2',unit_cost:'5'}]);vm.mode='create';vm.form.purchase_date='2026-12-28';vm.form.tax='0';let pending;
    vm.sendPending=async()=>{pending=vm.pending;};await vm.saveDocument();
    assert.equal(pending.body.status,'received');assert.equal(pending.body.administrative_only,false);assert.equal(pending.body.warehouse_location_id,1);assert.equal(pending.path,'purchases');
});
test('registration cannot proceed without a destination and keeps captured lines',async()=>{
    const vm=state([{product_id:7,quantity:'2',unit_cost:'5'}]);vm.mode='create';vm.form.purchase_date='2026-12-28';vm.form.tax='0';vm.form.warehouse_location_id='';
    await vm.saveDocument();assert.equal(vm.pending,null);assert.match(vm.error,/ubicación destino/);assert.equal(vm.form.items[0].quantity,'2');
});
test('PDF registration submits received status at the reviewed destination',async()=>{
    const vm=state([{product_id:7,quantity:'2',unit_cost:'5'}]);vm.step=3;vm.taxReviewed=true;vm.document={token:'synthetic-document'};let pending;
    vm.sendPending=async()=>{pending=vm.pending;};await vm.nextStep();
    assert.equal(pending.body.status,'received');assert.equal(pending.body.warehouse_location_id,1);assert.equal(pending.body.tax_reviewed,true);assert.equal(pending.body.administrative_only,undefined);
});
