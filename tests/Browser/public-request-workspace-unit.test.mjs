import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={};
await import('../../resources/js/public-request-workspace.js');

test('request errors remain Spanish and never expose server implementation details',async()=>{
 const model=window.publicRequestWorkspace(1);model.$root={dataset:{workflowCsrf:'token-de-prueba'}};
 const original=globalThis.fetch;
 try{
  for(const status of [401,403,404,419,429,500]){
   globalThis.fetch=async(_url,options)=>{assert.equal(options.credentials,'same-origin');assert.equal(options.headers['X-CSRF-TOKEN'],'token-de-prueba');return {ok:false,status,json:async()=>({message:'SQLSTATE private failure'})};};
   await assert.rejects(model.api('/public-requests'),error=>!error.message.includes('SQLSTATE')&&error.message.length>10);
  }
 }finally{globalThis.fetch=original;}
});
test('out of order employee search cannot replace the current results',async()=>{
 const model=window.publicRequestWorkspace(1),pending=[];
 model.api=()=>new Promise(resolve=>pending.push(resolve));
 model.employeeQuery='María';const first=model.searchEmployees();model.employeeQuery='José';const second=model.searchEmployees();
 pending[1]([{id:2,name:'José'}]);await second;pending[0]([{id:1,name:'María'}]);await first;
 assert.equal(model.employees[0].name,'José');assert.equal(model.employeeLoading,false);
});
test('network error preserves captured review and blocks duplicate mutations',async()=>{
 const model=window.publicRequestWorkspace(1);model.notes='Revisión sin guardar';model.checks.regulatory=true;
 await model.run(async()=>{await model.run(()=>{throw Error('No debe ejecutarse');});throw new TypeError('network');});
 assert.equal(model.notes,'Revisión sin guardar');assert.equal(model.checks.regulatory,true);assert.match(model.error,/Conservamos/);assert.equal(model.busy,false);
});
test('delivery remains blocked until every explicit authorization is captured',()=>{
 const model=window.publicRequestWorkspace(1),action={status:'authorized_delivery',reason:''};
 model.checks.regulatory=true;model.checks.transport=true;model.checks.products=true;assert.match(model.blockReason(action),/destino/);
 model.checks.destination=true;assert.equal(model.blockReason(action),'');
 assert.equal(model.blockReason({...action,reason:'Requiere administrador'}),'Requiere administrador');
 model.resetCapture();assert.equal(model.checks.regulatory,false);assert.match(model.blockReason(action),/permisos/);
});
test('known amount preserves exact cents and excludes unknown subtotals',()=>{
 const model=window.publicRequestWorkspace(1);model.detail={items:[{subtotal:'0.10'},{subtotal:'0.20'},{subtotal:null}]};
 assert.equal(model.knownTotal(),'$0.30 MXN');assert.equal(model.money('0.00'),'$0.00 MXN');assert.equal(model.money(null),'Precio pendiente');
});

test('administrator cancellation is visible outside secondary options and requires confirmation',async()=>{
 const model=window.publicRequestWorkspace(1),action={status:'cancelled',label:'Cancelar solicitud',reason:'',secondary:true};
 model.detail={id:9,revision:3,can_manage:true,actions:[action]};
 assert.equal(model.cancellationAction(),action);assert.deepEqual(model.secondaryActions(),[]);
 const original=globalThis.confirm;let calls=0;
 model.api=async(path,method,body)=>{calls++;assert.equal(path,'/public-requests/9/review');assert.equal(body.status,'cancelled');assert.equal(body.revision,3);return {status_label:'Cancelada',closed:true,actions:[]};};
 try{globalThis.confirm=()=>false;await model.review(action);assert.equal(calls,0);
 globalThis.confirm=()=>true;await model.review(action);assert.equal(calls,1);assert.match(model.message,/Cancelada/);
 }finally{globalThis.confirm=original;}
 model.detail={can_manage:false,actions:[action]};assert.equal(model.cancellationAction(),null);assert.deepEqual(model.secondaryActions(),[action]);
});

test('internal product pagination preserves selections and ignores outdated search pages',async()=>{
 const model=window.publicRequestWorkspace(1),pending=[];model.itemDraft=[{presentation_id:77,quantity:'2'}];model.api=path=>new Promise(resolve=>pending.push({path,resolve}));
 const older=model.searchProducts(2);model.productQuery='Nuevo';const current=model.searchProducts();
 assert.match(pending[0].path,/page=2/);assert.match(pending[1].path,/q=Nuevo&page=1/);
 pending[1].resolve({data:[{id:9}],current_page:1,last_page:3});await current;
 pending[0].resolve({data:[{id:4}],current_page:2,last_page:4});await older;
 assert.deepEqual(model.productRows,[{id:9}]);assert.equal(model.productPage,1);assert.equal(model.productLastPage,3);assert.equal(model.itemDraft[0].presentation_id,77);
});
