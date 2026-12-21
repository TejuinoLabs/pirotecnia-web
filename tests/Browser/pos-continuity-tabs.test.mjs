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
    await enter(fixture.users.brotherA);
    await wait(
        `${pos}.accountsEnabled&&!${pos}.accountLoading&&!${pos}.accountCreating&&!${pos}.busy&&!${pos}.catalogLoading&&${pos}.posBackupAvailable`,
    );
    await evaluate(`${pos}.newAccount()`);
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
    await evaluate(`${pos}.catalog()`);
    const card = (
        await api(
            "/context?" +
                new URLSearchParams({
                    q: "P0-SYNTH-001",
                    location_id: fixture.phase5.matriz,
                    client_type_id: await evaluate(
                        `${pos}.form.client_type_id`,
                    ),
                }),
        )
    ).data.products.data.find((p) => p.id === fixture.p0.products[0]);
    await evaluate(`${pos}.add(${JSON.stringify(card)},1)`);
    await evaluate(`${pos}.flushDraft(true)`);
    assert.equal(
        await evaluate(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
        1,
    );
    const uuid = await evaluate(`${pos}.activeAccountUuid`),
        firstPage = await evaluate(`${pos}.posPageId`);
    const target = (
        await command("Target.createTarget", { url: origin + "/cashier" })
    ).targetId;
    const tabs = await (
            await fetch(`http://127.0.0.1:${port}/json/list`)
        ).json(),
        second = new WebSocket(
            tabs.find((t) => t.id === target).webSocketDebuggerUrl,
        );
    await new Promise((yes, no) => {
        second.addEventListener("open", yes, { once: true });
        second.addEventListener("error", no, { once: true });
    });
    let serial = 0;
    const waiting = new Map();
    second.addEventListener("message", (e) => {
        const m = JSON.parse(e.data),
            item = waiting.get(m.id);
        if (!item) return;
        clearTimeout(item.timer);
        waiting.delete(m.id);
        m.error ? item.no(Error(m.error.message)) : item.yes(m.result);
    });
    const secondCommand = (method, params = {}) =>
        new Promise((yes, no) => {
            const id = ++serial,
                timer = setTimeout(
                    () => no(Error("Second tab timeout")),
                    20000,
                );
            waiting.set(id, { yes, no, timer });
            second.send(JSON.stringify({ id, method, params }));
        });
    const evalSecond = async (expression) => {
        const result = await secondCommand("Runtime.evaluate", {
            expression,
            awaitPromise: true,
            returnByValue: true,
        });
        assert.ok(
            !result.exceptionDetails,
            result.exceptionDetails?.exception?.description,
        );
        return result.result.value;
    };
    try {
        for (let i = 0; i < 150; i++) {
            if (
                await evalSecond(
                    `${pos}?.draftReady&&${pos}.posBackupAvailable&&!${pos}.accountLoading&&!${pos}.accountCreating&&!${pos}.busy&&!${pos}.catalogLoading`,
                )
            )
                break;
            await delay(100);
        }
        await evalSecond(`${pos}.selectAccount('${uuid}')`);
        assert.equal(await evalSecond(`${pos}.activeAccountUuid`), uuid);
        assert.notEqual(await evalSecond(`${pos}.posPageId`), firstPage);
        assert.equal(
            await evalSecond(`${pos}.form.items.reduce((n,l)=>n+l.count,0)`),
            1,
        );
        await evalSecond(`${pos}.form.items[0].count=3`);
        await evalSecond(`${pos}.flushDraft(true)`);
        await evaluate(`${pos}.form.items[0].count=2`);
        await evaluate(`${pos}.flushDraft(true).catch(()=>{})`);
        assert.equal(await evaluate(`${pos}.accountConflict`), true);
        assert.equal(await evaluate(`${pos}.form.items[0].count`), 2);
        const server = (await api("/accounts/" + uuid)).data;
        assert.equal(Number(server.items[0].quantity), 3);
        await evaluate(`${pos}.protectPosState()`);
        await evalSecond(`${pos}.protectPosState()`);
        assert.deepEqual(errors, []);
        const report = {
            twoRealTabs: true,
            independentBackupPages: true,
            staleSaveRejected409: true,
            localUnits: 2,
            serverUnits: 3,
            cartPreserved: true,
            errors,
        };
        await writeFile(
            join(output, "pestanas.json"),
            JSON.stringify(report, null, 2),
        );
        console.log(JSON.stringify(report));
    } finally {
        second.close();
        await command("Target.closeTarget", { targetId: target });
    }
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
