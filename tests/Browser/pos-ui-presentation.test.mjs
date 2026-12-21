import test from "node:test";
import assert from "node:assert/strict";
import {
    formatPosQuantity,
    posMobileUi,
} from "../../resources/js/pos-mobile-ui.js";
test("quantity labels remove trailing zeros while preserving three-decimal source values", () => {
    const source = ["2.000", "3.000", "2.500", "0.125", "1234.000"];
    assert.deepEqual(source.map(formatPosQuantity), [
        "2",
        "3",
        "2.5",
        "0.125",
        "1,234",
    ]);
    assert.deepEqual(source, ["2.000", "3.000", "2.500", "0.125", "1234.000"]);
});
test("a selected additional presentation stays visible without changing selection or option order", () => {
    const options = Array.from({ length: 5 }, (_, i) => ({
        key: String(i),
        unit_price: "25.00",
    }));
    const model = {
        ...posMobileUi(),
        presentationOptions: () => options,
        presentationKey: (p, o) => o.key,
        offer: () => options[4],
    };
    assert.deepEqual(
        model.displayPresentations({}).map((o) => o.key),
        ["0", "1", "2", "3"],
    );
    assert.deepEqual(
        model.otherPresentations({}).map((o) => o.key),
        ["4"],
    );
    assert.deepEqual(
        options.map((o) => o.key),
        ["0", "1", "2", "3", "4"],
    );
});
test("quantity editor continues delegating validation and changes to the existing operation", () => {
    const line = { count: 2 },
        calls = [];
    const model = {
        ...posMobileUi(),
        form: { items: [line] },
        activeLine: line,
        quantityInput: "3",
        error: "",
        setCardQuantity: (...args) => calls.push(args),
        closeDialog: (name) => calls.push(name),
    };
    model.saveLineQuantity();
    assert.equal(calls[0][0], line);
    assert.equal(calls[0][1], "3");
    assert.equal(calls[1], "quantityDialog");
    assert.equal(line.count, 2);
});

test("visual ordering remains stable while keyboard navigation follows the displayed tabs without mutating server rows", () => {
    globalThis.document = { querySelector: () => null };
    const rows = [
            { uuid: "B", number: 2 },
            { uuid: "A", number: 1 },
        ],
        calls = [];
    const model = {
        ...posMobileUi(),
        accountRows: rows,
        accountsEnabled: true,
        accountShortcuts: true,
        activeAccountUuid: "A",
        selectAccount: (id) => calls.push(id),
    };
    assert.deepEqual(
        model.visualAccountRows().map((r) => r.uuid),
        ["A", "B"],
    );
    model.visualAccountKeydown({
        code: "Digit2",
        key: "2",
        altKey: true,
        target: {},
        preventDefault() {},
    });
    assert.deepEqual(calls, ["B"]);
    assert.deepEqual(
        rows.map((r) => r.uuid),
        ["B", "A"],
    );
});
