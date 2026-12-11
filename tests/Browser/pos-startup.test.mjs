import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={innerWidth:390};
await import('../../resources/js/cashier-pos.js');
test('POS composes its modules and computes reactive cash and transfer amounts',()=>{const pos=window.cashierPOS(1,false,true,true);pos.form.items=[{line_uuid:'a',count:2,unit_price:'10.00'},{line_uuid:'b',commercial_mode:'credit',count:3,unit_price:'10.00'}];assert.equal(pos.total,5000n);pos.form.sale_mode='mixed';pos.form.mode_amounts={cash:'20.00',credit:'30.00',consignment:'0.00'};assert.equal(pos.dueNow,2000n);pos.transferReceived='7.50';pos.cashReceived='15.00';assert.equal(pos.transferCents,750n);assert.equal(pos.change,250n);pos.form.discounts={total:{type:'percent',value:'50.00'}};assert.equal(pos.total,2500n);assert.equal(pos.dueNow,2000n);assert.equal(pos.allocationDifference,-2500n);});
test('current season is automatic for a single responsible and follows the same account across years',()=>{const pos=window.cashierPOS(1,false,true,true);pos.context={season_year:2026,commercial_seasons:[{id:6,account_id:12,principal_name:'Responsable'}]};pos.syncCurrentSeason();assert.equal(pos.form.season_id,6);assert.equal(pos.commercialAccountId,12);pos.context={season_year:2027,commercial_seasons:[{id:7,account_id:12,principal_name:'Responsable'},{id:8,account_id:13,principal_name:'Otro'}]};pos.syncCurrentSeason();assert.equal(pos.form.season_id,7);pos.pending={revision:2};pos.context={season_year:2028,commercial_seasons:[{id:9,account_id:12}]};pos.syncCurrentSeason();assert.equal(pos.form.season_id,7,'uncertain payments retain their original season');});
test('multiple responsible accounts are never selected arbitrarily',()=>{const pos=window.cashierPOS(1,false,true,true);pos.context={commercial_seasons:[{id:1,account_id:1},{id:2,account_id:2}]};pos.syncCurrentSeason();assert.equal(pos.form.season_id,null);});

test('operation context asks only for the selections that are actually missing',()=>{
 const pos=window.cashierPOS(1,false,true,true);pos.context={client_types:[{id:17,name:'Tipo real'}]};
 pos.form.warehouse_location_id=null;pos.form.client_type_id=null;
 assert.equal(pos.contextRequirement,'Selecciona punto de venta y tipo de cliente para continuar.');
 pos.form.warehouse_location_id=10;assert.equal(pos.contextRequirement,'Selecciona el tipo de cliente para continuar.');
 pos.form.client_type_id=17;assert.equal(pos.contextRequirement,'');
 pos.form.warehouse_location_id=null;assert.equal(pos.contextRequirement,'Selecciona el punto de venta para continuar.');
 pos.context.client_types=[];pos.form.client_type_id=null;assert.equal(pos.contextRequirement,'Selecciona el punto de venta para continuar.');
 pos.form.warehouse_location_id=10;assert.equal(pos.contextRequirement,'');
});

test('unknown prices force consignment while known and manual line values remain intact',()=>{
 const pos=window.cashierPOS(1,false,true,true);pos.draftReady=true;pos.form.items=[];
 const product={id:1,name:'Artículo',price_options:[{key:'unit',product_id:1,unit_price:'10.00',units:1}],can_sell:true};
 pos.appendLine(product,product.price_options[0],1,{price:'8.00',manual:true});
 const missing={id:2,name:'Sin precio',price_options:[{key:'unit',product_id:2,unit_price:'0.00',requires_price:true,units:1}],can_sell:true};
 pos.appendLine(missing,missing.price_options[0],2,{pending:true});
 assert.equal(pos.form.sale_mode,'consignment');assert.equal(pos.form.items[0].unit_price,'8.00');assert.equal(pos.form.items[0].entered_price,'8.00');assert.equal(pos.form.items[1].unit_price,null);assert.equal(pos.total,800n);
});


test('public request inbox uses the existing safe POS exit flow',async()=>{
 const pos=window.cashierPOS(1,false,true,true);let destination=null;
 pos.leavePos=async event=>{event.preventDefault();destination=event.currentTarget.href;};
 await pos.openPublicInbox();assert.equal(destination,'/cashier/solicitudes');
});
