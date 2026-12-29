import test from 'node:test';
import assert from 'node:assert/strict';
import {priceWorkbookImport,workbookSearchTerm} from '../../resources/js/price-workbook.js';

test('only explicitly selected and mapped rows are submitted for review', async () => {
    const m=priceWorkbookImport();
    m.types={public:'11',medium:'22',credit:'33',wholesale:'44'};
    m.source={token:'source',matches:[{row:2,selected:true,presentation_id:7},{row:3,selected:false,presentation_id:null}]};
    m.api=async(action,body)=>{assert.equal(action,'review');assert.deepEqual(body.matches,[{row:2,create:false,presentation_id:7}]);return {plan:'trusted',entries:[]};};
    await m.prepare();
    assert.equal(m.review.plan,'trusted');
    assert.equal(m.page,1);
});

test('unmatched selected rows block review without losing manual choices', async () => {
    const m=priceWorkbookImport();m.source={matches:[{row:2,selected:true,presentation_id:null}]};
    m.api=async()=>assert.fail('Must not submit unmatched rows');
    await m.prepare();
    assert.match(m.error,/Vincula/);
    assert.equal(m.selected.length,1);
});

test('presentation search retains the selected identity even outside the search results', () => {
    const m=priceWorkbookImport();m.source={presentations:[{id:1,product_name:'Caja',name:'c/12',sku:'BOX'},{id:2,product_name:'Pieza',name:'c/u',sku:'UNIT'}]};
    assert.deepEqual(m.options({search:'UNIT',presentation_id:1}).map(p=>p.id),[1,2]);
    assert.deepEqual(m.options({search:'BOX',presentation_id:null}).map(p=>p.id),[1]);
});

test('a lost confirmation response retries exactly the signed plan and operation UUID', async () => {
    const m=priceWorkbookImport();m.review={plan:'signed'};m.source={};let attempts=0,frozen;
    m.api=async(action,body)=>{
        assert.equal(action,'confirm');
        if(++attempts===1){frozen=structuredClone(body);throw Error('Sin conexión');}
        assert.deepEqual(body,frozen);return {products:2,prices:8};
    };
    await m.confirm();assert.ok(m.pending);assert.equal(m.locked,true);
    m.review.plan='other local value';
    await m.confirm();
    assert.equal(m.pending,null);assert.equal(m.review,null);assert.equal(m.source,null);
    assert.match(m.status,/2 artículos y 8 tarifas/);
});

test('a confirmed conflict unlocks review and preserves the selected rows', async () => {
    const m=priceWorkbookImport();m.review={plan:'signed'};m.source={matches:[{row:2,selected:true,presentation_id:1}]};
    m.api=async()=>{const error=Error('El costo cambió');error.status=409;throw error;};
    await m.confirm();
    assert.equal(m.pending,null);assert.equal(m.locked,false);assert.equal(m.review.plan,'signed');assert.equal(m.selected.length,1);
});

test('row pagination preserves choices across pages', () => {
    const m=priceWorkbookImport();m.source={matches:Array.from({length:23},(_,i)=>({row:i+2,selected:true,presentation_id:i+1}))};
    m.page=2;assert.equal(m.visible.length,10);assert.equal(m.visible[0].row,12);
    m.visible[0].selected=false;m.page=1;
    assert.equal(m.selected.length,22);assert.equal(m.pages,3);assert.equal(m.source.matches[10].selected,false);
});

test('bulk preparation creates only selected unknown articles and leaves ambiguous matches untouched', () => {
 const m=priceWorkbookImport();m.source={matches:[{row:2,selected:true,presentation_id:null,name_exists:false},{row:3,selected:true,presentation_id:null,name_exists:true},{row:4,selected:true,presentation_id:7,name_exists:true},{row:5,selected:false,presentation_id:null,name_exists:false}]};
 m.prepareNew();assert.equal(m.creating,1);assert.equal(m.unmatched,1);assert.equal(m.source.matches[1].create,undefined);assert.equal(m.source.matches[3].create,undefined);
});
test('new articles carry reviewed type and unit choices without a fabricated existing identity', async () => {
 const m=priceWorkbookImport();m.source={token:'source',matches:[{row:2,selected:true,create:true,newName:'Artículo nuevo',newRole:'7',newUnit:'pz'}]};m.newProduct={product_role_id:'8',unit:'caja',active:false};
 m.api=async(action,body)=>{assert.equal(action,'review');assert.equal(body.matches[0].presentation_id,null);assert.equal(body.matches[0].name,'Artículo nuevo');assert.equal(body.matches[0].product_role_id,'7');assert.deepEqual(body.new_product,m.newProduct);return {plan:'new'};};
 await m.prepare();assert.equal(m.review.plan,'new');
});

