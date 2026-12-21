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
const phase = "ui2";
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
        `${pos}.accountsEnabled&&!${pos}.accountLoading&&!${pos}.accountCreating&&${pos}.posBackupAvailable`,
    );
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
    await evaluate(`${pos}.catalog()`);
    while ((await evaluate(`${pos}.accountRows.length`)) < 20)
        await evaluate(`${pos}.newAccount()`);
    await evaluate(`${pos}.newAccount()`);
    await evaluate(`${pos}.catalog()`);
    const cards = [];
    for (let i = 0; i < 20; i++) {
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
        const card = data.products.data.find(
            (p) => p.id === fixture.p0.products[i],
        );
        assert.ok(card);
        cards.push(card);
    }
    // Visual scenarios are synthetic and isolated; the production component and its actions are real.
    await evaluate(
        `${pos}.visibleProducts=${JSON.stringify(cards)};${pos}.visibleProducts[3].image_url='data:image/svg+xml,'+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" rx="12" fill="#334c78"/><path d="M32 8L38 25L56 32L38 39L32 56L25 39L8 32L25 25Z" fill="#ffbad9"/></svg>')`,
    );
    for (const card of cards)
        await evaluate(`${pos}.add(${JSON.stringify(card)},1)`);
    await evaluate(`${pos}.flushDraft(true)`);
    await delay(200);
    const measure = () =>
        evaluate(
            `(()=>{const rect=s=>document.querySelector(s)?.getBoundingClientRect(),shown=e=>!!e&&e.getBoundingClientRect().height>0&&getComputedStyle(e).display!=='none',box=s=>{const r=rect(s);return r?{x:r.x,y:r.y,width:r.width,height:r.height,bottom:r.bottom,right:r.right}:null},full=(selector,container)=>{const r=rect(container);return !r?0:[...document.querySelectorAll(selector)].filter(e=>{const b=e.getBoundingClientRect();return b.height>0&&b.top>=r.top-1&&b.bottom<=r.bottom+1}).length;},money=document.querySelector('.checkout [data-pos-total]'),compact=document.querySelector('.checkout-summary strong'),total=shown(money)?money:compact;return{width:innerWidth,height:innerHeight,header:box('.pos-header'),accounts:box('.pos-accounts'),catalog:box('.catalog-scroll'),cart:box('.cart-scroll'),charge:box('.charge'),total:total?{top:total.getBoundingClientRect().top,bottom:total.getBoundingClientRect().bottom}:null,productsVisible:full('.product','.catalog-scroll'),linesVisible:full('.cart-lines>.line','.cart-scroll'),horizontalOverflow:document.documentElement.scrollWidth>innerWidth+1,prices:[...document.querySelectorAll('.presentation-choice strong')].map(e=>({text:e.textContent,width:e.getBoundingClientRect().width,scroll:e.scrollWidth,height:e.getBoundingClientRect().height,line:parseFloat(getComputedStyle(e).lineHeight)}))};})()`,
        );
    for (const [width, height] of [
        [1920, 1080],
        [1440, 900],
        [810, 1080],
        [834, 1194],
        [1366, 768],
        [1024, 768],
        [1080, 810],
        [1180, 820],
        [1194, 834],
        [1366, 1024],
        [768, 1024],
        [360, 800],
        [390, 844],
        [430, 932],
    ]) {
        await command("Emulation.setDeviceMetricsOverride", {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
        await delay(180);
        await evaluate(`${pos}.switchPosPane('catalog')`);
        await delay(60);
        const catalog = await measure();
        await writeFile(
            join(output, `${width}x${height}-catalog.png`),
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
        await evaluate(`${pos}.switchPosPane('cart')`);
        await delay(60);
        const cart = await measure();
        await writeFile(
            join(output, `${width}x${height}-cart.png`),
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
        if (phase === "ui2") {
            assert.equal(catalog.horizontalOverflow, false);
            assert.equal(cart.horizontalOverflow, false);
            assert.ok(cart.charge.bottom <= height + 1);
            assert.ok(
                cart.total.bottom <= cart.charge.y + 1,
                "Total covered by charge",
            );
            assert.ok(cart.cart.height >= 80);
            for (const p of catalog.prices.filter((p) => p.width > 0)) {
                assert.ok(p.height <= p.line + 2, "Money wrapped " + p.text);
                assert.ok(p.scroll <= p.width + 1, "Money clipped " + p.text);
            }
        }
        results.push({ width, height, catalog, cart });
    }
    await writeFile(
        join(output, "medidas.json"),
        JSON.stringify(results, null, 2),
    );
    assert.deepEqual(errors, []);
    console.log(
        JSON.stringify({
            phase,
            resolutions: results.length,
            errors,
            reference: results
                .filter((r) => [1920, 1366, 1024, 390].includes(r.width))
                .map((r) => ({
                    width: r.width,
                    height: r.height,
                    products: r.catalog.productsVisible,
                    lines: r.cart.linesVisible,
                    header: r.catalog.header.height,
                    accounts: r.catalog.accounts.height,
                })),
        }),
    );
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
