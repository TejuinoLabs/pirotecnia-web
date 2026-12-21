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
    errors = [],
    warnings = [];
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
    socket.addEventListener("message", async (event) => {
        const message = JSON.parse(event.data);
        if (
            message.method === "Runtime.consoleAPICalled" &&
            message.params.type === "warning"
        ) {
            const line = [];
            for (const arg of message.params.args) {
                if (arg.objectId) {
                    try {
                        line.push(
                            (
                                await command("Runtime.callFunctionOn", {
                                    objectId: arg.objectId,
                                    functionDeclaration:
                                        "function(){return this.outerHTML||String(this)}",
                                    returnByValue: true,
                                })
                            ).result.value,
                        );
                    } catch {}
                } else line.push(arg.value || arg.description);
            }
            warnings.push(line);
        }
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
    await enter(fixture.users.brotherA);
    await wait(
        `${pos}.accountsEnabled && !${pos}.accountLoading && !${pos}.accountCreating && ${pos}.posBackupAvailable`,
    );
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
    await evaluate(
        `window.__warnings=[];const originalWarn=console.warn;console.warn=(...args)=>{window.__warnings.push(args.map(a=>a instanceof Element?a.outerHTML:String(a)));originalWarn(...args);};`,
    );
    const ids = [];
    for (let i = 0; i < 10; i++) {
        await evaluate(`${pos}.newAccount()`);
        ids.push(await evaluate(`${pos}.activeAccountUuid`));
    }
    await evaluate(
        `window.__nativeFetch=window.fetch;window.__requests=[];window.__faults=3;window.fetch=async(...args)=>{const start=performance.now(),url=String(args[0]),method=args[1]?.method||'GET';if(method==='PUT'&&url.includes('/accounts/')&&window.__faults-->0){window.__requests.push({at:Date.now(),path:url.split('?')[0],method,status:0,ms:0});throw TypeError('Synthetic intermittent network');}await new Promise(r=>setTimeout(r,Math.floor(Math.random()*60)));const response=await window.__nativeFetch(...args);window.__requests.push({at:Date.now(),path:url.split('?')[0],method,status:response.status,ms:performance.now()-start});return response;};`,
    );
    const start = Date.now(),
        expected = new Map(ids.map((id) => [id, 0])),
        saves = [];
    await command("Performance.enable");
    await command("HeapProfiler.collectGarbage");
    const memoryBefore = (await command("Performance.getMetrics")).metrics.find(
        (m) => m.name === "JSHeapUsedSize",
    ).value;
    for (let round = 0; round < 10; round++)
        for (let i = 0; i < 10; i++) {
            const id = ids[i];
            await evaluate(`${pos}.selectAccount('${id}')`);
            await evaluate(`${pos}.add(${JSON.stringify(cards[round % 7])},1)`);
            expected.set(id, expected.get(id) + 1);
            if (round === 2 && i === 0) {
                await evaluate(
                    `${pos}.editPresentation(${pos}.form.items.find(l=>l.product_id===${fixture.p0.products[0]}))`,
                );
                await evaluate(
                    `${pos}.presentationChoice=String(${pos}.presentationRows.find(o=>o.product_id===${fixture.p0.alternate_product}).presentation_id);${pos}.presentationQuantity=${pos}.presentationLine.count;${pos}.applyPresentation()`,
                );
                assert.ok(
                    await evaluate(
                        `${pos}.form.items.some(l=>l.product_id===${fixture.p0.alternate_product})`,
                    ),
                );
            }
            if (round % 3 === 0) {
                await evaluate(`${pos}.form.items[0].count++`);
                expected.set(id, expected.get(id) + 1);
            }
            if (round % 2 === 0 && i % 3 === 0)
                await api(
                    "/context?" +
                        new URLSearchParams({
                            q: "P0-SYNTH",
                            location_id: fixture.phase5.matriz,
                        }),
                );
            if (i % 2 === 0) {
                const then = Date.now();
                await evaluate(`${pos}.flushDraft(true).catch(()=>{})`);
                saves.push(Date.now() - then);
            }
        }
    await evaluate("window.__faults=0");
    for (const id of ids) {
        await evaluate(`${pos}.selectAccount('${id}')`);
        await evaluate(`${pos}.flushDraft(true)`);
        assert.equal(
            await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
            expected.get(id),
        );
        const server = (await api("/accounts/" + id)).data;
        assert.equal(
            server.items.reduce((n, l) => n + Number(l.quantity), 0),
            expected.get(id),
        );
        assert.equal(
            new Set(server.items.map((l) => l.product_id + ":" + l.price_tier))
                .size,
            server.items.length,
        );
    }
    const requests = await evaluate("window.__requests");
    const recoveryStart = Date.now(),
        selected = ids[9];
    await go("/cashier");
    await wait(
        `${pos}.draftReady&&!${pos}.accountLoading&&${pos}.posBackupAvailable`,
    );
    assert.equal(await evaluate(`${pos}.activeAccountUuid`), selected);
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        expected.get(selected),
    );
    const recoveryMs = Date.now() - recoveryStart;
    await command("HeapProfiler.collectGarbage");
    const memoryAfter = (await command("Performance.getMetrics")).metrics.find(
        (m) => m.name === "JSHeapUsedSize",
    ).value;
    for (const [width, height] of [
        [320, 568],
        [390, 844],
        [768, 1024],
        [1024, 768],
        [1366, 768],
    ]) {
        await command("Emulation.setDeviceMetricsOverride", {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
        await evaluate(`${pos}.switchPosPane('cart')`);
        await delay(100);
        const dimensions = await evaluate(
            `({width:document.documentElement.scrollWidth,viewport:innerWidth,list:document.querySelector('.cart-scroll').clientHeight})`,
        );
        assert.ok(dimensions.width <= width + 2);
        assert.ok(dimensions.list >= 80, JSON.stringify(dimensions));
        await writeFile(
            join(output, "p0-" + width + ".png"),
            Buffer.from(
                (
                    await command("Page.captureScreenshot", {
                        format: "png",
                        captureBeyondViewport: false,
                    })
                ).data,
                "base64",
            ),
        );
        results.push({ width, height, ...dimensions });
    }
    await writeFile(
        join(output, "stress-debug.json"),
        JSON.stringify({ errors, warnings }, null, 2),
    );
    await evaluate(`${pos}.inspectPosRecovery()`);
    await evaluate(`${pos}.closeDialog('posRecoveryDialog')`);
    assert.deepEqual(errors, []);
    const report = {
        accounts: 10,
        additions: 100,
        quantityEdits: 40,
        presentationChanges: 1,
        expectedUnits: 140,
        lost: 0,
        duplicates: 0,
        intermittentFailures: 3,
        elapsedMs: Date.now() - start,
        requests: requests.length,
        requestsByOperation: Object.fromEntries(
            [
                ...new Set(
                    requests.map(
                        (r) =>
                            r.method +
                            " " +
                            r.path.replace(
                                /[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}/g,
                                "{uuid}",
                            ),
                    ),
                ),
            ].map((key) => [
                key,
                requests.filter(
                    (r) =>
                        r.method +
                            " " +
                            r.path.replace(
                                /[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}/g,
                                "{uuid}",
                            ) ===
                        key,
                ).length,
            ]),
        ),
        requestsPerMinute:
            (requests.length * 60000) /
            Math.max(1, requests.at(-1).at - requests[0].at),
        httpFailures: requests.filter((r) => r.status === 0 || r.status >= 400)
            .length,
        saveMs: {
            min: Math.min(...saves),
            max: Math.max(...saves),
            mean: saves.reduce((a, b) => a + b, 0) / saves.length,
        },
        recoveryMs,
        heapBytes: { before: memoryBefore, after: memoryAfter },
        layouts: results,
        errors,
    };
    await writeFile(
        join(output, "estres.json"),
        JSON.stringify(report, null, 2),
    );
    console.log(JSON.stringify(report));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
