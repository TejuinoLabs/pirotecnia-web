import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window ??= {};
await import('../../resources/js/purchases-workspace.js');
const state = items => {
    const vm=window.purchaseWorkspace();
    vm.mode='import';vm.step=2;vm.form.items=items;vm.form.supplier_name='Proveedor de prueba';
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
test('actual repeated catalog selections are identified independently from unlinked rows',()=>{
    const vm=state([{description:'A',product_id:7},{description:'B',product_id:''},{description:'C',product_id:'7'},{description:'D',product_id:''}]);
    assert.deepEqual(vm.documentIssueRows.map(i=>i.key),['missing-1','duplicate-2','missing-3']);
    assert.match(vm.documentIssues[1],/Concepto 3 · C/);
    assert.match(vm.documentIssues[1],/concepto 1/);
    vm.form.items[2].product_id=8;
    assert.equal(vm.documentIssueRows.some(i=>i.key.startsWith('duplicate')),false);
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
