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
    await enter(fixture.users.brotherB);
    await wait(
        `${pos}.accountsEnabled && !${pos}.accountLoading && !${pos}.accountCreating && ${pos}.posBackupAvailable`,
    );
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
    await evaluate(`${pos}.catalog()`);
    const cards = [];
    for (let i = 0; i < 40; i++) {
        const sku = "P0-SYNTH-" + String(i + 1).padStart(3, "0");
        const data = (
            await api(
                "/context?" +
                    new URLSearchParams({
                        q: sku,
                        location_id: fixture.phase5.matriz,
                        client_type_id: await evaluate(
                            `${pos}.form.client_type_id`,
                        ),
                    }),
            )
        ).data;
        const card = data.products.data.find(
            (p) => p.id === fixture.p0.products[i],
        );
        assert.ok(card, sku);
        cards.push(card);
    }
    for (const card of cards.slice(0, 7))
        await evaluate(`${pos}.add(${JSON.stringify(card)},1)`);
    assert.equal(await evaluate(`${pos}.form.items.length`), 7);
    assert.equal(await evaluate(`Number(${pos}.total)`), 134400);
    const original = await evaluate(`${pos}.form.items.map(l=>l.line_uuid)`);
    await evaluate(
        `window.__nativeFetch=window.fetch;window.__priceFault=null;window.__httpMetrics=[];window.fetch=async(...args)=>{const start=performance.now(),url=String(args[0]),options=args[1]||{},fault=window.__priceFault;let response;if(url.endsWith('/prices')&&options.method==='POST'&&fault){window.__priceFault=null;if(fault.mode==='network')throw TypeError('Synthetic network loss');if(fault.mode==='lost'){response=await window.__nativeFetch(...args);await response.text();throw TypeError('Synthetic lost acknowledgement');}if(fault.delay)await new Promise(r=>setTimeout(r,fault.delay));if(fault.status)response=new Response(fault.html?'<html>synthetic gateway failure</html>':JSON.stringify({message:'Error sintético'}),{status:fault.status,headers:{'Content-Type':fault.html?'text/html':'application/json','Retry-After':'1'}});}response??=await window.__nativeFetch(...args);window.__httpMetrics.push({path:url.split('?')[0],method:options.method||'GET',status:response.status,ms:performance.now()-start});return response;};`,
    );
    let index = 7;
    const scenarios = [];
    for (const status of [419, 500, 502, 503, 504, 429, 422, 409]) {
        const card = cards[index++];
        await evaluate(`${pos}.add(${JSON.stringify(card)},5)`);
        await wait(`!!${pos}.priceDraft`);
        await evaluate(
            `${pos}.priceInput='10.00';window.__priceFault={status:${status},html:${[419, 502, 503, 504].includes(status)}}`,
        );
        const before = await evaluate(`${pos}.form.items.length`);
        await evaluate(`${pos}.confirmPrice(true)`);
        if (await evaluate(`!!${pos}.priceDraft`))
            await evaluate(`${pos}.confirmPrice(false)`);
        assert.equal(
            await evaluate(`${pos}.form.items.length`),
            before + 1,
            status + " cannot add exactly once",
        );
        assert.equal(await evaluate(`${pos}.priceSaving`), false);
        const present = await evaluate(`${pos}.form.items.map(l=>l.line_uuid)`);
        for (const id of original) assert.ok(present.includes(id));
        scenarios.push({ status, preserved: true, continued: true });
    }
    const lateCard = cards[index++],
        accountA = await evaluate(`${pos}.activeAccountUuid`);
    await evaluate(
        `${pos}.add(${JSON.stringify(lateCard)},5);${pos}.priceInput='10.00';window.__priceFault={delay:15000};window.__lateSave=${pos}.confirmPrice(true);`,
    );
    await evaluate(`${pos}.cancelPrice()`);
    await evaluate(`${pos}.newAccount()`);
    const accountB = await evaluate(`${pos}.activeAccountUuid`);
    assert.notEqual(accountA, accountB);
    await evaluate(`${pos}.add(${JSON.stringify(cards[0])},1)`);
    const bCount = await evaluate(`${pos}.form.items.length`);
    await evaluate("window.__lateSave");
    assert.equal(await evaluate(`${pos}.activeAccountUuid`), accountB);
    assert.equal(await evaluate(`${pos}.form.items.length`), bCount);
    assert.equal(await evaluate(`${pos}.priceSaving`), false);
    scenarios.push({ late15000ms: true, accountIsolation: true });
    // Lost acknowledgement after a real commit: the retry must recover the original request.
    const lostCard = cards[index++];
    await evaluate(
        `${pos}.add(${JSON.stringify(lostCard)},5);${pos}.priceInput='10.00';window.__priceFault={mode:'lost'}`,
    );
    await evaluate(`${pos}.confirmPrice(true)`);
    const requestId = await evaluate(`${pos}.priceDraft.request.request_id`);
    await evaluate(`${pos}.retryCatalogPrice(true)`);
    assert.equal(
        await evaluate(
            `${pos}.priceReviews.find(d=>d.request?.request_id==='${requestId}').state`,
        ),
        "CONFIRMED",
    );
    assert.equal(
        await evaluate(
            `${pos}.form.items.filter(l=>l.product_id===${fixture.p0.products[index - 1]}).length`,
        ),
        1,
    );
    scenarios.push({ lostAcknowledgement: true, idempotent: true });
    // A failure of the storage write is visible; it never clears the loaded cart.
    const length = await evaluate(`${pos}.form.items.length`);
    await evaluate(
        `window.__idbPut=IDBObjectStore.prototype.put;IDBObjectStore.prototype.put=function(){throw new DOMException('Synthetic quota','QuotaExceededError')};${pos}.form.items[0].count++;`,
    );
    await evaluate(`${pos}.protectPosState()`);
    assert.equal(await evaluate(`${pos}.posBackupAvailable`), false);
    assert.equal(await evaluate(`${pos}.form.items.length`), length);
    await evaluate(`IDBObjectStore.prototype.put=window.__idbPut`);
    await evaluate(`${pos}.protectPosState()`);
    assert.equal(await evaluate(`${pos}.posBackupAvailable`), true);
    scenarios.push({ storageFailure: true, cartPreserved: true });
    await evaluate(`${pos}.flushDraft(true)`);
    const selected = await evaluate(`${pos}.activeAccountUuid`),
        units = await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`);
    await go("/cashier");
    await wait(
        `${pos}.draftReady&&!${pos}.busy&&!${pos}.accountLoading&&${pos}.posBackupAvailable`,
    );
    assert.equal(await evaluate(`${pos}.activeAccountUuid`), selected);
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        units,
    );
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "reproduccion.json"),
        JSON.stringify({ scenarios, reload: true, errors }, null, 2),
    );
    console.log(
        JSON.stringify({
            scenarios: scenarios.length,
            originalSevenLines: true,
            lateResponse: true,
            reload: true,
            errors,
        }),
    );
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
