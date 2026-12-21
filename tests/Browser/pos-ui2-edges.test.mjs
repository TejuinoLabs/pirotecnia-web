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
const phase = "ui2-edges";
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
    for (const [width, height, preset] of [
        [1024, 768, "standard"],
        [390, 844, "standard"],
        [1024, 768, "accessible"],
        [1024, 768, "compact"],
    ]) {
        await command("Emulation.setDeviceMetricsOverride", {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
        await evaluate(
            `${pos}.setPreset('${preset === "compact" ? "standard" : preset}');${preset === "compact" ? `${pos}.prefs.enabled=true;${pos}.prefs.density='compact';${pos}.preference();` : ""}${pos}.switchPosPane('catalog');${pos}.visibleProducts=[1,2,3,5].map((count,i)=>({...${JSON.stringify(card)},id:800000+i,name:'Nombre extenso de artículo sintético para revisar precios completos y presentaciones '+count,image_url:null,price_options:Array.from({length:count},(_,j)=>({...${JSON.stringify(card.price_options[0])},key:'visual-'+j,presentation_id:800000+j,unit_price:j%2?'12345.67':'123456.78',presentation_name:'c/'+(j+1),tracks_inventory:false}))}));`,
        );
        await delay(160);
        const measured = await evaluate(
            `(()=>{const cards=[...document.querySelectorAll('.product')];return{width:innerWidth,preset:'${preset}',buttons:cards.map(c=>c.querySelectorAll('.presentation>.presentation-choice').length),overflow:document.documentElement.scrollWidth>innerWidth+1,prices:cards.flatMap(c=>[...c.querySelectorAll('.presentation>.presentation-choice strong')].map(e=>({text:e.textContent,width:e.clientWidth,scroll:e.scrollWidth,height:e.getBoundingClientRect().height,line:parseFloat(getComputedStyle(e).lineHeight)})))};})()`,
        );
        assert.deepEqual(measured.buttons, [1, 2, 3, 4]);
        assert.equal(measured.overflow, false);
        for (const money of measured.prices) {
            assert.ok(money.scroll <= money.width + 1, JSON.stringify(money));
            assert.ok(money.height <= money.line + 2, JSON.stringify(money));
        }
        await evaluate(
            `document.querySelectorAll('.product')[3].querySelector('.presentation-more>summary').click()`,
        );
        assert.equal(
            await evaluate(
                `document.querySelectorAll('.product')[3].querySelectorAll('.presentation-overflow button').length`,
            ),
            5,
        );
        await evaluate(
            `document.querySelectorAll('.product')[3].querySelector('.presentation-overflow button:last-child').click()`,
        );
        await delay(60);
        assert.equal(
            await evaluate(
                `${pos}.selectedAdditional(${pos}.visibleProducts[3])`,
            ),
            true,
        );
        assert.equal(
            await evaluate(
                `document.activeElement===document.querySelectorAll('.product')[3].querySelector('.presentation-more>summary')`,
            ),
            true,
        );
        await writeFile(
            join(output, `${width}-${preset}.png`),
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
        results.push(measured);
    }
    await evaluate(`document.querySelector('.stock-untracked').click()`);
    await wait(`${pos}.$refs.productInfoDialog.open`);
    assert.match(
        await evaluate(`${pos}.$refs.productInfoDialog.textContent`),
        /Sin seguimiento de inventario/,
    );
    await evaluate(`${pos}.closeDialog('productInfoDialog')`);
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "edges.json"),
        JSON.stringify({ results, inventoryContext: true, errors }, null, 2),
    );
    console.log(JSON.stringify({ results, inventoryContext: true, errors }));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
