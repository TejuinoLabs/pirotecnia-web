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
const phase = "ui2-performance";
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
                }, 90000);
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
    await evaluate(
        `window.__visualSaved={queue:${pos}.queueDraftSave,protect:${pos}.protectPosState,form:${pos}.form};${pos}.queueDraftSave=()=>{};${pos}.protectPosState=async()=>true;${pos}.form={...${pos}.form,items:Array.from({length:50},(_,i)=>({...${JSON.stringify(card)},product_id:100000+i,id:100000+i,line_uuid:'visual-'+i,price_tier:'unit',unit_price:'3.00',count:1}))};`,
    );
    for (const size of [100, 500, 1000]) {
        const result = await evaluate(
            `(async()=>{const p=${pos},start=performance.now(),before=performance.memory?.usedJSHeapSize;p.visibleProducts=Array.from({length:${size}},(_,i)=>{const id=100000+i*3;return {...${JSON.stringify(card)},id,product_id:id,name:'Producto sintético '+i,price_options:${JSON.stringify(card.price_options)}.map((o,j)=>({...o,key:'synthetic-'+j,product_id:id+j,presentation_id:id+j})),image_url:null};});await p.$nextTick();await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));return {products:${size},lines:p.form.items.length,accounts:p.accountRows.length,renderMs:performance.now()-start,heapDeltaBytes:performance.memory?performance.memory.usedJSHeapSize-before:null,nodes:document.querySelectorAll('.product').length};})()`,
        );
        assert.equal(result.nodes, size);
        assert.equal(result.lines, 50);
        results.push(result);
    }
    await evaluate(
        `${pos}.form=window.__visualSaved.form;${pos}.visibleProducts=[];`,
    );
    await delay(100);
    await evaluate(
        `${pos}.queueDraftSave=window.__visualSaved.queue;${pos}.protectPosState=window.__visualSaved.protect;`,
    );
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "render.json"),
        JSON.stringify(
            {
                scope: "Actual DOM only, synthetic visual data; persistence disabled only inside test page",
                results,
                errors,
            },
            null,
            2,
        ),
    );
    console.log(JSON.stringify({ results, errors }));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
