import test from 'node:test';
import assert from 'node:assert/strict';
import {presentationPriceMatrix} from '../../resources/js/price-matrix.js';

const row = (product, presentation, type, price, expected = null) => ({product_id:product,product_name:`Producto ${product}`,presentation_id:presentation,presentation_name:`Presentación ${presentation}`,client_type_id:type,price,expected_price:expected});
const model = rows => Object.assign(presentationPriceMatrix(), {data:{rows:{data:rows},products:{last_page:1}}});

test('saving one product retains edits to the other products and all their customer types', async () => {
    const m = model([row(1,10,2,'10.00'),row(1,20,2,'90.00'),row(1,20,3,'80.00'),row(2,30,2,'15.00')]);
    const calls=[];
    m.api=async(method,body)=>{calls.push({method,body});assert.equal(method,'PUT');return {updated:body.rows.length};};
    await m.save(false,1);
    assert.equal(m.error,'');
    assert.equal(calls.length,1);
    assert.equal(calls[0].body.rows.length,3);
    assert.equal(m.changedRows.length,1);
    assert.equal(m.changedRows[0].presentation_id,30);
    assert.equal(m.data.rows.data[3].price,'15.00');
    assert.equal(m.data.rows.data[3].expected_price,null);
});

test('uncertain saves retry the same frozen operation before refreshing the matrix', async () => {
    const m=model([row(1,10,2,'10.00')]);
    let attempts=0, frozen;
    m.api=async(method,body)=>{
        if(method==='GET')return {rows:{data:[]},products:{last_page:1}};
        attempts++;
        if(attempts===1){frozen=structuredClone(body);throw Error('Sin conexión');}
        assert.deepEqual(body,frozen);
        return {updated:1};
    };
    await m.save(false,1);
    assert.ok(m.pending);
    assert.equal(m.error,'Sin conexión');
    await m.save();
    assert.equal(attempts,2);
    assert.equal(m.pending,null);
    assert.equal(m.error,'');
});

test('completing the final filtered product returns to the last available page', async () => {
    const m=model([row(1,10,2,'10.00')]);m.page=3;
    const reads=[];
    m.api=async(method,body,page=m.page)=>{
        if(method==='PUT')return {updated:1};
        reads.push(page);
        return {rows:{data:[]},products:{last_page:2}};
    };
    await m.save(false,1);
    assert.deepEqual(reads,[3,2]);
    assert.equal(m.page,2);
    assert.equal(m.dirty,false);
});

test('pending and zero prices remain distinct in product counters', () => {
    const m=model([row(1,10,2,null),row(1,10,3,'0.00','0.00'),row(1,20,2,'20.00','20.00')]);
    assert.equal(m.groups[0].pendingCount,1);
    assert.equal(m.groups[0].zeroCount,1);
    assert.equal(m.groups[0].presentations.length,2);
    assert.equal(m.groups[0].changedCount,0);
});

test('the API receives the selected price status together with the customer type', async () => {
    const previous=globalThis.fetch;
    const m=model([]);m.$root={dataset:{csrf:'test'}};m.priceStatus='incomplete';m.type='43';
    globalThis.fetch=async url=>{
        const query=new URL(url,'https://example.test').searchParams;
        assert.equal(query.get('price_status'),'incomplete');
        assert.equal(query.get('client_type_id'),'43');
        assert.equal(query.get('matrix'),'1');
        return {ok:true,json:async()=>({data:{rows:{data:[]}}})};
    };
    try { await m.api('GET'); } finally { globalThis.fetch=previous; }
});
