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
const phase = "photos";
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
                    q: "P0-SYNTH-001",
                    location_id: fixture.phase5.matriz,
                    client_type_id: await evaluate(
                        `${pos}.form.client_type_id`,
                    ),
                }),
        )
    ).data;
    const card = data.products.data.find(
        (p) => p.id === fixture.p0.products[0],
    );
    assert.ok(card);
    const picture =
        "data:image/svg+xml," +
        encodeURIComponent(
            '<svg xmlns="http://www.w3.org/2000/svg" width="320" height="480" viewBox="0 0 320 480"><defs><linearGradient id="bg" x2="1" y2="1"><stop stop-color="#dfba83"/><stop offset="1" stop-color="#6c879d"/></linearGradient></defs><rect width="320" height="480" fill="url(#bg)"/><rect x="20" y="150" width="280" height="180" rx="12" fill="#233459"/><path d="M160 164L182 216L240 240L182 264L160 316L138 264L80 240L138 216Z" fill="#ffbad9"/></svg>',
        );
    for (const [width, height] of [
        [1366, 768],
        [1024, 768],
        [390, 844],
    ]) {
        await command("Emulation.setDeviceMetricsOverride", {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
        await delay(120);
        await evaluate(
            `${pos}.setPreset('standard');${pos}.switchPosPane('catalog');${pos}.visibleProducts=[{...${JSON.stringify(card)},image_url:${JSON.stringify(picture)},photoFailed:false},{...${JSON.stringify(card)},id:900001,name:'Referencia sintética sin imagen',image_url:null,photoFailed:false}]`,
        );
        await wait(
            `!!document.querySelector('.product .photo')?.complete&&document.querySelector('.product .photo').naturalWidth>0`,
        );
        const result = await evaluate(
            `(()=>{const image=document.querySelector('.product .photo'),r=image.getBoundingClientRect(),button=image.closest('.product-pick').getBoundingClientRect(),empty=document.querySelectorAll('.product')[1];return {width:innerWidth,height:innerHeight,imageWidth:r.width,imageHeight:r.height,buttonHeight:button.height,fit:getComputedStyle(image).objectFit,blur:getComputedStyle(document.querySelector('.photo-backdrop')).filter,backdropFit:getComputedStyle(document.querySelector('.photo-backdrop')).objectFit,frameWidth:document.querySelector('.photo-frame').getBoundingClientRect().width,accessibleBackdrop:document.querySelector('.photo-backdrop').getAttribute('aria-hidden'),noEmptyPhoto:!empty.querySelector('img,.fallback'),horizontalOverflow:document.documentElement.scrollWidth>innerWidth+1};})()`,
        );
        assert.ok(result.imageHeight >= 100, JSON.stringify(result));
        assert.ok(result.imageWidth > 100);
        assert.equal(result.fit, "contain");
        assert.equal(result.blur, "blur(16px)");
        assert.equal(result.backdropFit, "cover");
        assert.equal(result.accessibleBackdrop, "true");
        assert.ok(Math.abs(result.imageWidth-result.frameWidth)<1);
        assert.equal(result.noEmptyPhoto, true);
        assert.equal(result.horizontalOverflow, false);
        await writeFile(
            join(output, `${width}-fotos.png`),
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
        results.push(result);
    }
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "fotos.json"),
        JSON.stringify({ results, errors }, null, 2),
    );
    console.log(JSON.stringify({ results, errors }));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
