// Requires isolated tests/Browser/seed-website-platform.php fixture served at 127.0.0.1:8798.
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { mkdtemp, mkdir, readFile, writeFile, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
const origin = "http://127.0.0.1:8798";
const output = "/private/tmp/psr-shell-ui";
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
    await command('Page.enable'); await command('Runtime.enable'); await command('Page.bringToFront'); await command('Emulation.setFocusEmulationEnabled',{enabled:true});
    await go('/login');
    await fill('input[name=email]', 'admin-platform@example.test');
    await fill('input[name=password]', 'password');
    await evaluate('document.querySelector("input[name=email]").form.requestSubmit()');
    await wait('location.pathname !== "/login" && document.readyState === "complete"');
    for (const width of [390, 820, 1440]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:false});
        for (const path of ['/workspace','/settings','/panel/events','/inventory','/cashier','/commercial']) {
            await go(path); await wait('!!window.Alpine && !!document.querySelector(".shell")');
            await delay(200);
            const report=await evaluate(`({path:location.pathname,title:document.title, main:!!document.querySelector('#main-content'),overflow:document.documentElement.scrollWidth>innerWidth+1,selected:document.querySelectorAll('#app-sidebar [aria-current=page]').length,search:document.querySelector('button[aria-label=Buscar]')?.getAttribute('aria-label')})`);
            results.push({width,...report});
            assert.ok(report.main); assert.ok(report.title.includes('Pirotecnia San Rafael')); assert.equal(report.overflow,false); assert.equal(report.selected,1);
            const image=await command('Page.captureScreenshot',{format:'png'});
            await writeFile(`${output}/${width}-${path.slice(1).replaceAll('/','-')}.png`,Buffer.from(image.data,'base64'));
        }
    }
    await go('/settings'); await delay(750);
    await evaluate('document.querySelector("a.sr-only").focus()');
    results.push({focusedShortcut:await evaluate('document.activeElement.textContent.trim()')});
    await evaluate('document.querySelector("a.sr-only").click()'); await delay(250);
    results.push({skipDestination:await evaluate('document.activeElement.id')}); assert.equal(results.at(-1).skipDestination,'main-content');
    await writeFile(`${output}/results.json`,JSON.stringify({results,errors},null,2));
    console.log(JSON.stringify({screens:results.length-2,keyboard:results.slice(-2),errors}));
} finally { if(socket) socket.close(); chrome.kill(); await rm(profile,{recursive:true,force:true,maxRetries:5,retryDelay:200}); }