test('cake names propose the word after CAKE and keep Pachanga and Pachanga Plus as separate choices', async () => {
 const m=priceWorkbookImport();m.file=new Blob(['fixture']);
 const row={row:5,name:'CAKE PACHANGA 0.8 " X 10 DISPAROS',presentation_id:null};
 m.api=async()=>({matches:[row],presentations:[{id:1,product_name:'CAKE PACHANGA',name:'pza',sku:'PACHANGA-UNIT'},{id:2,product_name:'CAKE PACHANGA PLUS',name:'pza',sku:'PACHANGA-PLUS-UNIT'}]});
 await m.upload();assert.equal(row.search,'PACHANGA');assert.equal(row.presentation_id,null);
 assert.deepEqual(m.options(row).map(p=>p.id),[1,2]);assert.match(m.presentationHelp(row),/2 coincidencias/);
 assert.equal(workbookSearchTerm('cake "Pachanga" plus'),'Pachanga');
 assert.equal(workbookSearchTerm('FUENTE VOLCAN'),'FUENTE VOLCAN');
});

test('typing in the single field clears the previously linked identity until a result is chosen', () => {
 const m=priceWorkbookImport();const row={row:5,name:'Cake Pachanga',selected:true,create:false,presentation_id:1,search:'CAKE PACHANGA'};
 m.source={matches:[row],presentations:[{id:1,product_name:'CAKE PACHANGA',name:'pza',sku:'A'},{id:2,product_name:'CAKE PACHANGA PLUS',name:'pza',sku:'B'}]};
 m.searchPresentation(row,'plus');assert.equal(row.presentation_id,null);assert.equal(row.searchOpen,true);assert.equal(m.unmatched,1);
 assert.deepEqual(m.options(row).map(p=>p.id),[2]);
 m.choosePresentation(row);assert.equal(row.presentation_id,2);assert.equal(row.searchOpen,false);assert.equal(m.unmatched,0);assert.match(row.search,/PLUS/);
});

test('keyboard navigation chooses among multiple options and opens only one list', () => {
 const m=priceWorkbookImport();const row={row:5,selected:true,name:'Cake Pachanga',search:'pachanga',presentation_id:null};const other={row:6,searchOpen:true};
 m.source={matches:[row,other],presentations:[{id:1,product_name:'Pachanga',name:'pza',sku:'A'},{id:2,product_name:'Pachanga Plus',name:'pza',sku:'B'}]};
 m.openPresentationSearch(row);assert.equal(other.searchOpen,false);
 m.choosePresentation(row);assert.equal(row.presentation_id,null);
 m.movePresentation(row,-1);assert.equal(row.activeOption,1);assert.equal(m.activePresentationId(row),'pw-option-5-2');
 m.choosePresentation(row);assert.equal(row.presentation_id,2);
});

test('an empty result permits preparing a new article without submitting or losing its Excel name', () => {
 const m=priceWorkbookImport();const row={row:5,name:'Cake Nuevo 0.8 x 10',newName:'Cake Nuevo 0.8 x 10',selected:true,search:'Inexistente'};
 m.source={matches:[row],presentations:[]};assert.equal(m.options(row).length,0);
 m.startNewArticle(row);assert.equal(row.create,true);assert.equal(row.newName,'Cake Nuevo 0.8 x 10');assert.equal(m.creating,1);assert.equal(m.unmatched,0);assert.equal(m.pending,null);
});

test('bulk creation does not duplicate products that have keyword search candidates', () => {
 const m=priceWorkbookImport();const row={row:5,selected:true,name_exists:false,presentation_id:null,name:'Cake Pachanga 0.8 x 10',search:'Pachanga'};
 m.source={matches:[row],presentations:[{id:1,product_name:'CAKE PACHANGA',name:'pza',sku:'A'}]};
 m.prepareNew();assert.equal(row.create,undefined);assert.equal(m.unmatched,1);
});

