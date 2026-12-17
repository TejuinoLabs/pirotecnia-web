import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={location:{search:'',assign:()=>{}},confirm:()=>true};
const {emptyProduct}=await import('../../resources/js/product-authoring.js');
function model(id=null){const m=window.productAuthoring(id);m.ready=true;m.savedJson=JSON.stringify(m.sections);m.$nextTick=f=>f();m.$refs={};return m;}
test('wizard advances only after section validation and keeps previous capture',async()=>{const m=model(),calls=[];m.api=async(path,method,body)=>{calls.push({path,body});if(path.includes('/validate/'))return {valid:true};return {revision:1};};m.sections.general.name='Producto';m.sections.general.product_role_id=7;m.sections.general.unit='pz';await m.advance();assert.equal(m.step,2);await m.back();assert.equal(m.step,1);assert.equal(m.sections.general.name,'Producto');assert.equal(calls[0].path,'authoring/validate/general');assert.equal(m.unsafe,false);});
test('lost draft response freezes the original UUID and body for retry',async()=>{const m=model(),sent=[];let attempts=0;m.api=async(path,method,body)=>{sent.push(structuredClone(body));if(++attempts===1)throw Error('Conexión perdida');return {revision:1};};m.sections.general.name='Nombre original';await m.saveDraft();assert.ok(m.pending);m.sections.general.name='Cambio posterior';await m.retry();assert.deepEqual(sent[0],sent[1]);assert.equal(m.pending,null);assert.equal(m.unsafe,true);});
test('saving one section never erases another section or upgrades its stale version',()=>{const m=model(1);m.versions={general:'old',classification:'old-class'};m.sections.general.name='Cambio local';const result={product_id:1,sections:{...emptyProduct(),general:{...emptyProduct().general,name:'Cambio externo'},classification:{...emptyProduct().classification,sales_group:'toy'}},versions:{general:'new',classification:'new-class'}};m.accept(result,'classification');assert.equal(m.sections.general.name,'Cambio local');assert.equal(m.versions.general,'old');assert.equal(m.versions.classification,'new-class');assert.equal(m.unsafe,true);});
test('restored edit draft keeps its original concurrency versions',async()=>{const m=model(1);m.versions={general:'latest'};m.api=async()=>({uuid:'draft',revision:2,step:1,status:'open',payload:{...emptyProduct(),general:{...emptyProduct().general,name:'Borrador anterior'},_versions:{general:'older'},_base:emptyProduct()}});await m.resume({uuid:'draft'});assert.equal(m.versions.general,'older');assert.equal(m.sections.general.name,'Borrador anterior');assert.equal(m.unsafe,false);});
test('unsubmitted alias text is protected and included in the draft',async()=>{const m=model();m.aliasInput='Alias pendiente';assert.equal(m.unsafe,true);m.api=async()=>({revision:1});await m.saveDraft();assert.deepEqual(m.sections.search.aliases,['Alias pendiente']);assert.equal(m.aliasInput,'');assert.equal(m.unsafe,false);});

test('wizard matrix adapts draft identities and writes the existing price map',()=>{const m=model();m.context={types:[{id:2,name:'Mayorista Crédito'},{id:5,name:'Organizador'}]};m.addPresentation();const row=m.draftPriceRows[1];assert.equal(row.presentation_id,m.sections.presentations[0].key);row.price='12.50';assert.equal(m.sections.presentations[0].prices[5],'12.50');assert.equal(m.draftPriceRows[1].price,'12.50');assert.equal(m.draftPricePresentations[0].id,row.presentation_id);row.price=null;assert.equal(m.sections.presentations[0].prices[5],null);});

test('Enter adds an existing family once using exact or unique normalized match',()=>{const m=model(1);m.context={families:[{id:1,name:'Árbol',active:true},{id:2,name:'Árbol grande',active:true},{id:3,name:'Inactiva',active:false}]};m.familyQuery=' ARBOL ';m.addFamilyFromSearch();assert.deepEqual(m.sections.classification.family_ids,[1]);assert.equal(m.familyQuery,'');m.familyQuery='árbol';m.addFamilyFromSearch();assert.deepEqual(m.sections.classification.family_ids,[1]);assert.match(m.familyFeedback,/ya está agregada/);m.familyQuery='grande';m.addFamilyFromSearch();assert.deepEqual(m.sections.classification.family_ids,[1,2]);});
test('family search never chooses an ambiguous match, creates unknown names or reactivates families',()=>{const m=model(1);m.context={families:[{id:1,name:'Fuente azul',active:true},{id:2,name:'Fuente roja',active:true},{id:3,name:'Inactiva',active:false}]};m.familyQuery='fuente';m.addFamilyFromSearch();assert.deepEqual(m.sections.classification.family_ids,[]);assert.match(m.familyFeedback,/varias coincidencias/);m.familyQuery='Nueva';m.addFamilyFromSearch();assert.match(m.familyFeedback,/No existe/);m.familyQuery='Inactiva';m.addFamilyFromSearch();assert.deepEqual(m.sections.classification.family_ids,[]);m.busy=true;m.familyQuery='Fuente azul';m.addFamilyFromSearch();assert.deepEqual(m.sections.classification.family_ids,[]);});

