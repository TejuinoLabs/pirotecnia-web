import test from 'node:test';
import assert from 'node:assert/strict';
import { posContinuity } from '../../resources/js/pos-continuity.js';

function recovery() {
    const calls=[];
    const pendingPrice={id:'catalog-price',state:'CONFLICT'};
    const payment={request_id:'financial-request'};
    const model={
        ...posContinuity(1),$root:{},activeAccountUuid:'A',draftUuid:'A',
        posLegacyConflict:true,posSyncState:'CONFLICT',
        posRecovery:{account:'A'},posRecoveryServer:{uuid:'A'},posRecoveryChecked:true,
        $refs:{posRecoveryDialog:{open:true}},
        pending:payment,priceReviews:[pendingPrice],
        completeSafeRetry:id=>calls.push(id),
        closeDialog(){this.$refs.posRecoveryDialog.open=false;},
        protectPosState:async()=>{calls.push('protect');return true;},
    };
    return {model,calls,payment,pendingPrice};
}

test('server acceptance retires recovery conflict and dialog but not payment or price operations',async()=>{
    const {model,calls,payment,pendingPrice}=recovery();
    await model.finishServerCartRecovery('A');
    assert.equal(model.posLegacyConflict,false);
    assert.equal(model.posSyncState,'CONFIRMED');
    assert.equal(model.$refs.posRecoveryDialog.open,false);
    assert.equal(model.posRecovery,null);
    assert.equal(model.posRecoveryServer,null);
    assert.deepEqual(calls,['draft:A','protect']);
    assert.equal(model.pending,payment);
    assert.equal(model.priceReviews[0],pendingPrice);
    assert.equal(pendingPrice.state,'CONFLICT');
});

test('server acceptance of a different account cannot clear the active recovery',async()=>{
    const {model,calls}=recovery();
    await model.finishServerCartRecovery('B');
    assert.equal(model.posLegacyConflict,true);
    assert.equal(model.posSyncState,'CONFLICT');
    assert.equal(model.$refs.posRecoveryDialog.open,true);
    assert.deepEqual(calls,[]);
});