test('omitted rows and a pending import cannot change an existing link through the search', () => {
 const m=priceWorkbookImport();const row={row:5,selected:false,presentation_id:1,search:'Original'};
 m.source={matches:[row],presentations:[]};m.searchPresentation(row,'Otro');assert.equal(row.presentation_id,1);
 row.selected=true;m.pending={};m.selectPresentation(row,{id:2});assert.equal(row.presentation_id,1);
});

test('unlinked rows come first and linking a row moves it after all pending rows', () => {
 const m=priceWorkbookImport();m.source={matches:[{row:2,presentation_id:7},{row:3,presentation_id:null},{row:4,presentation_id:8},{row:5,presentation_id:null}]};
 assert.deepEqual(m.visible.map(row=>row.row),[3,5,2,4]);
 m.source.matches[1].presentation_id=9;
 assert.deepEqual(m.visible.map(row=>row.row),[5,2,3,4]);
});

test('reupload restores omitted rows, reviewed new articles, types and the saved page', async () => {
 const m=priceWorkbookImport();m.file=new Blob(['fixture']);
 const matches=Array.from({length:23},(_,i)=>({row:i+2,name:'Artículo '+i,presentation_id:null,selected:i!==0,create:i===1,newName:'Revisado '+i,newUnit:'caja',newRole:7,search:'consulta guardada'}));
 const state={types:{public:11,medium:22,credit:33,wholesale:44},new_product:{product_role_id:7,unit:'pza',active:false},page:2};
 m.api=async()=>({token:'fresh',matches,presentations:[],types:[11,22,33,44].map(id=>({id,name:String(id)})),roles:[{id:7}],draft:{revision:4,state,updated_at:'saved'}});
 await m.upload();
 assert.equal(m.page,2);assert.equal(m.visible[0].row,12);assert.equal(m.source.matches[0].selected,false);
 assert.equal(m.source.matches[1].create,true);assert.equal(m.source.matches[1].newName,'Revisado 1');
 assert.equal(m.source.matches[2].search,'consulta guardada');assert.deepEqual(m.types,state.types);assert.deepEqual(m.newProduct,state.new_product);
 assert.equal(m.draftDirty,false);assert.match(m.status,/recuperado/);
});

const draftModel=()=>{
 const m=priceWorkbookImport();m.source={token:'signed-source',draft:{revision:0},matches:[{row:2,name:'Pendiente',selected:true,presentation_id:null}]};
 return m;
};

test('progress can be saved with unresolved rows and partial customer types without applying prices', async () => {
 const m=draftModel();
 m.api=async(action,body)=>{assert.equal(action,'progress');assert.equal(body.revision,0);assert.equal(body.state.matches[0].presentation_id,null);assert.equal(body.state.matches[0].selected,true);assert.equal(body.state.types.public,'');return {revision:1,updated_at:'saved'};};
 assert.equal(await m.persistProgress(),true);assert.equal(m.source.draft.revision,1);assert.equal(m.savedAt,'saved');assert.equal(m.draftDirty,false);assert.equal(m.review,null);
});

test('a lost progress response retries the frozen choices then saves edits made after the failure', async () => {
 const m=draftModel();let attempt=0;const sent=[];
 m.api=async(action,body)=>{sent.push(structuredClone(body));if(++attempt===1)throw Error('Sin conexión');return {revision:attempt===2?1:2,updated_at:'saved'};};
 assert.equal(await m.persistProgress(),false);assert.ok(m.draftPending);m.source.matches[0].selected=false;
 assert.equal(await m.persistProgress(),true);assert.deepEqual(sent[0],sent[1]);assert.equal(sent[2].revision,1);assert.equal(sent[2].state.matches[0].selected,false);assert.equal(m.draftDirty,false);
});

test('a stale tab does not silently overwrite another saved draft', async () => {
 const m=draftModel();let calls=0;
 m.api=async()=>{calls++;const error=Error('El avance cambió');error.status=409;throw error;};
 assert.equal(await m.persistProgress(),false);assert.equal(m.draftConflict,true);assert.equal(m.draftPending,null);
 assert.equal(await m.persistProgress(),false);assert.equal(calls,1);assert.equal(m.source.matches[0].selected,true);
});

test('saving twice while a progress request is in flight sends only one request', async () => {
 const m=draftModel();let finish,calls=0;
 m.api=async()=>{calls++;return new Promise(resolve=>finish=resolve);};
 const first=m.persistProgress();assert.equal(m.locked,true);assert.equal(await m.persistProgress(),false);
 finish({revision:1,updated_at:'saved'});assert.equal(await first,true);assert.equal(calls,1);assert.equal(m.locked,false);
});

