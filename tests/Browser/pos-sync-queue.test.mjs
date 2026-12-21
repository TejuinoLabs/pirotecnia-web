import test from "node:test";
import assert from "node:assert/strict";
import { PosSyncQueue } from "../../resources/js/pos-sync-queue.js";
function queue() {
    let now = 0;
    const q = new PosSyncQueue({
        now: () => now,
        random: () => 0,
        setTimer: () => 1,
        clearTimer() {},
    });
    return { q, advance: (ms) => (now += ms) };
}
test("retries preserve frozen payload, Retry-After and latest intent until confirmation", async () => {
    const { q, advance } = queue();
    const body = { request_id: "same", revision: 1, quantity: 2 };
    let n = 0;
    q.schedule(
        "a",
        "A",
        "draft",
        body,
        async () => {
            n++;
            if (n < 2) throw { kind: "SERVER_ERROR", status: 500 };
        },
        { kind: "RATE_LIMITED", retryAfterMs: 5000 },
    );
    body.quantity = 9;
    advance(4999);
    await q.drain();
    assert.equal(n, 0);
    advance(1);
    await q.drain();
    assert.equal(n, 1);
    assert.equal(q.snapshot()[0].payload.quantity, 2);
    advance(100000);
    await q.drain();
    assert.equal(n, 2);
    assert.equal(q.snapshot().length, 0);
});
test("one pending account does not block another and each account is serial", async () => {
    const { q, advance } = queue();
    let release,
        started = [];
    q.schedule(
        "a",
        "A",
        "draft",
        {},
        () =>
            new Promise((r) => {
                started.push("a");
                release = r;
            }),
        { kind: "NETWORK_ERROR" },
    );
    q.schedule("a2", "A", "price", {}, async () => started.push("a2"), {
        kind: "NETWORK_ERROR",
    });
    q.schedule("b", "B", "draft", {}, async () => started.push("b"), {
        kind: "NETWORK_ERROR",
    });
    advance(5000);
    const running = q.drain();
    await Promise.resolve();
    assert.deepEqual(started, ["a", "b"]);
    release();
    await running;
    await q.drain();
    assert.deepEqual(started, ["a", "b", "a2"]);
});
test("validation/authentication conflicts stop rather than leave SYNCING forever; finance is never automatic", async () => {
    const { q, advance } = queue();
    q.schedule(
        "a",
        "A",
        "draft",
        {},
        async () => {
            throw {
                kind: "VALIDATION_ERROR",
                status: 422,
                confirmation: "rejected",
            };
        },
        { kind: "NETWORK_ERROR" },
    );
    advance(5000);
    await q.drain();
    assert.equal(q.snapshot()[0].state, "REJECTED");
    assert.throws(() =>
        q.schedule("payment", "A", "payment", {}, () => {}, {
            kind: "NETWORK_ERROR",
        }),
    );
});
test("transient failures stop after a finite budget", async () => {
    const { q, advance } = queue();
    let calls = 0;
    q.schedule(
        "a",
        "A",
        "draft",
        {},
        async () => {
            calls++;
            throw { kind: "SERVER_ERROR" };
        },
        { kind: "SERVER_ERROR" },
    );
    for (let i = 0; i < 20; i++) {
        advance(100000);
        await q.drain();
    }
    assert.equal(calls, 5);
    assert.equal(q.snapshot()[0].state, "UNKNOWN_RESULT");
});

test("reactive Alpine payloads are serialized without retaining proxies", () => {
    const q = new PosSyncQueue({ setTimer: () => 0, clearTimer: () => {} });
    const body = new Proxy(
        { request_id: "stable", revision: 2, items: [{ count: 1 }] },
        {},
    );
    q.schedule("save", "account", "draft", body, async () => {}, {
        kind: "NETWORK_ERROR",
    });
    body.items[0].count = 2;
    assert.equal(q.snapshot()[0].payload.items[0].count, 1);
    q.close();
});

test("later operations cannot overtake an earlier Retry-After in the same account", async () => {
    const { q, advance } = queue();
    const calls = [];
    q.schedule("first", "A", "price", {}, async () => calls.push("first"), {
        kind: "RATE_LIMITED",
        retryAfterMs: 5000,
    });
    q.schedule("second", "A", "draft", {}, async () => calls.push("second"), {
        kind: "NETWORK_ERROR",
    });
    q.schedule("other", "B", "draft", {}, async () => calls.push("other"), {
        kind: "NETWORK_ERROR",
    });
    advance(1000);
    await q.drain();
    assert.deepEqual(calls, ["other"]);
    advance(4000);
    await q.drain();
    await q.drain();
    assert.deepEqual(calls, ["other", "first", "second"]);
});
