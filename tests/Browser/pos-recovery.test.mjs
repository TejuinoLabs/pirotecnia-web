import test from "node:test";
import assert from "node:assert/strict";
import { posContinuity } from "../../resources/js/pos-continuity.js";
const id = "10000000-0000-4000-8000-000000000011",
    device = "10000000-0000-4000-8000-000000000012";
const storage = () => {
    const values = new Map();
    return {
        getItem: (k) => values.get(k) || null,
        setItem: (k, v) => values.set(k, v),
    };
};
function model(
    t,
    {
        record = null,
        server = { uuid: id, revision: 2, status: "open", items: [] },
        fail = false,
        sharedRecords = null,
    } = {},
) {
    globalThis.document = Object.assign(new EventTarget(), {
        hidden: false,
        visibilityState: "visible",
        querySelector: () => null,
    });
    globalThis.window = Object.assign(new EventTarget(), {
        confirm: () => true,
    });
    globalThis.localStorage = storage();
    globalThis.sessionStorage = storage();
    const records =
        sharedRecords ||
        new Map(record ? [["continuity:" + id, structuredClone(record)]] : []);
    const vault = {
        keys: async () => [...records.keys()],
        get: async (key) => records.get(key),
        put: async (key, value) => {
            if (fail) throw Error("Quota");
            records.set(key, structuredClone(value));
        },
        close() {},
    };
    const m = {
        ...posContinuity(1, { vaultFactory: async () => vault }),
        $root: {},
        $watch() {},
        $refs: { priceDialog: { open: false }, captureDialog: { open: false } },
        deviceId: device,
        draftUuid: id,
        draftRevision: server.revision,
        draftCreated: true,
        draftClosed: false,
        draftSavedJson: "{}",
        keepCart: true,
        form: {
            date: "2026-12-20",
            items: [
                {
                    id: 88,
                    line_uuid: id,
                    count: 1,
                    name: "Servidor",
                    unit_price: "10.00",
                },
            ],
            warehouse_location_id: 1,
            client_name: "Referencia",
            client_phone: "NO-CACHE-PHONE",
            client_email: "NO-CACHE-EMAIL",
            client_address: "NO-CACHE-ADDRESS",
            client_permit: "NO-CACHE-PERMIT",
        },
        priceReviews: [],
        captureOperations: [],
        closeDialog() {},
        showDialog() {},
        draftSnapshot() {
            return { ...this.form };
        },
        api: async (path) =>
            path === "/recovery/bootstrap"
                ? {
                      data: {
                          available: true,
                          user_id: 1,
                          vault_key: "fixture",
                      },
                  }
                : { data: server },
        refreshPosSession: async () => ({ csrfToken: "fixture" }),
        applyDraft: async function (d) {
            this.form.items = d.items;
            this.draftRevision = d.revision;
        },
    };
    m.setupPosContinuity();
    t.after(() => m.destroyPosContinuity());
    return { m, records };
}
const local = () => ({
    version: 1,
    user: 1,
    device,
    branch: 1,
    account: id,
    draft: id,
    revision: 1,
    created: true,
    closed: false,
    updatedAt: 10,
    syncedAt: 0,
    dirty: true,
    form: {
        items: Array.from({ length: 7 }, (_, i) => ({
            id: i,
            line_uuid: crypto.randomUUID(),
            count: 1,
            name: "Local " + i,
            unit_price: "10.00",
        })),
        warehouse_location_id: 1,
        client_name: "Cliente",
        client_type_id: 1,
    },
    saved: "{}",
    prices: [],
    operations: [],
});
test("a newer local cart is archived before a server version is accepted", async (t) => {
    const record = local(),
        { m, records } = model(t, { record });
    await m.openContinuityVault();
    assert.equal(m.posLegacyConflict, true);
    assert.equal(m.form.items.length, 1);
    assert.equal(m.posRecovery.form.items.length, 7);
    await m.inspectPosRecovery();
    assert.equal(m.posRecovery.form.items.length, 7);
    await m.useServerPosRecovery();
    assert.ok(
        [...records.entries()].some(
            ([key, value]) =>
                key.startsWith("archive:") && value.form.items.length === 7,
        ),
    );
});
test("choosing local changes keeps all seven lines and blocks stale synchronization", async (t) => {
    const { m } = model(t, { record: local() });
    await m.openContinuityVault();
    await m.useLocalPosRecovery();
    assert.equal(m.form.items.length, 7);
    assert.equal(m.draftRevision, 1);
    assert.equal(m.posLegacyConflict, true);
});
test("completed server accounts are never reopened from an old local cart", async (t) => {
    const { m } = model(t, {
        record: local(),
        server: { uuid: id, revision: 3, status: "confirmed", items: [] },
    });
    await m.openContinuityVault();
    await m.useLocalPosRecovery();
    assert.equal(m.form.items.length, 1);
    assert.match(m.posNotice, /finalizada/);
});
test("IndexedDB failure is visible and does not discard the cart or reject new local edits", async (t) => {
    const { m } = model(t, { fail: true });
    await m.openContinuityVault();
    assert.equal(m.posBackupAvailable, false);
    m.form.items.push({ id: 99, count: 3 });
    assert.equal(await m.protectPosState(), false);
    assert.equal(m.form.items.length, 2);
    assert.equal(m.posSyncState, "UNPROTECTED");
    assert.match(m.posBackupError, /Conserva/);
});
test("acknowledged backup omits unnecessary contact information and diagnostic payloads", async (t) => {
    const { m, records } = model(t);
    await m.openContinuityVault();
    await m.protectPosState();
    const body = JSON.stringify(
        records.get("continuity:" + m.posPageId + ":" + id),
    );
    assert.doesNotMatch(body, /NO-CACHE-/);
    m.recordPosAction("test_action", {
        endpoint: "/prices",
        payload: { password: "DO-NOT-LOG" },
        cookie: "DO-NOT-LOG",
    });
    const stored = localStorage.getItem("psr.pos.incidents.1." + device);
    assert.doesNotMatch(stored, /DO-NOT-LOG|cookie|password/);
    for (let i = 0; i < 50; i++) m.recordPosAction("test_action");
    assert.equal(
        JSON.parse(localStorage.getItem("psr.pos.incidents.1." + device)).events
            .length,
        30,
    );
});

