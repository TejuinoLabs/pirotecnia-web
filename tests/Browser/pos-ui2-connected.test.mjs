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
const phase = "ui2-functional";
const output = "/private/tmp/psr-pos-ux-" + phase;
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
                }, 45000);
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
        `${pos}.accountsEnabled&&!${pos}.accountLoading&&!${pos}.accountCreating&&${pos}.posBackupAvailable`,
    );

    await evaluate(`${pos}.newAccount()`);
    const data = (
        await api(
            "/context?" +
                new URLSearchParams({
                    q: "UI2-BASE",
                    location_id: fixture.phase5.matriz,
                    client_type_id: await evaluate(
                        `${pos}.form.client_type_id`,
                    ),
                }),
        )
    ).data;
    const card = data.products.data.find((p) => p.id === fixture.ui2.root);
    assert.ok(card);
    await evaluate(`${pos}.visibleProducts=[${JSON.stringify(card)}]`);
    assert.equal(
        await evaluate(
            `${pos}.presentationOptions(${pos}.visibleProducts[0]).length`,
        ),
        3,
    );
    const options = await evaluate(
        `JSON.parse(JSON.stringify(${pos}.presentationOptions(${pos}.visibleProducts[0])))`,
    );
    for (const [i, qty] of [5, 2, 1].entries()) {
        const option = options.find(
            (o) => Number(fixture.ui2.units[o.product_id]) === [1, 10, 100][i],
        );
        assert.ok(option);
        const key = await evaluate(
            `${pos}.presentationKey(${pos}.visibleProducts[0],${JSON.stringify(option)})`,
        );
        await evaluate(
            `${pos}.chooseVisiblePresentation(${pos}.visibleProducts[0],${JSON.stringify(key)},{currentTarget:{closest:()=>null}})`,
        );
        await evaluate(
            `(()=>{for(let i=0;i<${qty};i++)${pos}.increaseCatalogQuantity(${pos}.visibleProducts[0]);})()`,
        );
        await delay(100);
    }
    await evaluate(`${pos}.flushDraft(true)`);
    await delay(600);
    const check = await evaluate(
        `(()=>{const p=${pos},c=p.visibleProducts[0];return {counts:p.presentationOptions(c).map(o=>({stock:o.product_id,count:p.presentationQuantity(c,o)})),items:p.form.items.map(l=>({id:l.product_id,count:l.count,price:l.unit_price})),selected:p.catalogHasProduct(c),sync:JSON.parse(JSON.stringify(p.visualSync())),uuid:p.activeAccountUuid};})()`,
    );
    for (const o of check.counts)
        assert.equal(
            o.count,
            { 1: 5, 10: 2, 100: 1 }[fixture.ui2.units[o.stock]],
        );
    assert.equal(check.selected, true);
    assert.equal(check.items.length, 3);
    assert.equal(
        check.items.reduce((s, l) => s + Number(l.count) * Number(l.price), 0),
        265,
    );
    assert.equal(check.sync.key, "saved", JSON.stringify(check));
    await evaluate(`${pos}.newAccount()`);
    await delay(600);
    assert.equal(
        await evaluate(`${pos}.catalogHasProduct(${JSON.stringify(card)})`),
        false,
    );
    await evaluate(`${pos}.selectAccount(${JSON.stringify(check.uuid)})`);
    await delay(600);
    assert.equal(
        await evaluate(`${pos}.catalogHasProduct(${JSON.stringify(card)})`),
        true,
    );
    await evaluate(`${pos}.visibleProducts=[${JSON.stringify(card)}]`);
    // Delay an actual server response: timestamps affect only the existing status display.
    await evaluate(
        `window.__nativeFetch=window.fetch;window.__delaySave=true;window.fetch=async(...args)=>{const r=await window.__nativeFetch(...args);if(window.__delaySave&&String(args[0]).includes('/accounts/')&&args[1]?.method==='PUT'){window.__delaySave=false;await new Promise(resolve=>setTimeout(resolve,17000));}return r;};${pos}.form.items[0].notes='Prueba UI2 de guardado lento';void ${pos}.flushDraft(true);`,
    );
    await delay(1100);
    const saving = await evaluate(`${pos}.visualSync().label`);
    assert.equal(saving, "Guardando…");
    await delay(5100);
    const slow = await evaluate(`${pos}.visualSync().label`);
    assert.equal(slow, "El guardado está tardando");
    await delay(9500);
    const waiting = await evaluate(`${pos}.visualSync().label`);
    assert.equal(waiting, "Esperando confirmación");
    await wait(`${pos}.visualSync().key==='saved'`);
    await evaluate("window.fetch=window.__nativeFetch");
    results.push({ check, saving, slow, waiting });
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "functional.json"),
        JSON.stringify({ results, errors }, null, 2),
    );
    console.log(JSON.stringify({ results, errors }));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
