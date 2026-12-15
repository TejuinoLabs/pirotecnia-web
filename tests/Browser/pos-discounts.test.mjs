import test from 'node:test';
import assert from 'node:assert/strict';
import {discountSummary} from '../../resources/js/pos-discounts.js';
test('line and global discounts preserve exact cents across mixed modalities',()=>{const r=discountSummary([{line_uuid:'a',count:2,unit_price:'10.00'},{line_uuid:'b',count:3,unit_price:'10.00'},{line_uuid:'c',count:4,unit_price:'10.00'}],{lines:{a:{type:'percent',value:'50.00'}},total:{type:'amount',value:'0.01'}});assert.deepEqual(r.net,[999n,3000n,4000n]);assert.equal(r.total,7999n);});
test('quantity bonus and full bonus retain zero as an explicitly calculated net',()=>{assert.equal(discountSummary([{line_uuid:'a',count:3,unit_price:'1.01'}],{lines:{a:{type:'quantity',value:'1'}}}).total,202n);assert.equal(discountSummary([{line_uuid:'a',count:999999,unit_price:'10000.00'}],{total:{type:'bonus'}}).total,0n);});
test('several general discounts apply in order to the whole sale',()=>{const r=discountSummary([{line_uuid:'a',count:2,unit_price:'10.00'}],{total:[{type:'percent',value:'50.00'},{type:'amount',value:'0.01'}]});assert.equal(r.total,999n);assert.equal(r.discount[0],1001n);});

test('promotion total uses the server snapshot only while the captured cart is unchanged',async()=>{
 const {posCommercial}=await import('../../resources/js/pos-commercial.js');
 const form={items:[{line_uuid:'line',count:1,unit_price:'10.00'}],discounts:{}};
 const m={...posCommercial(),form,draftSnapshot:()=>form,draftSavedJson:JSON.stringify(form),draftPromotion:{discount_cents:100},draftPromotionSummary:{lines:{line:100},total_cents:900}};
 assert.equal(m.computeDiscountSummary().total,900n);
 form.items[0].count=2;assert.equal(m.computeDiscountSummary().total,2000n);
});
