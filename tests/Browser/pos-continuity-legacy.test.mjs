import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { mkdtemp, mkdir, readFile, writeFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
const manifest = process.argv[2];
assert.ok(manifest?.startsWith("/private/tmp/psr-access-phase2-"));
const fixture = JSON.parse(await readFile(manifest, "utf8"));
const origin = "http://127.0.0.1:8804";
const output = "/private/tmp/psr-p0-ui";
await mkdir(output, { recursive: true });
const profile = await mkdtemp(join(tmpdir(), "psr-access-browser-"));
const chrome = spawn(
    "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
    [
        "--headless",
        "--disable-background-networking",
        "--no-first-run",
        "--no-default-browser-check",
        "--disable-extensions",
        "--password-store=basic",
        "--use-mock-keychain",
        "--remote-debugging-port=0",
        `--user-data-dir=${profile}`,
        "about:blank",
    ],
    { stdio: "ignore" },
);
let socket;
const results = [],
    errors = [];
try {
    let port;
    for (let attempt = 0; attempt < 100; attempt++) {
        try {
            port = (
                await readFile(join(profile, "DevToolsActivePort"), "utf8")
            ).split("\n")[0];
            break;
        } catch {
            await delay(70);
        }
    }
    assert.ok(port, "Chrome did not start");
    const targets = await (
        await fetch(`http://127.0.0.1:${port}/json/list`)
    ).json();
    socket = new WebSocket(
        targets.find((target) => target.type === "page").webSocketDebuggerUrl,
    );
    await new Promise((resolve, reject) => {
        socket.addEventListener("open", resolve, { once: true });
        socket.addEventListener("error", reject, { once: true });
    });
    let next = 0;
    const pending = new Map();
    socket.addEventListener("message", (event) => {
        const message = JSON.parse(event.data);
        if (message.method === "Runtime.exceptionThrown")
            errors.push(
                message.params.exceptionDetails.exception?.description ||
                    message.params.exceptionDetails.text,
            );
        const item = pending.get(message.id);
        if (!item) return;
        clearTimeout(item.timer);
        pending.delete(message.id);
        message.error
            ? item.reject(Error(message.error.message))
            : item.resolve(message.result);
    });
    const command = (method, params = {}) =>
        new Promise((resolve, reject) => {
            const id = ++next,
                timer = setTimeout(() => {
                    pending.delete(id);
                    reject(Error(method + " timeout"));
                }, 20000);
            pending.set(id, { resolve, reject, timer });
            socket.send(JSON.stringify({ id, method, params }));
        });
    const evaluate = async (expression) => {
        const value = await command("Runtime.evaluate", {
            expression,
            awaitPromise: true,
            returnByValue: true,
        });
        assert.ok(
            !value.exceptionDetails,
            value.exceptionDetails?.exception?.description ||
                "Browser evaluation failed",
        );
        return value.result.value;
    };
    const wait = async (expression) => {
        for (let i = 0; i < 150; i++) {
            if (await evaluate(expression)) return;
            await delay(80);
        }
        throw Error(
            "Browser state timed out: " +
                expression +
                " " +
                JSON.stringify(errors) +
                " " +
                (await evaluate(
                    'document.querySelector(".access-alert")?.textContent || document.querySelector("h1")?.textContent',
                )),
        );
    };
    const go = async (path) => {
        await command("Page.navigate", {
            url: path.startsWith("http") ? path : origin + path,
        });
        await wait('document.readyState === "complete"');
    };
    const fill = async (selector, value) =>
        evaluate(
            `(() => {const field=document.querySelector(${JSON.stringify(selector)}); if(!field) throw Error('Missing form field'); field.value=${JSON.stringify(value)}; field.dispatchEvent(new Event('input',{bubbles:true})); field.dispatchEvent(new Event('change',{bubbles:true}));})()`,
        );
    const app = 'window.Alpine?.$data(document.querySelector(".access-panel"))';
    const login = async (identity) => {
        await go("/login");
        await wait('!!document.querySelector("input[name=email]")');
        await fill("input[name=email]", identity.email);
        await fill("input[name=password]", identity.password);
        await evaluate(
            'document.querySelector("input[name=email]").form.requestSubmit()',
        );
        await wait(
            'location.pathname !== "/login" && document.readyState === "complete"',
        );
    };
    await command("Page.enable");
    await command("Page.bringToFront");
    await command("Emulation.setFocusEmulationEnabled", { enabled: true });
    await command("Runtime.enable");
    await command("Emulation.setDeviceMetricsOverride", {
        width: 1440,
        height: 1100,
        deviceScaleFactor: 1,
        mobile: false,
    });

    const pos = '(window.Alpine?.$data(document.querySelector(".pos")))';
    const api = async (path, method = "GET", body) =>
        evaluate(
            `${pos}.api(${JSON.stringify(path)},${JSON.stringify(method)},${body === undefined ? "undefined" : JSON.stringify(body)})`,
        );
    const enter = async (who) => {
        await login(who);
        await go("/cashier");
        await wait(
            `${pos}?.draftReady===true && !${pos}.busy && !${pos}.catalogLoading`,
        );
    };
    const logout = async () => {
        await go("/logout");
        await wait('!!document.querySelector("input[name=email]")');
    };
    await enter(fixture.p0.legacy);
    assert.equal(await evaluate(`${pos}.accountsEnabled`), false);
    await wait(`${pos}.posBackupAvailable`);
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
    await evaluate(`${pos}.catalog()`);
    const cards = [];
    for (let i = 0; i < 7; i++) {
        const data = (
            await api(
                "/context?" +
                    new URLSearchParams({
                        q: "P0-SYNTH-" + String(i + 1).padStart(3, "0"),
                        location_id: fixture.phase5.matriz,
                        client_type_id: await evaluate(
                            `${pos}.form.client_type_id`,
                        ),
                    }),
            )
        ).data;
        cards.push(
            data.products.data.find((p) => p.id === fixture.p0.products[i]),
        );
    }
    for (const card of cards)
        await evaluate(`${pos}.add(${JSON.stringify(card)},1)`);
    assert.equal(await evaluate(`${pos}.keepCart`), false);
    await evaluate(`${pos}.protectPosState()`);
    assert.equal(await evaluate(`${pos}.form.items.length`), 7);
    const id = await evaluate(`${pos}.draftUuid`),
        lineIds = await evaluate(`${pos}.form.items.map(l=>l.line_uuid)`);
    let start = Date.now();
    await go("/cashier");
    await wait(
        `${pos}.draftReady&&${pos}.posBackupAvailable&&${pos}.form.items.length===7`,
    );
    assert.equal(await evaluate(`${pos}.draftUuid`), id);
    assert.deepEqual(
        await evaluate(`${pos}.form.items.map(l=>l.line_uuid)`),
        lineIds,
    );
    const recoveryMs = Date.now() - start;
    // Enable ordinary server autosave, then fail its acknowledgment while edits continue.
    await evaluate(`${pos}.keepCart=true`);
    await evaluate(`${pos}.flushDraft(true)`);
    await evaluate(
        `window.__nativeFetch=window.fetch;window.__failDrafts=true;window.fetch=(...args)=>String(args[0]).includes('/drafts/')&&args[1]?.method==='PUT'&&window.__failDrafts?Promise.reject(TypeError('Synthetic offline')):window.__nativeFetch(...args);${pos}.form.items[0].count++`,
    );
    await evaluate(`${pos}.flushDraft(true).catch(()=>{})`);
    await evaluate(`${pos}.add(${JSON.stringify(cards[1])},1)`);
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        9,
    );
    assert.equal(await evaluate(`${pos}.draftSaving`), false);
    await evaluate(`${pos}.protectPosState()`);
    await go("/cashier");
    await wait(
        `${pos}.draftReady&&${pos}.posBackupAvailable&&${pos}.form.items.reduce((n,l)=>n+l.count,0)===9`,
    );
    await evaluate(`${pos}.flushDraft(true)`);
    // Lifecycle resume is exercised through browser events, not a physical iPad suspension.
    await evaluate(
        `window.dispatchEvent(new PageTransitionEvent('pagehide'));window.dispatchEvent(new PageTransitionEvent('pageshow'));document.dispatchEvent(new Event('visibilitychange'))`,
    );
    await delay(300);
    // Expired authorization must leave the page and the cart intact.
    await evaluate(
        `window.__nativeFetch=window.fetch;window.fetch=(...args)=>String(args[0]).includes('/session')?Promise.resolve(new Response('<html>login</html>',{status:401,headers:{'Content-Type':'text/html'}})):window.__nativeFetch(...args);`,
    );
    await evaluate(`${pos}.refreshPosSession().catch(()=>{})`);
    assert.equal(await evaluate("location.pathname"), "/cashier");
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        9,
    );
    assert.ok(await evaluate(`!!${pos}.posSessionError`));
    await evaluate(`window.fetch=window.__nativeFetch`);
    await evaluate(`${pos}.refreshPosSession()`);
    await command("Network.enable");
    await command("Network.emulateNetworkConditions", {
        offline: true,
        latency: 0,
        downloadThroughput: 0,
        uploadThroughput: 0,
    });
    await evaluate(`${pos}.add(${JSON.stringify(cards[2])},1)`);
    await evaluate(`${pos}.protectPosState()`);
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        10,
    );
    await command("Network.emulateNetworkConditions", {
        offline: false,
        latency: 0,
        downloadThroughput: -1,
        uploadThroughput: -1,
    });
    await evaluate(`${pos}.flushDraft(true)`);
    assert.deepEqual(errors, []);
    const report = {
        mode: "legacy",
        localRecoveryWithoutServerRetention: true,
        recoveryMs,
        failedAutosaveContinued: true,
        sessionExpiredPreserves: true,
        lifecycleEvents: true,
        physicalSafariSuspension: false,
        offline: true,
        units: 10,
        duplicates: 0,
        lost: 0,
        errors,
    };
    await writeFile(
        join(output, "legacy.json"),
        JSON.stringify(report, null, 2),
    );
    console.log(JSON.stringify(report));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
