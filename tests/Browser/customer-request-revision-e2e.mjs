import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { mkdtemp, mkdir, readFile, rm, writeFile } from "node:fs/promises";
import { join, resolve } from "node:path";
import { tmpdir } from "node:os";
import { setTimeout as delay } from "node:timers/promises";
const origin = process.argv[2] || "http://127.0.0.1:8798";
const output = resolve(
    process.argv[3] || "/private/tmp/psr-customer-revision-evidence",
);
await mkdir(output, { recursive: true });
const profile = await mkdtemp(join(tmpdir(), "psr-customer-revision-chrome-"));
const browser = spawn(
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
const connections = [];
async function connect(url) {
    const socket = new WebSocket(url);
    connections.push(socket);
    await new Promise((ok, fail) => {
        socket.addEventListener("open", ok, { once: true });
        socket.addEventListener("error", fail, { once: true });
    });
    let serial = 0;
    const pending = new Map();
    socket.addEventListener("message", (e) => {
        const m = JSON.parse(e.data),
            r = pending.get(m.id);
        if (!r) return;
        clearTimeout(r.timer);
        pending.delete(m.id);
        m.error ? r.fail(Error(m.error.message)) : r.ok(m.result);
    });
    const command = (method, params = {}) =>
        new Promise((ok, fail) => {
            const id = ++serial,
                timer = setTimeout(() => {
                    pending.delete(id);
                    fail(Error(method + " timeout"));
                }, 20000);
            pending.set(id, { ok, fail, timer });
            socket.send(JSON.stringify({ id, method, params }));
        });
    const evaluate = async (expression) => {
        const r = await command("Runtime.evaluate", {
            expression,
            returnByValue: true,
            awaitPromise: true,
        });
        assert.ok(!r.exceptionDetails, JSON.stringify(r.exceptionDetails));
        return r.result.value;
    };
    const wait = async (expression) => {
        for (let i = 0; i < 150; i++) {
            if (await evaluate(expression)) return;
            await delay(100);
        }
        throw Error("No se cumplió: " + expression);
    };
    return { command, evaluate, wait };
}
const model = `Alpine.$data(document.querySelector('.request-collab'))`;
const status = `document.querySelector('[data-draft-save-status]')?.textContent`;
try {
    let port;
    for (let i = 0; i < 100; i++) {
        try {
            port = (
                await readFile(join(profile, "DevToolsActivePort"), "utf8")
            ).split("\n")[0];
            break;
        } catch {
            await delay(100);
        }
    }
    const targets = await (
            await fetch(`http://127.0.0.1:${port}/json/list`)
        ).json(),
        staff = await connect(
            targets.find((t) => t.type === "page").webSocketDebuggerUrl,
        );
    await staff.command("Page.enable");
    const browserControl = await connect(
        (await (await fetch(`http://127.0.0.1:${port}/json/version`)).json())
            .webSocketDebuggerUrl,
    );
    const context = (
            await browserControl.command("Target.createBrowserContext")
        ).browserContextId,
        id = (
            await browserControl.command("Target.createTarget", {
                url: "about:blank",
                browserContextId: context,
            })
        ).targetId;
    const all = await (
            await fetch(`http://127.0.0.1:${port}/json/list`)
        ).json(),
        customer = await connect(
            all.find((t) => t.id === id).webSocketDebuggerUrl,
        );
    await customer.command("Page.enable");
    await customer.command("Network.enable");
    await customer.command("Emulation.setDeviceMetricsOverride", {
        width: 1280,
        height: 900,
        deviceScaleFactor: 1,
        mobile: false,
    });
    const meta = await (await fetch(origin + "/__fixture/requests")).json(),
        baseline = await (await fetch(origin + "/__fixture/evidence")).json();
    await staff.command("Page.navigate", {
        url: origin + "/cashier/solicitudes/" + meta[0].id + "/colaborar",
    });
    await staff.wait(
        `window.Alpine&&document.querySelector('.request-collab')&&${model}.state`,
    );
    await staff.evaluate(
        `${model}.beginEdit();${model}.items[0].quantity=5;${model}.message='Para tu decoración proponemos cinco paquetes.';${model}.save('propose')`,
    );
    await staff.wait(`${model}.state.revision===1`);
    await customer.command("Page.navigate", { url: meta[0].tracking });
    await customer.wait(
        `window.Alpine&&document.querySelector('.customer-conversation')`,
    );
    await customer.wait(`${model}.state&&${model}.connected`);
    assert.equal(await customer.evaluate(`${model}.emailVerified`), false);
    assert.equal(
        await customer.evaluate(`document.querySelector('[data-public-add]')`),
        null,
    );
    assert.ok(
        await customer.evaluate(
            `document.querySelector('.customer-conversation').textContent.includes('Estoy de acuerdo con los cambios')`,
        ),
    );
    assert.ok(
        await customer.evaluate(
            `!document.querySelector('.customer-conversation').textContent.includes('Versión guardada')&&!document.querySelector('.customer-conversation').textContent.includes('Proponer cambios de productos')`,
        ),
    );
    const shot = async (name, selector) => {
        if (selector)
            await customer.evaluate(
                `document.querySelector(${JSON.stringify(selector)}).scrollIntoView({block:'start'})`,
            );
        await delay(100);
        const r = await customer.command("Page.captureScreenshot", {
            format: "png",
            captureBeyondViewport: false,
        });
        await writeFile(
            join(output, name + ".png"),
            Buffer.from(r.data, "base64"),
        );
    };
    await shot("01-seguimiento", ".customer-conversation");
    await customer.evaluate(
        `localStorage.setItem('psr.public.cart.1','PRIVATE-CART');localStorage.setItem('psr.pos.private-test','POS-CART');document.querySelector('.customer-conversation .tracking-actions a').click()`,
    );
    await customer.wait(
        `location.pathname==='/catalogo'&&document.querySelector('[data-draft-save-status]')&&${status}.includes('Borrador guardado')`,
    );
    const qty = `Number(document.querySelector('.shop-quantity input').value)`;
    assert.equal(await customer.evaluate(qty), 5);
    assert.equal(
        await customer.evaluate(
            `document.querySelector('[data-public-request]').elements.name.value`,
        ),
        "Cliente Uno",
    );
    assert.equal(
        await customer.evaluate(`localStorage.getItem('psr.public.cart.1')`),
        "PRIVATE-CART",
    );
    await shot("02-carrito-restaurado", "[data-shop-panel=carrito]");
    await customer.evaluate(
        `document.querySelector('.shop-quantity button:nth-of-type(2)').click()`,
    );
    await customer.wait(`${status}.includes('Borrador guardado')&&${qty}===6`);
    await customer.command("Page.reload");
    await customer.wait(
        `document.readyState==='complete'&&document.querySelector('.shop-quantity input')&&${qty}===6&&${status}.includes('Borrador guardado')`,
    );
    await customer.evaluate(
        `document.querySelector('[data-shop-panel=carrito] a[href="#datos"]').click()`,
    );
    await customer.wait(
        `!document.querySelector('[data-shop-panel=datos]').hidden`,
    );
    await customer.evaluate(
        `const f=document.querySelector('[data-public-request]');f.elements.name.value='Cliente actualizado';f.elements.name.dispatchEvent(new Event('input',{bubbles:true}));f.elements.notes.value='Conservar la referencia original';f.elements.notes.dispatchEvent(new Event('input',{bubbles:true}));`,
    );
    await customer.wait(`${status}.includes('Borrador guardado')`);
    await shot("03-datos-recuperados", "[data-shop-panel=datos]");
    await customer.evaluate(`location.hash='catalogo'`);
    await customer.wait(
        `!document.querySelector('[data-shop-panel=catalogo]').hidden`,
    );
    await customer.evaluate(
        `document.querySelectorAll('[data-public-add]')[1].click();document.querySelector('[data-catalog-search] input[name=q]').value='Artículo';document.querySelector('[data-catalog-search]').requestSubmit()`,
    );
    await customer.wait(
        `location.search.includes('q=')&&location.search.includes('solicitud=')&&document.querySelector('[data-product-quantity]')`,
    );
    await customer.evaluate(`location.hash='carrito'`);
    await customer.wait(
        `document.querySelectorAll('.shop-cart-line').length===2&&${status}.includes('Borrador guardado')`,
    );
    await customer.evaluate(
        `document.querySelector('[data-checkout-link]').click()`,
    );
    await customer.wait(
        `location.pathname.startsWith('/pedido/')&&document.querySelector('.customer-conversation')`,
    );
    await customer.wait(`${model}.state?.history[0]?.action==='resubmit'`);
    assert.equal(
        await customer.evaluate(`${model}.state.reference`),
        meta[0].reference,
    );
    assert.equal(
        await customer.evaluate(`${model}.state.original.items[0].quantity`),
        "2",
    );
    assert.equal(
        await customer.evaluate(`${model}.state.customer.name`),
        "Cliente actualizado",
    );
    await shot("04-solicitud-reenviada", ".customer-conversation");
    await customer.evaluate(
        `document.querySelector('.customer-conversation .tracking-actions a').click()`,
    );
    await customer.wait(
        `document.querySelector('[data-draft-save-status]')&&${status}.includes('Borrador guardado')`,
    );
    await customer.evaluate(
        `document.querySelector('.shop-quantity button:nth-of-type(2)').click()`,
    );
    await customer.wait(`${qty}===7&&${status}.includes('Borrador guardado')`);
    await staff.wait(`${model}.state.revision===2`);
    await staff.evaluate(
        `${model}.beginEdit();${model}.items[0].quantity=9;${model}.message='Actualizamos la propuesta mientras revisabas tu carrito.';${model}.save('propose')`,
    );
    await staff.wait(`${model}.state.revision===3`);
    await customer.evaluate(`window.dispatchEvent(new Event('focus'))`);
    await customer.wait(
        `!document.querySelector('[data-draft-conflict]').hidden`,
    );
    assert.equal(await customer.evaluate(qty), 7);
    await shot("05-conflicto", "[data-draft-conflict]");
    await customer.evaluate(
        `document.querySelector('[data-draft-keep]').click()`,
    );
    await customer.wait(
        `document.querySelector('[data-draft-conflict]').hidden&&${status}.includes('Borrador guardado')`,
    );
    assert.equal(await customer.evaluate(qty), 7);
    await customer.command("Network.emulateNetworkConditions", {
        offline: true,
        latency: 0,
        downloadThroughput: 0,
        uploadThroughput: 0,
    });
    await customer.evaluate(
        `document.querySelector('.shop-quantity button:nth-of-type(2)').click()`,
    );
    await customer.wait(
        `${qty}===8&&${status}.includes('No pudimos sincronizar')`,
    );
    assert.ok(
        await customer.evaluate(
            `(()=>{const c=JSON.parse(document.querySelector('[data-public-cart-context]').textContent);const saved=localStorage.getItem(c.request.draft.local_key);return saved&&!saved.includes('Cliente actualizado')&&!saved.includes('3125550191');})()`,
        ),
    );
    await customer.command("Network.emulateNetworkConditions", {
        offline: false,
        latency: 0,
        downloadThroughput: -1,
        uploadThroughput: -1,
    });
    await customer.evaluate(`window.dispatchEvent(new Event('online'))`);
    await customer.wait(`${status}.includes('Borrador guardado')`);
    for (const [name, width, height] of [
        ["desktop", 1440, 1000],
        ["ipad", 768, 1024],
        ["phone", 390, 844],
    ]) {
        await customer.command("Emulation.setDeviceMetricsOverride", {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
        await delay(100);
        assert.ok(
            await customer.evaluate(
                `document.documentElement.scrollWidth<=innerWidth+1`,
            ),
        );
        await shot("06-" + name, "[data-shop-panel=carrito]");
    }
    await customer.evaluate(
        `window.confirm=()=>true;document.querySelector('[data-cancel-request-draft]').click()`,
    );
    await customer.wait(
        `location.pathname.startsWith('/pedido/')&&window.Alpine&&document.querySelector('.request-collab')&&${model}.state`,
    );
    assert.equal(await customer.evaluate(`${model}.state.revision`), 3);
    assert.equal(
        await customer.evaluate(`${model}.state.draft.items[0].quantity`),
        "9",
    );
    assert.equal(
        await customer.evaluate(`localStorage.getItem('psr.public.cart.1')`),
        "PRIVATE-CART",
    );
    assert.equal(
        await customer.evaluate(`localStorage.getItem('psr.pos.private-test')`),
        "POS-CART",
    );
    await customer.evaluate(
        `[...document.querySelectorAll('.customer-conversation button')].find(b=>b.textContent==='Tengo una duda').click()`,
    );
    await customer.wait(`${model}.questionOpen`);
    await customer.evaluate(
        `const field=document.querySelector('#request-collaboration-message');field.value='¿Podemos revisar también la fecha?';field.dispatchEvent(new Event('input',{bubbles:true}))`,
    );
    await customer.wait(`${model}.message.length>3`);
    await customer.evaluate(
        `document.querySelector('#request-collaboration-message').closest('form').requestSubmit()`,
    );
    await customer.wait(`${model}.state.revision===4`);
    await staff.wait(`${model}.state.revision===4`);
    await staff.evaluate(
        `${model}.message='Sí, revisaremos la fecha contigo antes de confirmar.';${model}.save('comment')`,
    );
    await customer.wait(
        `${model}.state.administrator_message==='Sí, revisaremos la fecha contigo antes de confirmar.'`,
    );
    await shot("07-duda-y-respuesta", ".customer-conversation");
    const after = await (await fetch(origin + "/__fixture/evidence")).json();
    for (const field of [
        "requests",
        "movements",
        "sales",
        "checkouts",
        "balances_hash",
    ])
        assert.equal(after[field], baseline[field]);
    const results = {
        question_and_administrator_reply: true,
        latest_proposal_restored: true,
        existing_catalog_cart_reused: true,
        customer_information_restored: true,
        refresh_persistence: true,
        catalog_navigation_preserves_context: true,
        same_request_reference: true,
        no_duplicate_request: true,
        private_and_pos_carts_unchanged: true,
        customer_fields_updated: true,
        concurrent_admin_update_preserves_capture: true,
        explicit_reconciliation: true,
        encrypted_offline_recovery: true,
        cancel_preserves_submitted_history: true,
        viewports: 3,
        no_transaction_effects: true,
    };
    await writeFile(
        join(output, "resultados.json"),
        JSON.stringify(results, null, 2),
    );
    console.log(JSON.stringify(results));
} finally {
    connections.forEach((s) => s.close());
    browser.kill("SIGTERM");
    await delay(400);
    await rm(profile, { recursive: true, force: true });
}
