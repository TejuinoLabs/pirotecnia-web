import test from "node:test";
import assert from "node:assert/strict";
import { posAccounts } from "../../resources/js/pos-accounts.js";
globalThis.window = { innerWidth: 1000, confirm: () => true };
globalThis.document = { hidden: false };
globalThis.sessionStorage = { getItem: () => null, setItem() {} };
await import("../../resources/js/cashier-pos.js");
const a = "10000000-0000-4000-8000-000000000001",
    b = "10000000-0000-4000-8000-000000000002";
const defer = () => {
    let resolve, reject;
    const promise = new Promise((y, n) => {
        resolve = y;
        reject = n;
    });
    return { promise, resolve, reject };
};
const canonical = (id, number) => ({
    uuid: id,
    revision: 0,
    status: "open",
    preserve_cart: true,
    client_name: "",
    client_phone: "",
    client_address: "",
    client_permit: "",
    client_type_id: 1,
    location_id: 1,
    items: [],
    account: {
        uuid: id,
        number,
        alias: number === 1 ? "Roja" : "Azul",
        color: 0,
        state: "OPEN",
    },
    sale_mode: "cash",
    totals: { known_total_cents: 0 },
});
async function model(t) {
    const records = new Map(),
        server = new Map([
            [a, canonical(a, 1)],
            [b, canonical(b, 2)],
        ]),
        requests = [];
    const m = window.cashierPOS(1, false, true, true);
    Object.assign(
        m,
        posAccounts(1, {
            deviceId: () => a,
            vaultFactory: async () => ({
                keys: async () => [],
                get: async (id) => records.get(id),
                put: async (id, data) => records.set(id, structuredClone(data)),
                close() {},
            }),
        }),
    );
    Object.assign(m, {
        $root: { isConnected: true },
        $watch() {},
        $nextTick() {},
        busy: false,
        context: {
            default_client_type_id: 1,
            client_types: [],
            locations: [{ id: 1 }],
        },
        catalog: async () => {},
        refreshConsignments: async () => {},
        syncCurrentSeason() {},
    });
    m.form.date = "2026-12-20";
    m.form.warehouse_location_id = 1;
    m.api = async (path, method = "GET", body) => {
        requests.push({ path, method, body: body && structuredClone(body) });
        if (path === "/accounts/bootstrap")
            return {
                data: {
                    enabled: true,
                    can_create: true,
                    accounts: {
                        data: [
                            { ...server.get(a).account, revision: 0 },
                            { ...server.get(b).account, revision: 0 },
                        ],
                    },
                },
            };
        if (path.endsWith("/activate")) return { data: {} };
        if (method === "PUT") {
            const id = path.split("/").pop(),
                d = server.get(id);
            Object.assign(d, {
                revision: d.revision + 1,
                last_save_id: body.request_id,
            });
            return { data: structuredClone(d) };
        }
        if (path.startsWith("/accounts?"))
            return {
                data: {
                    data: [...server.values()].map((d) => ({
                        ...d.account,
                        revision: d.revision,
                    })),
                    total: 2,
                },
            };
        return { data: structuredClone(server.get(path.split("/").pop())) };
    };
    await m.initDraft();
    t.after(() => m.destroyAccounts());
    return { m, records, server, requests };
}
const line = (id, count) => ({
    product_id: id,
    id,
    name: "Producto " + id,
    count,
    unit_price: "100.00",
    price_tier: "unit",
    line_uuid: crypto.randomUUID(),
    unit: "pza",
});
test("an out-of-order save belongs only to its captured account", async (t) => {
    const { m, requests } = await model(t),
        original = m.api,
        late = defer();
    m.form.items.push(line(1, 2));
    m.api = async (path, method, body) =>
        path === "/accounts/" + a && method === "PUT"
            ? late.promise
            : original(path, method, body);
    const saving = m.flushDraft(true);
    await new Promise((r) => setTimeout(r, 0));
    await m.selectAccount(b);
    m.form.items.push(line(2, 3));
    late.resolve({ data: { ...canonical(a, 1), revision: 1 } });
    await saving;
    assert.equal(m.activeAccountUuid, b);
    assert.equal(m.form.items[0].product_id, 2);
    assert.equal(m.form.items[0].count, 3);
    await m.selectAccount(a);
    assert.equal(m.form.items[0].product_id, 1);
    assert.equal(m.form.items[0].count, 2);
});
test("customer, discount, payment and consignment state do not leak to another account", async (t) => {
    const { m } = await model(t);
    m.form.customer_id = 99;
    m.form.total_weight_kg = "2.750";
    m.form.client_name = "Cliente 99";
    m.form.discounts = { total: [{ type: "percent", value: "10" }] };
    m.cashReceived = "200.00";
    m.consignmentMode = true;
    m.consignmentSelected = 8;
    await m.selectAccount(b);
    assert.equal(m.form.customer_id, null);
    assert.equal(m.form.total_weight_kg, "");
    assert.equal(m.cashReceived, "");
    assert.equal(m.consignmentMode, false);
    assert.deepEqual(m.form.discounts, {});
    await m.selectAccount(a);
    assert.equal(m.form.customer_id, 99);
    assert.equal(m.form.total_weight_kg, "2.750");
    assert.equal(m.cashReceived, "200.00");
    assert.equal(m.consignmentSelected, 8);
});
test("failed synchronization retains the frozen request for the same account", async (t) => {
    const { m, records } = await model(t);
    m.form.items.push(line(1, 2));
    m.api = async () => {
        throw Error("Offline");
    };
    await assert.rejects(m.flushDraft(true));
    const first = structuredClone(records.get(a).request);
    m.form.items[0].count = 5;
    await assert.rejects(m.flushDraft(true));
    assert.deepEqual(records.get(a).request, first);
    assert.equal(m.form.items[0].count, 5);
});
test("Alt shortcuts select numbered accounts and previous/next without confirming payment", async (t) => {
    const { m } = await model(t);
    document.querySelector = () => null;
    let prevented = 0,
        charges = 0;
    m.save = () => charges++;
    const key = (key) => ({
        key,
        altKey: true,
        preventDefault() {
            prevented++;
        },
    });
    await m.accountKeydown(key("2"));
    assert.equal(m.activeAccountUuid, b);
    await m.accountKeydown(key("ArrowLeft"));
    assert.equal(m.activeAccountUuid, a);
    await m.accountKeydown(key("ArrowRight"));
    assert.equal(m.activeAccountUuid, b);
    await m.accountKeydown(key("1"));
    assert.equal(m.activeAccountUuid, a);
    assert.equal(prevented, 4);
    assert.equal(charges, 0);
    m.accountShortcuts = false;
    await m.accountKeydown(key("2"));
    assert.equal(m.activeAccountUuid, a);
    m.accountShortcuts = true;
    document.querySelector = () => ({ open: true });
    await m.accountKeydown(key("2"));
    assert.equal(m.activeAccountUuid, a);
    document.querySelector = () => null;
});
test("pending checkout blocks only its own cart and survives dismissing the payment sheet", async (t) => {
    const { m } = await model(t);
    m.pending = { revision: 0, date: "2026-12-20", cash_received_cents: 100 };
    m.accountMeta = { ...m.accountMeta, state: "CHECKOUT_IN_PROGRESS" };
    await m.selectAccount(b);
    assert.equal(m.pending, null);
    assert.equal(m.accountEditable, true);
    await m.selectAccount(a);
    assert.equal(m.pending.cash_received_cents, 100);
    assert.equal(m.accountEditable, false);
});
test("Mac Option symbols use the physical shortcut key and preserve cursor movement in text fields", async (t) => {
    const { m } = await model(t);
    document.querySelector = () => null;
    await m.accountKeydown({
        key: "™",
        code: "Digit2",
        altKey: true,
        preventDefault() {},
    });
    assert.equal(m.activeAccountUuid, b);
    await m.accountKeydown({
        key: "ArrowLeft",
        code: "ArrowLeft",
        altKey: true,
        target: { tagName: "INPUT" },
        preventDefault() {
            assert.fail("Native cursor movement must remain available");
        },
    });
    assert.equal(m.activeAccountUuid, b);
});
test("a late alias update cannot replace another account metadata", async (t) => {
    const { m } = await model(t),
        original = m.api,
        late = defer();
    m.closeDialog = () => {};
    await m.flushDraft(true);
    m.accountAlias = "Mesa uno";
    m.api = async (path, method, body) =>
        path === "/accounts/" + a + "/alias"
            ? late.promise
            : original(path, method, body);
    const changing = m.accountAction("alias");
    await new Promise((r) => setTimeout(r, 0));
    await m.selectAccount(b);
    late.resolve({
        data: {
            ...canonical(a, 1),
            revision: 2,
            account: { ...canonical(a, 1).account, alias: "Mesa uno" },
        },
    });
    await changing;
    assert.equal(m.activeAccountUuid, b);
    assert.equal(m.accountMeta.uuid, b);
    assert.equal(m.accountMeta.alias, "Azul");
});
test("an uncertain transfer keeps the same protected request for retry", async (t) => {
    const { m, records } = await model(t);
    m.accountMovePreview = { preview_hash: "a".repeat(64), after: [] };
    m.accountMoveRequest = {
        request_id: crypto.randomUUID(),
        operation: "move",
        sources: [{ uuid: a, revision: 0 }],
        target_uuid: b,
        preview: true,
        reason: "Separar compra",
    };
    const requests = [];
    m.api = async (path, method, body) => {
        requests.push(structuredClone(body));
        throw Error("Respuesta perdida");
    };
    await m.commitAccountMove();
    assert.equal(
        records.get("operation").request.request_id,
        m.accountMoveRequest.request_id,
    );
    assert.equal(m.accountMoveRequest.preview, false);
    m.accountMoveReason = "Otro motivo";
    await m.commitAccountMove();
    assert.deepEqual(requests[0], requests[1]);
});

