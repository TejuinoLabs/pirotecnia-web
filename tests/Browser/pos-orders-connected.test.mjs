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
const phase = "orders";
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
                }, 45000);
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

    const shot = async (name) =>
        writeFile(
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
    await evaluate(`${pos}.openPublicConfig()`);
    await wait(`${pos}.$refs.publicConfigDialog.open&&!!${pos}.publicConfig?.bank_transfer`);
    const configRevision = await evaluate(`${pos}.publicConfigRevision`);
    await evaluate(`document.querySelector('[x-model="publicConfig.bank_transfer.enabled"]').closest('details').open=true;${pos}.publicConfig.bank_transfer.enabled=true;`);
    await fill('[x-model="publicConfig.bank_transfer.bank"]', 'Banco sintético de aceptación');
    await fill('[x-model="publicConfig.bank_transfer.beneficiary"]', 'Beneficiario sintético');
    await fill('[x-model="publicConfig.bank_transfer.clabe"]', '012345678901234567');
    await fill('[x-model="publicConfig.bank_transfer.instructions"]', 'Usa el folio del pedido; espera la validación del equipo.');
    await evaluate(`${pos}.savePublicConfig()`);
    await wait(`${pos}.publicConfigRevision>${configRevision}&&!${pos}.busy`);
    assert.equal((await api('/public-requests/configuration')).data.configuration.bank_transfer.clabe,'012345678901234567');
    await shot('transferencia-configuracion');
    await evaluate(`${pos}.closeDialog('publicConfigDialog')`);
    await evaluate(
        `${pos}.form.warehouse_location_id=${fixture.phase5.matriz}`,
    );
    await evaluate(`${pos}.flushDraft(true)`);
    await evaluate(`${pos}.newAccount()`);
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
    const card = data.products.data.find(
        (p) => p.id === fixture.orders.product,
    );
    assert.ok(card);
    assert.match(card.image_url, /\/cashier\/products\/\d+\/image$/);
    await evaluate(
        `${pos}.visibleProducts=[${JSON.stringify(card)}];${pos}.add(${JSON.stringify(card)},2);${pos}.accountShortcuts=true;`,
    );
    await command('Input.dispatchKeyEvent',{type:'keyDown',modifiers:1,key:'e',code:'KeyE',windowsVirtualKeyCode:69});
    await command('Input.dispatchKeyEvent',{type:'keyUp',modifiers:0,key:'e',code:'KeyE',windowsVirtualKeyCode:69});
    await wait(`${pos}.$refs.accountOptionsDialog.open&&document.activeElement===${pos}.$refs.accountShipping`);
    await fill('[x-ref="accountShipping"]','70.00');
    await evaluate(`${pos}.closeDialog('accountOptionsDialog')`);
    await wait(`document.querySelector('.product .photo')?.naturalWidth>0`);
    await evaluate(`${pos}.flushDraft(true)`);
    assert.equal(await evaluate(`String(${pos}.total)`), "7600");
    const uuid = await evaluate(`${pos}.activeAccountUuid`);
    await wait(
        `${pos}.accountRows.find(r=>r.uuid===${JSON.stringify(uuid)})?.total_cents===7600`,
    );
    assert.equal((await api("/accounts/" + uuid)).data.shipping_cost, "70.00");
    await shot("pos-foto-y-envio");
    await evaluate(`${pos}.shareAccountReceipt()`);
    await wait(`${pos}.$refs.receiptShareDialog.open&&!${pos}.receiptShareBusy`);
    const pendingPublicUrl=await evaluate(`${pos}.receiptShare.url`);
    const publicPendingResponse=await fetch(pendingPublicUrl,{redirect:'manual'});
    assert.equal(publicPendingResponse.status,200);
    const publicPendingHtml=await publicPendingResponse.text();
    assert.ok(publicPendingHtml.includes('PENDIENTE DE PAGO'));
    assert.ok(publicPendingHtml.includes('76.00'));
    assert.ok(!publicPendingHtml.includes('Cobrado:'));
    await shot('enlace-publico-cuenta-pendiente');
    await evaluate(`${pos}.closeDialog('receiptShareDialog')`);

    await evaluate(`${pos}.showDialog('accountOptionsDialog')`);
    await wait(`${pos}.$refs.accountOptionsDialog.open`);
    await shot("opciones-cuenta");
    await evaluate(`
        ${pos}.closeDialog('accountOptionsDialog');
        ${pos}.accountShortcuts=true;
        window.__nativeReceiptOpen=window.open;
        window.open=(...args)=>{
            const popup=window.__nativeReceiptOpen(...args);
            window.__receiptPopup=popup;
            const create=popup.document.createElement.bind(popup.document);
            popup.document.createElement=(tag)=>{
                const element=create(tag);
                if(tag==='iframe')element.addEventListener('load',()=>{
                    element.contentWindow.print=()=>window.__receiptPrintRequests=(window.__receiptPrintRequests||0)+1;
                },{once:true});
                return element;
            };
            return popup;
        };
    `);
    await command("Input.dispatchKeyEvent", {type:"keyDown",modifiers:1,key:"p",code:"KeyP",windowsVirtualKeyCode:80});
    await command("Input.dispatchKeyEvent", {type:"keyUp",modifiers:0,key:"p",code:"KeyP",windowsVirtualKeyCode:80});
    await wait(`window.__receiptPrintRequests===1&&!${pos}.accountReceiptBusy`);
    assert.equal(await evaluate(`window.__receiptPopup.document.querySelector('iframe').src.startsWith('blob:')`),true);
    assert.equal(await evaluate(`${pos}.accountError`),'');
    await evaluate(`window.__receiptPopup.close();window.open=window.__nativeReceiptOpen;`);
    await evaluate(
        `${pos}.closeDialog('accountOptionsDialog');${pos}.accountAction('ready')`,
    );
    const pdf = await evaluate(
        `(async()=>{const r=await fetch(${pos}.base+'/accounts/'+${JSON.stringify(uuid)}+'/receipt.pdf',{headers:{Accept:'application/pdf'},credentials:'same-origin'});const bytes=new Uint8Array(await r.arrayBuffer());return{status:r.status,type:r.headers.get('content-type'),base64:btoa(Array.from(bytes,b=>String.fromCharCode(b)).join(''))};})()`,
    );
    assert.equal(pdf.status, 200);
    assert.match(pdf.type, /pdf/);
    const bytes = Buffer.from(pdf.base64, "base64");
    assert.equal(bytes.subarray(0, 4).toString(), "%PDF");
    await writeFile(join(output, "nota-pendiente.pdf"), bytes);
    await evaluate(
        `window.confirm=()=>true;${pos}.accountShortcuts=true;${pos}.$refs.searchInput.blur();`,
    );
    await command("Input.dispatchKeyEvent", {
        type: "keyDown",
        modifiers: 1,
        key: "x",
        code: "KeyX",
        windowsVirtualKeyCode: 88,
    });
    await command("Input.dispatchKeyEvent", {
        type: "keyUp",
        modifiers: 0,
        key: "x",
        code: "KeyX",
        windowsVirtualKeyCode: 88,
    });
    await wait(
        `${pos}.activeAccountUuid!==${JSON.stringify(uuid)}&&!${pos}.accountLoading`,
    );
    assert.equal(
        (await api("/accounts/" + uuid)).data.account.state,
        "CANCELLED",
    );
    results.push({
        shippingKeyboardShortcut: true,
        pendingPublicReceiptWithoutAuth: true,
        authenticatedPhoto: true,
        expiredStoredUrlReplaced: true,
        shippingTotal: 7600,
        pdfBytes: bytes.length,
        pdfPending: true,
        altXClosed: true,
        altPPrintRequested: true,
    });
    await go("/catalogo");
    await wait(
        `!!document.querySelector('select[name=delivery_method]')&&!!document.querySelector('[data-public-add]')&&!document.querySelector('[data-public-add]').disabled`,
    );
    assert.equal(
        await evaluate(`document.querySelector('[name=address]').required`),
        false,
    );
    await evaluate(
        `document.querySelector('[data-public-add]').click();location.hash='datos';`,
    );
    await wait(`location.hash==='#datos'`);
    await delay(150);
    await fill("[name=name]", "Cliente sintético de navegador");
    await fill("[name=phone]", "3125550123");
    await fill("[name=address]", "Domicilio sintético de aceptación");
    await fill("[name=delivery_method]", "scheduled");
    assert.equal(await evaluate(`document.querySelector('[data-transfer-selection]').hidden`),true);
    await fill("[name=payment_method]", "transfer");
    assert.equal(await evaluate(`document.querySelector('[data-transfer-selection]').hidden`),false);
    assert.ok(await evaluate(`document.querySelector('[data-transfer-selection]').textContent.includes('012345678901234567')`));
    await fill('[name=payment_method]', 'cash');
    assert.equal(await evaluate(`document.querySelector('[data-transfer-selection]').hidden`),true);
    await fill('[name=payment_method]', 'transfer');
    assert.equal(
        await evaluate(`document.querySelector('[name=address]').required`),
        true,
    );
    for (const [width, height] of [
        [1024, 768],
        [390, 844],
    ]) {
        await command("Emulation.setDeviceMetricsOverride", {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
        await evaluate(
            `document.querySelector('[name=delivery_method]').scrollIntoView({block:'center'})`,
        );
        await delay(100);
        assert.equal(
            await evaluate("document.documentElement.scrollWidth>innerWidth+1"),
            false,
        );
        await shot("catalogo-entrega-pago-" + width);
    }
    await evaluate(
        `window.__originalFetch=window.fetch;window.fetch=async(...args)=>{const response=await window.__originalFetch(...args);if(String(args[0])==='/catalogo/solicitudes')window.__orderResult=await response.clone().json();return response;};document.querySelector('[name=privacy_consent]').checked=true;document.querySelector('#public-request-form').requestSubmit();`,
    );
    await wait(`location.hash==='#confirmacion'`);
    assert.ok(await evaluate(`!!window.__orderResult?.data?.reference`));
    assert.equal(
        await evaluate(`!!window.__orderResult?.data?.checkout_url`),
        false,
    );
    assert.equal(await evaluate(`document.querySelector('[data-transfer-confirmation]').hidden`),false);
    assert.equal(await evaluate(`document.querySelector('[data-transfer-confirmation] [data-transfer-reference]').textContent`),await evaluate('window.__orderResult.data.reference'));
    await shot('transferencia-confirmacion');
    const trackingBank = await evaluate(`(async()=>{const r=await fetch(window.__orderResult.data.tracking_url);return{status:r.status,text:await r.text()};})()`);
    assert.equal(trackingBank.status,200);
    assert.ok(trackingBank.text.includes('Banco sintético de aceptación'));
    assert.ok(trackingBank.text.includes('012345678901234567'));
    assert.ok(!trackingBank.text.includes('Pago confirmado'));
    const mercadoPagoDisabled = await evaluate(
        `document.querySelector('[name=payment_method] option[value=mercadopago]').disabled`,
    );
    assert.equal(mercadoPagoDisabled, true);
    results.push({
        bankTransferConfigured: true,
        bankTransferVisibleOnSelectionAndTracking: true,
        referenceShownAfterSubmission: true,
        publicOrder: true,
        delivery: "scheduled",
        payment: "transfer",
        pickupAddressOptional: true,
        deliveryAddressRequired: true,
        mercadoPagoDisabledWithoutCredentials: mercadoPagoDisabled,
    });
    const reference=await evaluate('window.__orderResult.data.reference');
    const orderTracking=await evaluate('window.__orderResult.data.tracking_url');
    const companyProof=await evaluate(`(()=>{const link=document.querySelector('[data-transfer-confirmation] [data-transfer-proof-link]');return {url:link.href,text:new URL(link.href).searchParams.get('text')}})()`);
    assert.ok(companyProof.url.startsWith('https://wa.me/'));
    assert.ok(companyProof.text.includes(reference));
    await go('/cashier/solicitudes');
    const workspace='(window.Alpine?.$data(document.querySelector(".request-workspace")))';
    await wait(`${workspace}?.inbox&&!${workspace}.busy`);
    await evaluate(`${workspace}.filters.q=${JSON.stringify(reference)};${workspace}.setPaymentGroup('transfer')`);
    await wait(`${workspace}.inbox?.requests?.data?.some(r=>r.reference===${JSON.stringify(reference)})&&!${workspace}.busy`);
    const orderId=await evaluate(`${workspace}.inbox.requests.data.find(r=>r.reference===${JSON.stringify(reference)}).id`);
    await evaluate(`location.hash='#solicitud-'+${orderId}`);
    await wait(`${workspace}.detail?.can_approve_transfer===true&&!${workspace}.busy`);
    await fill('[x-model="transferApproval.reference"]','BANCO-ACEPTACION-SINTETICO');
    await evaluate(`${workspace}.transferApproval.verified=true;window.confirm=()=>true;${workspace}.approveTransfer()`);
    await wait(`${workspace}.detail?.payment?.status==='approved'&&!${workspace}.busy`);
    await shot('solicitud-transferencia-aprobada');
    await go('/cashier/solicitudes#bandeja?group=all&payment_group=paid&q='+encodeURIComponent(reference));
    await wait(`${workspace}?.inbox?.requests?.data?.some(r=>r.reference===${JSON.stringify(reference)}&&r.payment_state==='paid')&&!${workspace}.busy`);
    await shot('solicitudes-pagadas');
    await go(orderTracking);
    await wait(`document.body.textContent.includes('Pago confirmado')`);
    assert.equal(await evaluate(`!!document.querySelector('[data-transfer-proof-link]')`),false);
    results.push({transferApprovedInPanel:true,paidGroupVerified:true,whatsappProofIncludesReference:true,paidTracking:true});
    await go('/cashier/solicitudes#solicitud-'+orderId);
    await wait(`${workspace}?.detail?.id===${orderId}&&!${workspace}.busy`);
    await evaluate(`window.confirm=message=>{window.__cancelNotice=message;return true;};${workspace}.review(${workspace}.detail.actions.find(action=>action.status==='cancelled'))`);
    await wait(`${workspace}.detail?.status==='cancelled'&&!${workspace}.busy`);
    assert.equal(await evaluate(`${workspace}.detail.payment.status`),'approved');
    assert.ok(await evaluate(`window.__cancelNotice.includes('no se emitirá un reembolso automático')`));
    await shot('pedido-cancelado-pago-conservado');
    await go(orderTracking);
    await wait(`document.body.textContent.includes('Cancelada')`);
    assert.ok(await evaluate(`document.body.textContent.includes('no realiza un reembolso')`));
    assert.equal(await evaluate(`!!document.querySelector('form[action$="/pago"]')`),false);
    results.push({paidOrderCancelled:true,paymentPreserved:true,noRefundIssued:true,noCheckoutOnCancelledTracking:true});
    assert.deepEqual(errors, []);
    await writeFile(
        join(output, "resultado.json"),
        JSON.stringify({ results, errors }, null, 2),
    );
    console.log(JSON.stringify({ results, errors }));
} finally {
    socket?.close();
    chrome.kill("SIGTERM");
    await delay(150);
    await rm(profile, { recursive: true, force: true, maxRetries: 3 });
}
