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
    assert.match(m.status,/2 costos de compra y 8 tarifas/);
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