test('review waits for durable progress and keeps choices if the progress write fails', async () => {
 const m=draftModel();m.source.matches[0].presentation_id=7;const actions=[];
 m.api=async(action)=>{actions.push(action);if(action==='progress')throw Error('No se guardó');assert.fail('Review must wait');};
 await m.prepare();assert.deepEqual(actions,['progress']);assert.equal(m.review,null);assert.equal(m.source.matches[0].presentation_id,7);assert.match(m.draftError,/No se guardó/);
});

test('revisiting review pages does not replace the saved matching page', () => {
 const m=draftModel();m.page=3;m.matchPage=2;m.review={plan:'signed'};
 assert.equal(m.progressState().page,2);
});

test('duplicate presentations identify every affected product and move their rows before unresolved articles', async () => {
 const m=priceWorkbookImport();m.page=3;
 m.source={matches:[{row:2,name:'Pendiente',selected:true,presentation_id:null},{row:15,name:'Cake Pachanga',selected:true,presentation_id:7},{row:24,name:'Cake Pachanga grande',selected:true,presentation_id:'7'},{row:25,name:'Omitido',selected:false,presentation_id:7},{row:26,name:'Alta nueva',selected:true,create:true,presentation_id:7}],presentations:[{id:7,product_name:'CAKE PACHANGA',name:'pza',sku:'PACHANGA-UNIT'}]};
 assert.deepEqual(m.rowIssues.map(issue=>[issue.row,issue.name]),[[15,'Cake Pachanga'],[24,'Cake Pachanga grande']]);
 assert.match(m.rowIssues[0].messages[0],/PACHANGA-UNIT/);assert.match(m.rowIssues[0].messages[0],/15, 24/);
 assert.deepEqual(m.ordered.map(row=>row.row),[15,24,2,26,25]);
 m.api=async()=>assert.fail('Duplicate links must be corrected before review');
 await m.prepare();assert.equal(m.page,1);assert.equal(m.review,null);
 m.source.matches[2].presentation_id=8;assert.equal(m.rowIssues.length,0);
});

test('server field errors map selected indexes to the original Excel rows and remain visible across pages', async () => {
 const m=priceWorkbookImport();m.source={matches:[{row:2,name:'Omitido',selected:false},{row:5,name:'Primero',selected:true,presentation_id:1},{row:27,name:'Producto con error',selected:true,presentation_id:2}]};
 m.api=async()=>{const error=Error('Presentación no disponible');error.fields={'matches.1.presentation_id':['La presentación cambió.']};error.status=422;throw error;};
 await m.prepare();assert.equal(m.rowIssues.length,1);assert.equal(m.rowIssues[0].row,27);assert.equal(m.rowIssues[0].name,'Producto con error');assert.equal(m.ordered[0].row,27);
 m.page=2;assert.equal(m.rowIssues.length,1);assert.match(m.feedbackError,/no disponible/);
 m.source.matches[2].presentation_id=3;assert.equal(m.rowIssues.length,0);assert.equal(m.feedbackError,'');
});

test('omitting one of the duplicate rows removes the conflict without deleting the saved link', () => {
 const m=priceWorkbookImport();m.source={matches:[{row:2,name:'A',selected:true,presentation_id:7},{row:3,name:'B',selected:true,presentation_id:7}]};
 assert.equal(m.rowIssues.length,2);m.source.matches[1].selected=false;
 assert.equal(m.rowIssues.length,0);assert.equal(m.source.matches[1].presentation_id,7);
});


test('polvorin stock options are included in review and durable progress only for that format', async () => {
    const m = priceWorkbookImport();
    m.source = {format:'polvorin', token:'source', matches:[{row:3, selected:true, presentation_id:7}]};
    m.stock = {apply:true, location_id:'5'};
    assert.deepEqual(m.progressState().stock, {apply:true, location_id:'5'});
    m.api = async (action, body) => {
        assert.equal(action, 'review');
        assert.deepEqual(body.stock, {apply:true, location_id:'5'});
        return {plan:'signed-stock'};
    };
    await m.prepare();
    assert.equal(m.review.plan, 'signed-stock');
    m.source.format = 'prices';
    assert.equal(m.progressState().stock, undefined);
});