test("cold redacted backups hydrate server contact without turning a clean account into a dirty empty-contact save", async (t) => {
    const { m, records, server } = await model(t);
    server.get(b).client_phone = "3125550190";
    server.get(b).client_address = "Dirección sintética";
    const form = structuredClone(m.form),
        saved = JSON.parse(m.draftSavedJson);
    for (const k of [
        "client_phone",
        "client_address",
        "client_email",
        "client_permit",
    ]) {
        delete form[k];
        delete saved[k];
    }
    records.set(b, {
        schemaVersion: 2,
        form,
        saved: JSON.stringify(saved),
        revision: 0,
    });
    await m.selectAccount(b);
    assert.equal(m.form.client_phone, "3125550190");
    assert.equal(m.form.client_address, "Dirección sintética");
    assert.equal(JSON.stringify(m.draftSnapshot()), m.draftSavedJson);
    assert.equal(m.accountConflict, false);
});

test('account labels follow the assigned customer immediately and remain isolated between accounts', async (t) => {
    const {m}=await model(t);
    m.form.client_name='María López';
    assert.equal(m.computeActiveAccountLabel(),'María López');
    assert.equal(m.accountDisplayName({uuid:a,number:1,customer_name:'Nombre anterior'}),'María López');
    assert.equal(m.accountDisplayName({uuid:b,number:2,customer_name:'José Pérez'}),'José Pérez');
    m.form.client_name='';
    assert.match(m.computeActiveAccountLabel(),/^Cuenta 01/);
    m.form.client_name='Venta al público';
    assert.match(m.computeActiveAccountLabel(),/^Cuenta 01/);
    assert.equal(m.accountDisplayName({uuid:b,number:2,alias:'Entrega',customer_name:''}),'Cuenta 02 · Entrega');
});

