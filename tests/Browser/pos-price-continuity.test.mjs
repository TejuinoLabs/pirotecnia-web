import test from "node:test";
import assert from "node:assert/strict";
import { posPriceReview } from "../../resources/js/pos-price-review.js";
const cents = (v) => BigInt(Math.round(Number(v) * 100));
function model() {
    const d = {
        id: crypto.randomUUID(),
        origin: { account: "A", location: 1, type: 1 },
        product: { id: 1, name: "Artículo sin precio" },
        offer: {
            product_id: 1,
            key: "unit",
            requires_price: true,
            unit_price: "0.00",
        },
        amount: 5,
        edit: false,
        autoAdd: false,
        added: false,
        request: null,
    };
    const m = {
        ...posPriceReview(),
        activeAccountUuid: "A",
        draftUuid: "A",
        priceDraft: d,
        priceInput: "10.00",
        priceReason: "Precio capturado",
        form: {
            items: Array.from({ length: 7 }, (_, id) => ({ id })),
            warehouse_location_id: 1,
            client_type_id: 1,
        },
        context: { can_save_prices: true, can_override_prices: true },
        visibleProducts: [],
        pending: null,
        priceSaving: false,
        cents,
        money: (v) => "$" + (Number(v) / 100).toFixed(2),
        $refs: { priceDialog: { close() {} } },
        appendLine(p, o, n, options) {
            this.form.items.push({ id: p.id, count: n, ...options });
            return { status: "added" };
        },
        queueDraftSave() {},
        finishScannerReview() {},
    };
    return m;
}
const defer = () => {
    let resolve, reject;
    const promise = new Promise((yes, no) => {
        resolve = yes;
        reject = no;
    });
    return { promise, resolve, reject };
};
for (const status of [419, 422, 409, 429, 500, 502, 503, 504])
    test(
        "failed price " +
            status +
            " permits temporary price without losing seven lines",
        async () => {
            const m = model();
            m.api = async () => {
                throw Object.assign(Error("fallo específico"), {
                    status,
                    kind: status === 419 ? "CSRF_EXPIRED" : "SERVER_ERROR",
                    confirmation: status < 500 ? "rejected" : "unknown",
                });
            };
            await m.confirmPrice(true);
            assert.equal(m.priceSaving, false);
            assert.equal(m.form.items.length, 7);
            await m.confirmPrice(false);
            assert.equal(m.form.items.length, 8);
            assert.equal(m.form.items.at(-1).price, "10.00");
            assert.equal(m.priceDraft, null);
        },
    );
test("close during a slow save permits another account; late response never adds there", async () => {
    const m = model(),
        late = defer();
    m.api = () => late.promise;
    const d = m.priceDraft,
        pending = m.confirmPrice(true);
    await Promise.resolve();
    await Promise.resolve();
    m.cancelPrice();
    m.activeAccountUuid = "B";
    late.resolve({
        data: { product_id: 1, price_tier: "unit", unit_price: "10.00" },
    });
    await pending;
    assert.equal(m.form.items.length, 7);
    assert.equal(m.priceSaving, false);
    assert.equal(d.state, "CONFIRMED");
    assert.equal(d.added, false);
});
test("temporary add during catalog save and repeated acknowledgement add only once", async () => {
    const m = model(),
        late = defer();
    m.api = () => late.promise;
    const d = m.priceDraft,
        p = m.confirmPrice(true);
    await Promise.resolve();
    await m.confirmPrice(false);
    late.resolve({
        data: { product_id: 1, price_tier: "unit", unit_price: "10.00" },
    });
    await p;
    assert.equal(m.form.items.length, 8);
    m.finishPriceReview(d, { price: "10.00" });
    assert.equal(m.form.items.length, 8);
});
test("unknown result retry uses exact original request and price after modal was closed", async () => {
    const m = model(),
        sent = [];
    m.api = async (path, method, body) => {
        sent.push(structuredClone(body));
        if (sent.length === 1) throw Error("lost");
        return {
            data: { product_id: 1, price_tier: "unit", unit_price: "10.00" },
        };
    };
    await m.confirmPrice(true);
    const d = m.priceDraft;
    m.cancelPrice();
    m.priceInput = "999.00";
    await m.retryCatalogPrice(false, d);
    assert.deepEqual(sent[0], sent[1]);
    assert.equal(m.form.items.length, 7);
});

for (const action of ["pendingPrice", "cancelPrice", "existingPrice"])
    test("failed catalog save permits " + action, async () => {
        const m = model();
        if (action === "existingPrice") {
            m.priceDraft.offer.unit_price = "8.00";
            m.priceDraft.offer.requires_price = false;
        }
        m.api = async () => {
            throw Object.assign(Error("lost"), { kind: "NETWORK_ERROR" });
        };
        await m.confirmPrice(true);
        const d = m.priceDraft,
            request = d.request;
        m[action]();
        assert.equal(m.priceDraft, null);
        assert.equal(m.priceSaving, false);
        assert.equal(m.form.items.length, action === "cancelPrice" ? 7 : 8);
        assert.equal(d.request, request);
        if (action === "pendingPrice")
            assert.equal(m.form.items.at(-1).pending, true);
    });
test("out of order acknowledgements keep captured prices and account identity", async () => {
    const m = model(),
        first = defer(),
        second = defer();
    let calls = 0;
    m.api = () => (++calls === 1 ? first.promise : second.promise);
    const a = m.priceDraft,
        one = m.confirmPrice(true);
    m.cancelPrice();
    const b = {
        ...a,
        id: crypto.randomUUID(),
        origin: { account: "B", location: 1, type: 1 },
        product: { id: 2 },
        request: null,
        added: false,
    };
    m.activeAccountUuid = "B";
    m.priceDraft = b;
    const two = m.confirmPrice(true);
    second.resolve({ data: { product_id: 2, unit_price: "10.00" } });
    await two;
    first.resolve({ data: { product_id: 1, unit_price: "10.00" } });
    await one;
    assert.equal(m.form.items.length, 8);
    assert.equal(m.form.items.at(-1).id, 2);
    assert.equal(a.added, false);
});