test("two page instances retain independent local backups of the same account", async (t) => {
    const records = new Map(),
        one = model(t, { sharedRecords: records }),
        two = model(t, { sharedRecords: records });
    await one.m.openContinuityVault();
    await two.m.openContinuityVault();
    one.m.form.items = local().form.items;
    two.m.form.items = local().form.items.slice(0, 3);
    await Promise.all([one.m.protectPosState(), two.m.protectPosState()]);
    assert.notEqual(one.m.posPageId, two.m.posPageId);
    assert.equal(
        records.get("continuity:" + one.m.posPageId + ":" + id).form.items
            .length,
        7,
    );
    assert.equal(
        records.get("continuity:" + two.m.posPageId + ":" + id).form.items
            .length,
        3,
    );
});

test("recovery requires a successful terminal-state check before replacing the cart", async (t) => {
    const { m } = model(t, { record: local() });
    await m.openContinuityVault();
    m.posRecoveryChecked = false;
    await m.useLocalPosRecovery();
    assert.equal(m.form.items.length, 1);
    assert.match(m.posNotice, /comprobar/);
});

test("simultaneous startup and pageshow initialize recovery once without duplicate row keys", async (t) => {
    const { m } = model(t, { record: local() });
    let calls = 0;
    const api = m.api;
    m.api = async (...args) => {
        if (args[0] === "/recovery/bootstrap") calls++;
        await Promise.resolve();
        return api(...args);
    };
    await Promise.all([m.openContinuityVault(), m.openContinuityVault()]);
    assert.equal(calls, 1);
    assert.equal(m.posRecoveryRows.length, 1);
    assert.equal(new Set(m.posRecoveryRows.map((r) => r.backupKey)).size, 1);
});

test("a payment-pending server account restores only its frozen confirmation, never local editable lines", async (t) => {
    const { m } = model(t, {
        record: local(),
        server: {
            uuid: id,
            revision: 2,
            status: "payment_pending",
            confirmation: { method: "cash" },
            items: [],
        },
    });
    let restored = false;
    m.applyDraft = async (d) => {
        restored = true;
        assert.equal(d.status, "payment_pending");
    };
    await m.openContinuityVault();
    m.posRecoveryChecked = true;
    await m.useLocalPosRecovery();
    assert.equal(restored, true);
    assert.equal(m.form.items.length, 1);
    assert.match(m.posNotice, /cobro pendiente/);
});

test("out of order recovery queries never associate an older response with the latest comparison", async (t) => {
    const { m, records } = model(t, { record: local() });
    const older = local();
    older.updatedAt = 9;
    records.set("archive:older", older);
    await m.openContinuityVault();
    const queries = [];
    m.api = () => new Promise((resolve) => queries.push(resolve));
    const first = m.inspectPosRecovery(id, "archive:older");
    while (queries.length < 1) await new Promise((r) => setImmediate(r));
    const second = m.inspectPosRecovery(id, "continuity:" + id);
    while (queries.length < 2) await new Promise((r) => setImmediate(r));
    queries[1]({ data: { uuid: id, revision: 22, items: [] } });
    await second;
    queries[0]({ data: { uuid: id, revision: 11, items: [] } });
    await first;
    assert.equal(m.posRecoveryServer.revision, 22);
    assert.equal(m.posRecovery.updatedAt, 10);
});
