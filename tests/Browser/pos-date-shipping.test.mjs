import test from 'node:test';
import assert from 'node:assert/strict';
import {posToday} from '../../resources/js/pos-date.js';
import {posAccounts} from '../../resources/js/pos-accounts.js';

test('the POS date follows Mexico City day at UTC midnight and business midnight',()=>{
    assert.equal(posToday(new Date('2026-12-22T01:00:00Z')),'2026-12-21');
    assert.equal(posToday(new Date('2026-12-22T06:00:00Z')),'2026-12-22');
});

test('Alt+E opens account options and selects the shipping input without charging',async()=>{
    globalThis.document={querySelector:()=>null};
    let opened,focused=0,selected=0;
    const model={...posAccounts(1),accountsEnabled:true,accountShortcuts:true,activeAccountUuid:'synthetic',accountEditable:true,
        showDialog:name=>{opened=name;},$nextTick:fn=>fn(),$refs:{accountShipping:{focus(){focused++;},select(){selected++;}}}};
    const event={altKey:true,code:'KeyE',key:'e',target:{tagName:'BUTTON'},preventDefault(){}};
    await model.accountKeydown(event);
    assert.equal(opened,'accountOptionsDialog');assert.equal(focused,1);assert.equal(selected,1);
    await model.accountKeydown({...event,repeat:true});assert.equal(focused,1);
    model.accountLoading=true;await model.accountKeydown(event);assert.equal(focused,1);
});
