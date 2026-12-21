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
    await wait(
        `${pos}.accountsEnabled && !${pos}.accountLoading && !${pos}.accountCreating`,
    );
    const cart = await evaluate(
        `${pos}.accountRows.filter(r=>r.items>0).map(r=>({uuid:r.uuid}))[0]`,
    );
    assert.ok(cart);
    await evaluate(`${pos}.selectAccount('${cart.uuid}')`);
    assert.equal(await evaluate(`${pos}.activeAccountUuid`), cart.uuid);
    assert.ok(await evaluate(`${pos}.form.items.length>0`));
    const tokens = (
        await api("/accounts/tokens", "POST", {
            request_id: crypto.randomUUID(),
            location_id: fixture.phase5.matriz,
            from: 1,
            to: 5,
        })
    ).data.data;
    const uuid = await evaluate(`${pos}.activeAccountUuid`),
        before = await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`);
    const code = "PSR-POS-TOKEN:" + tokens[0].code;
    const scan = await evaluate(
        `${pos}.resolveScannerCode(${JSON.stringify(code)},undefined,'qr')`,
    );
    assert.equal(scan.identity.kind, "pos_account_token");
    assert.equal(scan.cart_eligible, false);
    await evaluate(`${pos}.assignAccountToken(false)`);
    assert.equal(await evaluate(`${pos}.accountMeta.token.number`), 1);
    await evaluate(`${pos}.newAccount()`);
    assert.notEqual(await evaluate(`${pos}.activeAccountUuid`), uuid);
    await evaluate(
        `${pos}.resolveScannerCode(${JSON.stringify(code)},undefined,'qr')`,
    );
    assert.equal(await evaluate(`${pos}.activeAccountUuid`), uuid);
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        before,
    );
    await evaluate(`${pos}.accountTokenReason='Reutilización revisada'`);
    await evaluate(`${pos}.releaseAccountToken()`);
    assert.equal(await evaluate(`${pos}.accountMeta.token`), null);
    const pdf = await evaluate(
        `(async()=>{const r=await fetch(${pos}.base+'/accounts/tokens/pdf?location_id='+${fixture.phase5.matriz}+'&from=1&to=5',{credentials:'same-origin'});if(!r.ok)throw Error('PDF failed');return btoa(Array.from(new Uint8Array(await r.arrayBuffer()),c=>String.fromCharCode(c)).join(''));})()`,
    );
    await writeFile(join(output, "fichas.pdf"), Buffer.from(pdf, "base64"));
    await writeFile(
        join(output, "fichas-esperadas.json"),
        JSON.stringify(tokens.map((t) => "PSR-POS-TOKEN:" + t.code)),
    );
    assert.deepEqual(errors, []);
    console.log(
        JSON.stringify({
            tokens: 5,
            namespace: true,
            reusable: true,
            unchangedProducts: true,
            pdf: true,
            errors,
        }),
    );
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