test('two devices can edit and save again after accepting the server discount version', async (t) => {
    const A = (await model(t)).m;
    const B = (await model(t)).m;
    let remote = canonical(a, 1);
    const product = {id:1,name:'Producto sintético',unit:'pza',price_options:[{key:'unit',product_id:1,price_tier:'unit',unit_price:'100.00',units:1,can_sell:true}]};
    const api = async (path, method='GET', body) => {
        if (path.endsWith('/activate')) return {data:{}};
        if (path.startsWith('/accounts?')) return {data:{data:[{...remote.account,revision:remote.revision}],total:1}};
        if (method === 'PUT') {
            if (body.revision !== remote.revision) throw Object.assign(new Error('Cambió en otro dispositivo'),{status:409});
            remote={...remote,...structuredClone(body),revision:remote.revision+1,items:body.items.map(l=>({...structuredClone(l),product}))};
        }
        return {data:structuredClone(remote)};
    };
    A.api=api;B.api=api;
    B.showDialog=()=>{};B.closeDialog=()=>{};
    A.form.items.push({...line(1,1),price_options:product.price_options});
    await A.flushDraft(true);
    await B.refreshAccounts();
    assert.equal(B.form.items.length,1);
    A.form.discounts={total:{type:'percent',value:'10'}};
    await A.flushDraft(true);
    B.form.items[0].unit_price='120.00';
    B.form.items[0].entered_price='120.00';
    await assert.rejects(B.flushDraft(true));
    assert.equal(B.accountConflict,true);
    B.posLegacyConflict=true;
    B.posSyncState="CONFLICT";
    await B.resolveAccountConflict();
    await B.useServerAccountVersion();
    assert.equal(B.accountConflict,false);
    assert.equal(B.posLegacyConflict,false);
    assert.notEqual(B.posSyncState,"CONFLICT");
    assert.equal(B.locked,false);
    assert.equal(B.form.discounts.total.value,'10');
    B.form.items[0].unit_price='130.00';
    B.form.items[0].entered_price='130.00';
    await B.flushDraft(true);
    assert.equal(remote.items[0].unit_price,'130.00');
    assert.equal(B.draftError,'');
});

