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
const phase = "states";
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
        `${pos}.accountsEnabled&&!${pos}.accountLoading&&!${pos}.accountCreating&&${pos}.posBackupAvailable&&!${pos}.busy`,
    );
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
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
        cards.push(
            data.products.data.find((p) => p.id === fixture.p0.products[i]),
        );
    }
    cards[2].name =
        "Abejorrín especial para celebración de temporada con nombre de producto extenso";
    const shot = async (name) => {
        await delay(120);
        await writeFile(
            join(output, name + ".png"),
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
    };
    const open = async (name) => {
            await evaluate(`${pos}.showDialog('${name}')`);
            await wait(`${pos}.$refs.${name}.open`);
        },
        close = async (name) => {
            await evaluate(`${pos}.closeDialog('${name}')`);
        };
    await evaluate(
        `window.__uxRequests=[];window.__uxFetch=window.fetch;window.fetch=(...args)=>{window.__uxRequests.push({path:String(args[0]).split('?')[0],method:args[1]?.method||'GET'});return window.__uxFetch(...args);};window.__uxControls=[...document.querySelectorAll('[data-ui-group]')];window.__uxCode=document.querySelector('#pos-promotion-code');`,
    );
    for (const count of [0, 1, 5, 20]) {
        await evaluate(`${pos}.newAccount()`);
        for (const card of cards.slice(0, count))
            await evaluate(`${pos}.add(${JSON.stringify(card)},1)`);
        await evaluate(`${pos}.flushDraft(true)`);
        await shot("carrito-" + count);
        assert.equal(await evaluate(`${pos}.form.items.length`), count);
        results.push({ cart: count });
    }
    await evaluate(`${pos}.visibleProducts=${JSON.stringify(cards)}`);
    await evaluate(
        `document.querySelector('.product .presentation-more > summary').click()`,
    );
    assert.equal(
        await evaluate(
            `document.querySelector('.product .presentation-overflow').querySelectorAll('button').length`,
        ),
        5,
    );
    await evaluate(
        `document.querySelector('.product .presentation-overflow button:last-child').click()`,
    );
    await delay(80);
    assert.equal(
        await evaluate(
            `document.querySelector('.product .presentation-more').open`,
        ),
        false,
    );
    assert.equal(
        await evaluate(
            `document.activeElement===document.querySelector('.product .presentation-more > summary')`,
        ),
        true,
    );
    assert.equal(await evaluate(`${pos}.form.items.length`), 20);
    await shot("presentacion-adicional");
    const independent = await evaluate(
        `(()=>{const catalog=document.querySelector('.catalog-scroll'),cart=document.querySelector('.cart-scroll');const before=cart.scrollTop;catalog.scrollTop=100;const remained=cart.scrollTop===before;cart.scrollTop=80;const result={catalog:catalog.scrollTop,cart:cart.scrollTop,independent:remained&&catalog.scrollTop===100&&cart.scrollTop===80,page:scrollY};catalog.scrollTop=0;cart.scrollTop=0;return result;})()`,
    );
    assert.equal(independent.independent, true);
    assert.equal(independent.page, 0);
    const originalIds = await evaluate(`${pos}.form.items.map(l=>l.line_uuid)`);
    await evaluate(`${pos}.openLineActions(${pos}.form.items[0])`);
    await wait(`${pos}.$refs.lineActionsDialog.open`);
    await shot("opciones-partida");
    await close("lineActionsDialog");
    await evaluate(`${pos}.openQuantity(${pos}.form.items[0])`);
    await wait(`${pos}.$refs.quantityDialog.open`);
    await evaluate(`${pos}.quantityInput='2';${pos}.saveLineQuantity()`);
    assert.equal(await evaluate(`${pos}.form.items[0].count`), 2);
    await evaluate(
        `${pos}.openQuantity(${pos}.form.items[0]);${pos}.quantityInput='1';${pos}.saveLineQuantity()`,
    );
    await evaluate(`${pos}.openSaleDiscounts()`);
    await wait(`${pos}.$refs.saleOptionsDialog.open`);
    assert.ok(await evaluate(`${pos}.$refs.discountControls.open`));
    await evaluate(
        `${pos}.addGlobalDiscount();${pos}.form.discounts.total[0].type='percent';${pos}.form.discounts.total[0].value='5'`,
    );
    await shot("descuento");
    assert.ok(await evaluate(`${pos}.cartDiscount>0n`));
    await evaluate(`${pos}.removeGlobalDiscount(0)`);
    await close("saleOptionsDialog");
    await open("promotionDialog");
    assert.equal(
        await evaluate(
            'document.querySelector("#pos-promotion-code")===window.__uxCode',
        ),
        true,
    );
    await evaluate(`${pos}.form.promotion_code='UX10'`);
    await evaluate(`${pos}.applyPromotion()`);
    assert.ok(
        await evaluate(`${pos}.appliedPromotions().length>0`),
        await evaluate(`${pos}.promotionMessage()`),
    );
    await close("promotionDialog");
    await shot("promocion-activa");
    await open("promotionDialog");
    await evaluate(`${pos}.form.promotion_code='';${pos}.applyPromotion()`);
    await close("promotionDialog");
    for (const mode of ["credit", "consignment", "mixed", "cash"]) {
        await evaluate(`${pos}.form.sale_mode='${mode}'`);
        await shot("modalidad-" + mode);
        const label = await evaluate(
            'document.querySelector(".charge").textContent',
        );
        if (mode === "credit") assert.match(label, /Confirmar crédito/);
        if (mode === "consignment")
            assert.match(label, /Confirmar consignación/);
    }
    await evaluate(`${pos}.flushDraft(true)`);
    const selected = await evaluate(`${pos}.activeAccountUuid`),
        ids = await evaluate(`${pos}.accountRows.slice(0,4).map(a=>a.uuid)`);
    for (const id of ids) await evaluate(`${pos}.selectAccount('${id}')`);
    await evaluate(`${pos}.selectAccount('${selected}')`);
    assert.deepEqual(
        await evaluate(`${pos}.form.items.map(l=>l.line_uuid)`),
        originalIds,
    );
    const beforeContext = await evaluate(
        `window.__uxRequests.filter(r=>r.path.endsWith('/context')).length`,
    );
    await command("Emulation.setDeviceMetricsOverride", {
        width: 390,
        height: 844,
        deviceScaleFactor: 1,
        mobile: false,
    });
    await delay(180);
    await evaluate(`${pos}.switchPosPane('cart')`);
    assert.equal(
        await evaluate(
            'window.__uxControls.every(n=>n.isConnected&&document.querySelectorAll(`[data-ui-group="${n.dataset.uiGroup}"]`).length>0)',
        ),
        true,
    );
    await open("contextDialog");
    await shot("punto-y-tarifa");
    await close("contextDialog");
    await open("promotionDialog");
    assert.ok(
        await evaluate(
            'document.querySelector("#pos-promotion-code")===window.__uxCode',
        ),
    );
    await close("promotionDialog");
    await command("Emulation.setDeviceMetricsOverride", {
        width: 844,
        height: 390,
        deviceScaleFactor: 1,
        mobile: false,
    });
    await delay(150);
    assert.equal(
        await evaluate(
            `window.__uxRequests.filter(r=>r.path.endsWith('/context')).length`,
        ),
        beforeContext,
    );
    await shot("orientacion-horizontal");
    await command("Emulation.setDeviceMetricsOverride", {
        width: 390,
        height: 844,
        deviceScaleFactor: 1,
        mobile: false,
    });
    await delay(150);
    await evaluate(`${pos}.switchPosPane('catalog')`);
    await delay(80);
    await evaluate(`${pos}.$refs.searchInput.focus()`);
    await command("Emulation.setDeviceMetricsOverride", {
        width: 390,
        height: 430,
        deviceScaleFactor: 1,
        mobile: false,
    });
    await delay(180);
    assert.ok(
        await evaluate(`document.activeElement===${pos}.$refs.searchInput`),
    );
    await shot("teclado-viewport-simulado");
    await evaluate(`${pos}.$refs.searchInput.blur()`);
    await command("Emulation.setDeviceMetricsOverride", {
        width: 1024,
        height: 768,
        deviceScaleFactor: 1,
        mobile: false,
    });
    await evaluate(`${pos}.setPreset('accessible')`);
    await delay(180);
    await shot("accesible");
    await evaluate(
        `document.documentElement.style.fontSize='20px';${pos}.prefs.text=1.5;${pos}.preference()`,
    );
    await delay(150);
    await shot("texto-ampliado");
    assert.ok(
        await evaluate("document.documentElement.scrollWidth<=innerWidth+1"),
    );
    await evaluate(
        `document.documentElement.style.fontSize='';${pos}.setPreset('standard')`,
    );
    await evaluate(
        `${pos}.posBackupError='Error sintético de respaldo: conserva abierta esta pantalla';${pos}.posSyncState='UNPROTECTED'`,
    );
    await shot("error-respaldo");
    assert.ok(
        await evaluate(
            'document.querySelector(".pos-continuity [role=alert]").getBoundingClientRect().height>0',
        ),
    );
    await evaluate(`${pos}.posBackupError=''`);
    const missing = (
        await api(
            "/context?" +
                new URLSearchParams({
                    q: "P0-SYNTH-036",
                    location_id: fixture.phase5.matriz,
                    client_type_id: await evaluate(
                        `${pos}.form.client_type_id`,
                    ),
                }),
        )
    ).data.products.data.find((p) => p.id === fixture.p0.products[35]);
    await evaluate(`${pos}.add(${JSON.stringify(missing)},1)`);
    await wait(`!!${pos}.priceDraft`);
    await evaluate(`${pos}.pendingPrice()`);
    await shot("precio-pendiente");
    assert.equal(await evaluate(`${pos}.hasPendingPrices`), true);
    assert.equal(await evaluate(`${pos}.form.sale_mode`), "consignment");
    await evaluate(`${pos}.openScanner()`);
    await wait(`${pos}.$refs.scannerDialog.open`);
    await shot("escaner");
    await evaluate(`${pos}.closeScanner()`);
    assert.deepEqual(errors, []);
    const report = {
        cartCounts: [0, 1, 5, 20],
        lineQuantityDelegation: true,
        originalControlIdentity: true,
        additionalPresentationKeyboardFocus: true,
        independentScroll: true,
        discount: true,
        promotionRealEngine: true,
        saleModes: 4,
        accountSwitch: true,
        viewportDoesNotQueryCatalog: true,
        keyboardViewportSimulated: true,
        physicalKeyboard: false,
        physicalIpad: false,
        accessible: true,
        enlargedText: true,
        visibleBackupError: true,
        pendingPrices: true,
        scannerDialog: true,
        physicalCamera: false,
        errors,
    };
    await writeFile(
        join(output, "estados.json"),
        JSON.stringify(report, null, 2),
    );
    console.log(JSON.stringify(report));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
