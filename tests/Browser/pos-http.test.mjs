import test from "node:test";
import assert from "node:assert/strict";
import { posRequest } from "../../resources/js/pos-http.js";
const headers = { "Content-Type": "application/json" };
for (const [status, kind] of [
    [400, "VALIDATION_ERROR"],
    [401, "UNAUTHORIZED"],
    [403, "FORBIDDEN"],
    [404, "NOT_FOUND"],
    [408, "TIMEOUT"],
    [409, "CONFLICT"],
    [419, "CSRF_EXPIRED"],
    [422, "VALIDATION_ERROR"],
    [429, "RATE_LIMITED"],
    [500, "SERVER_ERROR"],
    [502, "SERVICE_UNAVAILABLE"],
    [503, "SERVICE_UNAVAILABLE"],
    [504, "TIMEOUT"],
])
    test("preserves HTTP " + status + " even for an HTML error", async () => {
        await assert.rejects(
            posRequest("/prices", {
                method: "POST",
                body: { request_id: "same" },
                fetcher: async () =>
                    new Response("<html>Gateway failure</html>", {
                        status,
                        headers: {
                            "Content-Type": "text/html",
                            "Retry-After": "3",
                        },
                    }),
            }),
            (e) =>
                e.status === status &&
                e.kind === kind &&
                e.retryAfterMs === 3000,
        );
    });
test("distinguishes empty and invalid success responses from confirmed operations", async () => {
    for (const body of ["", "bad json"]) {
        await assert.rejects(
            posRequest("/prices", {
                method: "POST",
                body: {},
                fetcher: async () =>
                    new Response(body, { status: 200, headers }),
            }),
            (e) => e.status === 200 && e.kind === "UNKNOWN_CONFIRMATION",
        );
        await assert.rejects(
            posRequest("/context", {
                fetcher: async () => new Response(body, { headers }),
            }),
            (e) => e.kind === "INVALID_RESPONSE",
        );
    }
});
test("offline, network loss after send, cancellation and never resolving fetch are bounded", async () => {
    await assert.rejects(
        posRequest("/prices", {
            method: "POST",
            online: () => false,
            fetcher: () => assert.fail(),
        }),
        (e) => e.kind === "NETWORK_ERROR" && e.confirmation === "not_sent",
    );
    await assert.rejects(
        posRequest("/prices", {
            method: "POST",
            fetcher: async () => {
                throw TypeError("network");
            },
        }),
        (e) => e.kind === "NETWORK_ERROR" && e.confirmation === "unknown",
    );
    await assert.rejects(
        posRequest("/prices", {
            method: "POST",
            timeoutMs: 10,
            fetcher: () => new Promise(() => {}),
        }),
        (e) => e.kind === "TIMEOUT",
    );
    const c = new AbortController();
    c.abort();
    await assert.rejects(
        posRequest("/context", { signal: c.signal }),
        (e) => e.kind === "REQUEST_ABORTED",
    );
});
test("419 refreshes once with same payload and correlation without disabling CSRF", async () => {
    const sent = [];
    let refresh = 0;
    const body = { request_id: "unchanged", unit_price: "10.00" };
    const fetcher = async (url, o) => {
        sent.push(o);
        return sent.length === 1
            ? new Response("CSRF expired", { status: 419 })
            : new Response('{"data":{"ok":true}}', { headers });
    };
    await posRequest("/prices", {
        method: "POST",
        body,
        headers: { "X-CSRF-TOKEN": "old" },
        fetcher,
        refreshSession: async () => {
            refresh++;
            return { csrfToken: "new" };
        },
    });
    assert.equal(refresh, 1);
    assert.equal(sent[0].body, sent[1].body);
    assert.equal(
        sent[0].headers["X-POS-Correlation-ID"],
        sent[1].headers["X-POS-Correlation-ID"],
    );
    assert.equal(sent[1].headers["X-CSRF-TOKEN"], "new");
    let n = 0;
    await assert.rejects(
        posRequest("/prices", {
            method: "POST",
            body,
            fetcher: async () => {
                n++;
                return new Response("", { status: 419 });
            },
            refreshSession: async () => ({ csrfToken: "new" }),
        }),
        (e) => e.status === 419,
    );
    assert.equal(n, 2);
});
test("login redirects and HTML forms are session expiry, not JSON/network failures", async () => {
    const r = new Response(
        '<form action="/login"><input name="password"></form>',
        { headers: { "Content-Type": "text/html" } },
    );
    await assert.rejects(
        posRequest("/prices", { method: "POST", fetcher: async () => r }),
        (e) => e.kind === "SESSION_EXPIRED",
    );
});
