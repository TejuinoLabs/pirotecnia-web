import test from "node:test";
import assert from "node:assert/strict";
import { posAccounts } from "../../resources/js/pos-accounts.js";
import { posCommercial } from "../../resources/js/pos-commercial.js";
test("Alt+X delegates one close, ignores repeat and requires permission/confirmation", async () => {
    globalThis.document = { querySelector: () => null };
    let confirmed = false,
        calls = 0;
    globalThis.window = { confirm: () => confirmed };
    const model = {
        ...posAccounts(1),
        accountsEnabled: true,
        accountShortcuts: true,
        accountMeta: { permissions: { cancel: true } },
        form: { items: [{ count: 1 }] },
        activeAccountLabel: "Cuenta 1",
        itemCount: 1,
        total: 100n,
        money: () => "$1.00",
        accountAction: async (action) => {
            assert.equal(action, "cancel");
            calls++;
        },
    };
    const event = {
        altKey: true,
        code: "KeyX",
        key: "x",
        target: { tagName: "BUTTON" },
        preventDefault() {},
    };
    await model.accountKeydown(event);
    assert.equal(calls, 0);
    confirmed = true;
    await model.accountKeydown(event);
    assert.equal(calls, 1);
    await model.accountKeydown({ ...event, repeat: true });
    assert.equal(calls, 1);
    model.accountMeta.permissions.cancel = false;
    await model.accountKeydown(event);
    assert.equal(calls, 1);
});
test("shipping is collected now without discounting goods or moving it into credit/consignment", () => {
    const model = {
        ...posCommercial(),
        form: { sale_mode: "credit", shipping_cost: "70.00" },
        total: 27000n,
        cents: (v) => BigInt(Math.round(Number(v) * 100)),
    };
    assert.deepEqual(model.computeAllocations(), {
        cash: 7000n,
        credit: 20000n,
        consignment: 0n,
    });
    assert.equal(model.computeDueNow(), 7000n);
    model.draftOnlinePayment = { status: "approved" };
    assert.equal(model.computeDueNow(), 0n);
});

test("incomplete or invalid shipping input never throws while typing, decimal comma is supported", () => {
    const model = {
        ...posCommercial(),
        form: { shipping_cost: "abc" },
        cents: (v) => BigInt(Math.round(Number(v) * 100)),
    };
    assert.equal(model.shippingAmount(), 0n);
    assert.equal(model.shippingCostValid(), false);
    model.form.shipping_cost = "70,50";
    assert.equal(model.shippingAmount(), 7050n);
    assert.equal(model.shippingCostValid(), true);
});

test("an expired login HTML response is never downloaded as a PDF", async () => {
    globalThis.document = { querySelector: () => null };
    globalThis.fetch = async () => ({
        ok: true,
        headers: { get: () => "text/html" },
        json: async () => {
            throw new SyntaxError("HTML");
        },
    });
    const model = {
        ...posAccounts(1),
        activeAccountUuid: "synthetic",
        accountLoading: false,
        busy: false,
        accountEditable: false,
        base: "/synthetic",
        accountError: "",
    };
    await model.downloadAccountReceipt();
    assert.match(model.accountError, /No se pudo generar la nota/);
});


test("Alt+P prints once, ignores repeat, disabled shortcuts and open dialogs", async () => {
    let dialog = false, calls = 0;
    globalThis.document = { querySelector: () => dialog ? {} : null };
    const model = {...posAccounts(1), accountsEnabled: true, accountShortcuts: true,
        printAccountReceipt: () => { calls++; }};
    const event = {altKey:true, code:'KeyP', key:'p', target:{tagName:'INPUT'}, preventDefault() {}};
    await model.accountKeydown(event);
    assert.equal(calls,1);
    await model.accountKeydown({...event,repeat:true});
    dialog=true; await model.accountKeydown(event);
    dialog=false; model.accountShortcuts=false; await model.accountKeydown(event);
    assert.equal(calls,1);
});

test("printing waits for saved PDF, opens a preview and sends it to print on load", async (t) => {
    t.mock.timers.enable({apis:['setTimeout']});
    let saved=false, printed=0, loaded, frame, created=0;
    globalThis.document = {querySelector:()=>null};
    globalThis.window = {open:()=>({
        closed:false,
        document:{
            title:'',
            body:{textContent:'',replaceChildren:(value)=>{frame=value;}},
            createElement:()=>({style:{},addEventListener:(name,fn)=>{loaded=fn;},contentWindow:{focus(){},print(){printed++;}}}),
        },
    })};
    globalThis.fetch = async () => {
        assert.equal(saved,true);
        return {ok:true,headers:{get:()=> 'application/pdf'},blob:async()=>new Blob(['%PDF'])};
    };
    const original=URL.createObjectURL;
    URL.createObjectURL=()=>{created++;return 'blob:synthetic';};
    t.after(()=>{URL.createObjectURL=original;});
    const model={...posAccounts(1),activeAccountUuid:'synthetic',accountEditable:true,flushDraft:async()=>{saved=true;},base:'/synthetic'};
    await model.printAccountReceipt();
    assert.equal(created,1);assert.equal(frame.src,'blob:synthetic');assert.equal(printed,0);
    loaded();assert.equal(printed,1);assert.equal(model.accountReceiptBusy,false);
});

test("blocked popups and failed saves do not print or download stale notes", async () => {
    globalThis.document = {querySelector:()=>null};
    let saved=0, closed=0;
    globalThis.window = {open:()=>null};
    const model={...posAccounts(1),activeAccountUuid:'synthetic',accountEditable:true,flushDraft:async()=>{saved++;throw Error('No se guardó la cuenta');}};
    await model.printAccountReceipt();
    assert.match(model.accountError,/ventanas emergentes/);assert.equal(saved,0);
    globalThis.window.open=()=>({document:{body:{},title:''},close(){closed++;}});
    await model.printAccountReceipt();
    assert.match(model.accountError,/No se guardó/);assert.equal(closed,1);assert.equal(model.accountReceiptBusy,false);
});