test('cart shortcuts open the requested split or merge without defaulting to move', async (t) => {
    const {m} = await model(t);
    m.accountMeta.permissions = {edit:true, move:true, split:true, merge:true};
    const dialogs = [];
    m.refreshAccounts = async () => {};
    m.showDialog = name => dialogs.push(name);
    await m.openAccountMove('split');
    assert.equal(m.accountMoveOperation, 'split');
    assert.deepEqual(m.accountMoveQuantities, {});
    await m.openAccountMove('merge');
    assert.equal(m.accountMoveOperation, 'merge');
    assert.deepEqual(m.accountMoveSources, []);
    assert.deepEqual(dialogs, ['accountMoveDialog', 'accountMoveDialog']);
    m.accountMeta.permissions.merge = false;
    await m.openAccountMove('merge');
    assert.equal(dialogs.length, 2);
    assert.match(m.accountError, /permiso/);
});

test('opening another cart operation preserves an uncertain committed reorganization', async (t) => {
    const {m} = await model(t);
    const request = {request_id:crypto.randomUUID(), operation:'merge', preview:false};
    m.accountMoveRequest = request;
    m.accountMoveOperation = 'merge';
    const dialogs = [];
    m.showDialog = name => dialogs.push(name);
    await m.openAccountMove('split');
    assert.strictEqual(m.accountMoveRequest, request);
    assert.equal(m.accountMoveOperation, 'merge');
    assert.deepEqual(dialogs, ['accountMoveDialog']);
});

test('adding a renamed catalog product refreshes its cart label without resetting negotiated values', async (t) => {
    const {m} = await model(t);
    m.form.items = [{...line(7, 2), name:'Nombre anterior', captured_name:'Texto original', unit_price:'80.00', entered_price:'80.00', notes:'Conservar nota'}];
    const offer = {key:'unit', price_tier:'unit', product_id:7, unit_price:'100.00', units:1, label:'Pieza'};
    m.appendLine({id:7,name:'Nombre actualizado',price_options:[offer]}, offer, 1);
    assert.equal(m.form.items.length, 1);
    assert.equal(m.form.items[0].name, 'Nombre actualizado');
    assert.equal(m.form.items[0].captured_name, 'Texto original');
    assert.equal(m.form.items[0].count, 3);
    assert.equal(m.form.items[0].unit_price, '80.00');
    assert.equal(m.form.items[0].entered_price, '80.00');
    assert.equal(m.form.items[0].notes, 'Conservar nota');
});
