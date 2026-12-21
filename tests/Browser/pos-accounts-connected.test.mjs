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
const output = "/private/tmp/psr-accounts-ui";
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
    await enter(fixture.users.brotherA);
    await wait(
        `${pos}.accountsEnabled && !!${pos}.activeAccountUuid && !${pos}.accountCreating`,
    );
    const baseUuid = await evaluate(`${pos}.activeAccountUuid`);
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
    const catalog = (
        await api("/context?q=HYBRID-TEST&location_id=" + fixture.phase5.matriz)
    ).data.products.data;
    const product = catalog.find((p) => p.id === fixture.hybrid.product);
    assert.ok(product);
    for (let i = 0; i < 4; i++) {
        if (i) await evaluate(`${pos}.newAccount()`);
        await wait(`!${pos}.accountCreating && !${pos}.accountLoading`);
        await evaluate(`${pos}.add(${JSON.stringify(product)},${i + 1})`);
        await evaluate(`${pos}.flushDraft(true)`);
    }
    assert.equal(
        await evaluate(`${pos}.accountRows.length`),
        4,
        await evaluate(`${pos}.accountError+' '+${pos}.draftError`),
    );
    const ids = await evaluate(`${pos}.accountRows.map(r=>r.uuid)`);
    const quantities = [];
    for (const id of ids) {
        await evaluate(`${pos}.selectAccount('${id}')`);
        quantities.push(await evaluate(`${pos}.form.items[0]?.count`));
    }
    assert.deepEqual(quantities.sort(), [1, 2, 3, 4]);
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
        await command("Page.captureScreenshot", {
            format: "png",
            captureBeyondViewport: false,
        });
        assert.ok(
            await evaluate(
                "document.documentElement.scrollWidth<=innerWidth+2",
            ),
        );
        await evaluate(`${pos}.switchPosPane('cart')`);
        await delay(50);
        const listHeight = await evaluate(
            'document.querySelector(".cart-scroll").clientHeight',
        );
        assert.ok(listHeight > 0, `${width}: collapsed list`);
        await writeFile(
            join(output, `cuentas-${width}.png`),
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
        results.push({ width, height, listHeight });
    }
    const selected = await evaluate(`${pos}.activeAccountUuid`);
    await go("/cashier");
    await wait(
        `${pos}.draftReady && !${pos}.busy && !!${pos}.activeAccountUuid`,
    );
    assert.equal(await evaluate(`${pos}.activeAccountUuid`), selected);
    assert.equal(await evaluate(`${pos}.accountRows.length`), 4);
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "resultado.json"),
        JSON.stringify(results, null, 2),
    );
    console.log(
        JSON.stringify({
            phase: 1,
            accounts: 4,
            recovery: true,
            errors,
            measurements: results,
        }),
    );
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
