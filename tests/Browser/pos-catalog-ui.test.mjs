import test from "node:test";
import assert from "node:assert/strict";
import {
    buildPresentationIndex,
    presentationEntry,
    syncAppearance,
    posCatalogUi,
} from "../../resources/js/pos-catalog-ui.js";
const p = { id: 1 },
    offers = [1, 2, 3].map((id, i) => ({
        product_id: id,
        presentation_id: id + 10,
        price_tier: "unit",
        key: "p" + id,
        unit_price: ["3.00", "25.00", "200.00"][i],
        units: [1, 10, 100][i],
    }));
const lines = () =>
    offers.map((o, i) => ({
        product_id: o.product_id,
        presentation_id: o.presentation_id,
        price_tier: "unit",
        line_uuid: "l" + i,
        count: [5, 2, 1][i],
        unit_price: o.unit_price,
    }));
test("commercial quantities stay 5/2/1 and do not convert 100 individual units into a pack", () => {
    const rows = lines(),
        index = buildPresentationIndex(rows);
    assert.deepEqual(
        offers.map((o) => presentationEntry(index, p, o).quantity),
        [5, 2, 1],
    );
    assert.equal(
        rows.reduce((s, l, i) => s + l.count * Number(offers[i].unit_price), 0),
        265,
    );
    assert.equal(
        rows.reduce((s, l, i) => s + l.count * offers[i].units, 0),
        125,
    );
    rows[0].count = 100;
    assert.deepEqual(
        offers.map(
            (o) =>
                presentationEntry(buildPresentationIndex(rows), p, o).quantity,
        ),
        [100, 2, 1],
    );
});
test("same presentation with manual conditions is summed only for display, retains exact line identity and prices", () => {
    const rows = lines();
    rows.push({
        ...rows[0],
        line_uuid: "manual",
        count: 2,
        unit_price: "2.50",
        entered_price: "2.50",
        notes: "Ajuste autorizado",
    });
    const before = JSON.stringify(rows),
        entry = presentationEntry(buildPresentationIndex(rows), p, offers[0]);
    assert.equal(entry.quantity, 7);
    assert.equal(entry.lines.length, 2);
    assert.equal(entry.lines[1], rows[3]);
    assert.equal(JSON.stringify(rows), before);
});
test("real IDs separate presentations with equal names/prices and legacy references remain readable", () => {
    const rows = [
        { product_id: 1, presentation_id: 11, count: 2 },
        { product_id: 1, presentation_id: 12, count: 9 },
        { product_id: 1, count: 1 },
    ];
    assert.equal(
        presentationEntry(buildPresentationIndex(rows), p, offers[0]).quantity,
        3,
    );
    assert.equal(
        presentationEntry(buildPresentationIndex(rows), p, {
            ...offers[0],
            presentation_id: 12,
        }).quantity,
        10,
    );
});
test("rebuilding from another account, removal and recovered arrays never retain stale counts", () => {
    for (const [rows, expected] of [
        [lines(), [5, 2, 1]],
        [
            [
                { ...lines()[0], count: 1 },
                { ...lines()[2], count: 3 },
            ],
            [1, 0, 3],
        ],
        [[], [0, 0, 0]],
    ])
        assert.deepEqual(
            offers.map(
                (o) =>
                    presentationEntry(buildPresentationIndex(rows), p, o)
                        .quantity,
            ),
            expected,
        );
});
test("transition counters stay neutral until their derived source matches the visible account", () => {
    const m = {
        ...posCatalogUi(),
        accountLoading: true,
        activeAccountUuid: "B",
        presentationIndexAccount: "A",
        form: { items: [] },
    };
    assert.equal(m.catalogCountsReady(), false);
});
const clean = { online: true, ready: true, created: true, keep: true, age: 0 };
for (const [label, patch] of [
    ["Guardado", {}],
    ["Cambios pendientes", { dirty: true }],
    ["Cambios pendientes", { request: true }],
    ["Guardando…", { saving: true }],
    ["El guardado está tardando", { saving: true, age: 5000 }],
    ["Esperando confirmación", { saving: true, age: 15000 }],
    ["Sin conexión", { online: false, backup: true }],
    ["Confirmación pendiente", { unknown: true }],
    ["Error al guardar", { error: true }],
    ["Revisar cambios", { conflict: true }],
    ["Cargando cuenta", { loading: true }],
    ["Sin confirmar", { created: false }],
])
    test("sync derives " + label, () => {
        assert.equal(syncAppearance({ ...clean, ...patch }).label, label);
    });
test("expired connectivity does not imply saved and changing data after an acknowledgment wins over clean flags", () => {
    assert.notEqual(syncAppearance({ ...clean, dirty: true }).key, "saved");
    assert.notEqual(syncAppearance({ ...clean, keep: false }).key, "saved");
    assert.equal(
        syncAppearance({ ...clean, online: false, backup: false }).key,
        "error",
    );
});

test("one physical presentation aggregates different commercial rates without merging their lines", () => {
    const a = {
            product_id: 1,
            presentation_id: 11,
            price_tier: "unit",
            count: 2,
            unit_price: "3.00",
        },
        b = { ...a, price_tier: "distributor", count: 4, unit_price: "2.00" };
    const result = presentationEntry(
        buildPresentationIndex([a, b]),
        p,
        offers[0],
    );
    assert.equal(result.quantity, 6);
    assert.deepEqual(result.lines, [a, b]);
});

test("a legacy line without presentation ID is never duplicated across ambiguous catalog presentations", () => {
    const options = [
        { product_id: 1, presentation_id: 11, price_tier: "unit" },
        { product_id: 1, presentation_id: 12, price_tier: "unit" },
    ];
    const index = buildPresentationIndex([
        { product_id: 1, presentation_id: 11, count: 2 },
        { product_id: 1, presentation_id: 12, count: 9 },
        { product_id: 1, count: 1 },
    ]);
    assert.deepEqual(
        options.map(
            (o) =>
                presentationEntry(index, { id: 1, price_options: options }, o)
                    .quantity,
        ),
        [2, 9],
    );
});