test('photo upload reads the existing top-level media response and marks general information dirty',async()=>{
 const m=model(1),originalFetch=globalThis.fetch,requests=[];m.$root={dataset:{csrf:'test-csrf'}};
 const url='https://example.test/admin/media/photo?signature=test';
 globalThis.fetch=async(path,options)=>{requests.push({path,options});return {ok:true,status:201,json:async()=>({id:'photo',url})};};
 try{await m.upload(new File(['photo'],'photo.png',{type:'image/png'}));assert.equal(m.error,'');assert.equal(m.sections.general.image_url,url);assert.equal(m.preview,url);assert.equal(m.photoFailed,false);assert.ok(m.changedSections.includes('general'));assert.equal(m.busy,false);assert.equal(requests.length,1);assert.equal(requests[0].path,'/inventory/operations/products/authoring/media');assert.equal(requests[0].options.body.get('file').name,'photo.png');assert.equal(requests[0].options.headers['Content-Type'],undefined);}finally{globalThis.fetch=originalFetch;}
});

test('failed or unconfirmed upload preserves the previous photograph and permits retry',async()=>{
 const m=model(1),originalFetch=globalThis.fetch;m.$root={dataset:{csrf:'test-csrf'}};m.sections.general.image_url='https://example.test/previous.png';m.preview=m.sections.general.image_url;
 try{for(const response of [{ok:false,status:422,json:async()=>({message:'Archivo inválido',errors:{file:['Selecciona JPG, PNG o WebP.']}})},{ok:true,status:201,json:async()=>({id:'missing-url'})}]){globalThis.fetch=async()=>response;await m.upload(new File(['photo'],'photo.png',{type:'image/png'}));assert.ok(m.error);assert.equal(m.sections.general.image_url,'https://example.test/previous.png');assert.equal(m.preview,m.sections.general.image_url);assert.equal(m.busy,false);assert.equal(m.pending,null);}}finally{globalThis.fetch=originalFetch;}
});

test('single presentation is explicitly prepared from the base identity without assumed equivalence or prices',()=>{const m=model(5);m.sections.general={...m.sections.general,unit:'pz',sku:'HIST-5'};m.prepareSingle();assert.equal(m.sections.presentations.length,1);const row=m.sections.presentations[0];assert.equal(row.name,'Unidad (c/u)');assert.equal(row.unit,'pz');assert.equal(row.sku,'HIST-5');assert.equal(row.base_unit_confirmed,false);assert.equal(row.use_base_reference,true);assert.equal(row.barcode,undefined);assert.equal(row.qr_code,undefined);assert.deepEqual(row.prices,{});m.prepareSingle();assert.equal(m.sections.presentations.length,1);assert.ok(m.changedSections.includes('presentations'));});
test('changing display mode preserves row identities and captured prices, never collapses multiple references',()=>{const m=model(5);m.sections.general.unit='pz';m.prepareSingle();m.sections.presentations[0].prices[43]='12.34';const first=JSON.stringify(m.sections.presentations[0]);m.setPresentationMode('multiple');assert.equal(JSON.stringify(m.sections.presentations[0]),first);m.setPresentationMode('single');assert.equal(JSON.stringify(m.sections.presentations[0]),first);m.addPresentation();m.setPresentationMode('single');assert.equal(m.presentationMode,'multiple');assert.equal(m.sections.presentations.length,2);assert.equal(JSON.stringify(m.sections.presentations[0]),first);assert.ok(m.presentationFeedback.includes('historial'));});
test('an unknown base unit cannot prepare or verify a single presentation',()=>{const m=model(5);m.prepareSingle();assert.equal(m.sections.presentations.length,0);assert.ok(m.presentationFeedback.includes('unidad base'));});
test('single display mode survives private draft recovery without becoming operational product data',async()=>{const m=model(5);m.sections.general.unit='pz';m.prepareSingle();m.setPresentationMode('multiple');let payload;m.api=async(path,method,body)=>{if(body){payload=structuredClone(body.payload);return {revision:1};}return {uuid:m.uuid,status:'open',revision:1,step:1,payload};};await m.saveDraft();assert.equal(payload._presentationMode,'multiple');m.presentationMode='single';m.sections.presentations=[];await m.resume({uuid:m.uuid});assert.equal(m.presentationMode,'multiple');assert.equal(m.sections.presentations.length,1);assert.equal('_presentationMode' in m.sections,false);});

test('product removal requires confirmation and sends only logical deactivation',async()=>{
 const m=model(5), previousConfirm=window.confirm, previousAssign=window.location.assign;
 const requests=[], destinations=[];m.base.general.name='Producto guardado';m.sections.general.name='Cambio pendiente';
 window.confirm=message=>{assert.match(message,/Producto guardado/);assert.match(message,/sin guardar/);return false;};
 m.api=async(...args)=>requests.push(args);window.location.assign=url=>destinations.push(url);
 try{
  await m.removeProduct();assert.equal(requests.length,0);assert.equal(m.ready,true);
  window.confirm=()=>true;await m.removeProduct();
  assert.deepEqual(requests,[['catalog/5','PUT',{active:false}]]);
  assert.deepEqual(destinations,['/settings/products']);assert.equal(m.unsafe,false);
 }finally{window.confirm=previousConfirm;window.location.assign=previousAssign;}
});
test('blocked removal retains the product and unsaved capture and does not redirect',async()=>{
 const m=model(5),previousAssign=window.location.assign;m.sections.general.name='Captura pendiente';let redirected=false;
 m.api=async()=>{throw Error('El artículo tiene entregas pendientes de devolución.');};window.location.assign=()=>redirected=true;
 try{await m.removeProduct();assert.match(m.error,/devolución/);assert.equal(m.ready,true);assert.equal(m.sections.general.name,'Captura pendiente');assert.equal(redirected,false);}finally{window.location.assign=previousAssign;}
});
test('new products and pending saves cannot be removed',async()=>{
 for(const m of [model(),Object.assign(model(5),{pending:{}}),Object.assign(model(5),{busy:true})]){
  m.api=async()=>assert.fail('Unexpected removal');await m.removeProduct();
 }
});
