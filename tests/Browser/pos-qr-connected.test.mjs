import {prepareZXingModule,readBarcodes} from 'zxing-wasm/reader';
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
const phase = "qr";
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
        await writeFile(join(output,"failure.html"),await evaluate("document.documentElement.outerHTML"));
        throw Error(
            "Browser state timed out: " +
                expression +
                " " +
                JSON.stringify(errors) +
                " " +
                (await evaluate(
                    'location.pathname+" :: "+document.body.innerText.slice(0,1500)+" scripts="+[...document.scripts].map(s=>s.src).join(",")',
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

    await wait(`${pos}.qrEnabled`);
    const ops=(await api('/operations')).data;
    if(!ops.shift){let register=ops.registers.find(r=>r.location_id===fixture.phase5.matriz);if(!register)register=(await api('/registers','POST',{location_id:fixture.phase5.matriz,name:'Caja QR sintética'})).data;await api('/shifts','POST',{uuid:crypto.randomUUID(),register_id:register.id,opening_cents:0});}

    await evaluate(`${pos}.form.warehouse_location_id=${fixture.phase5.matriz};${pos}.form.sale_mode='cash'`);
    await evaluate(`${pos}.flushDraft(true)`);
    await evaluate(`${pos}.newAccount()`);
    const data=(await api('/context?'+new URLSearchParams({q:'UI2-BASE',location_id:fixture.phase5.matriz,client_type_id:await evaluate(`${pos}.form.client_type_id`)}))).data;
    const card=data.products.data.find(p=>p.id===fixture.orders.product);assert.ok(card);
    await evaluate(`${pos}.visibleProducts=[${JSON.stringify(card)}];${pos}.add(${JSON.stringify(card)},2)`);
    await evaluate(`${pos}.flushDraft(true)`);
    await evaluate(`${pos}.openPayment();${pos}.paymentMethod='qr'`);
    await wait(`${pos}.$refs.paymentDialog.open`);
    await shot('01-metodo-qr');
    await evaluate(`${pos}.generateQrPayment()`);
    await wait(`${pos}.$refs.qrDialog.open&&!!${pos}.qrSelected?.qr_url&&!${pos}.qrBusy`);
    const first=JSON.parse(await evaluate(`JSON.stringify(${pos}.qrSelected)`));
    assert.equal(await evaluate(`${pos}.locked`),true);
    await wait(`${pos}.$refs.qrDialog.querySelector('.qr-customer img').naturalWidth>0`);
    await shot('02-qr-escritorio');
    await prepareZXingModule({overrides:{wasmBinary:await readFile('node_modules/zxing-wasm/dist/reader/zxing_reader.wasm')},fireImmediately:true});
    const decoded=await readBarcodes(new Uint8Array(await readFile(join(output,'02-qr-escritorio.png'))),{formats:['QRCode'],maxNumberOfSymbols:1});
    assert.equal(decoded.length,1);assert.equal(decoded[0].isValid,true);assert.equal(decoded[0].text,first.checkout_url);

    for(const [width,height,label] of [[1024,1366,'03-qr-ipad'],[390,844,'04-qr-movil']]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<500});await delay(250);await shot(label);
        assert.equal(await evaluate(`document.querySelector('.qr-dialog').scrollWidth<=document.querySelector('.qr-dialog').clientWidth+2`),true);
    }
    await evaluate(`${pos}.closeDialog('qrDialog');${pos}.newAccount()`);
    await wait(`${pos}.activeAccountUuid!==${JSON.stringify(first.account_uuid)}&&!${pos}.accountLoading&&!${pos}.accountCreating`);
    const second=await evaluate(`${pos}.activeAccountUuid`);
    const providerFile=join(fixture.database,'..','qr-provider.json');
    const orders=JSON.parse(await readFile(providerFile,'utf8'));
    const order=Object.values(orders).find(o=>o.body.external_reference==='POS-'+first.uuid);assert.ok(order);order.status='processed';await writeFile(providerFile,JSON.stringify(orders));
    await api('/qr-payments/'+first.uuid+'/refresh','POST',{});
    await evaluate(`${pos}.pollQrPayments()`);
    await wait(`!!${pos}.qrPayments[${JSON.stringify(first.account_uuid)}]?.applied_at`);
    assert.equal(await evaluate(`${pos}.activeAccountUuid`),second);
    assert.ok(await evaluate(`${pos}.qrNotice.includes('Pago recibido')`));
    await shot('05-aviso-otra-cuenta');
    await go('/cashier');await wait(`${pos}?.draftReady&&!${pos}.busy&&!!${pos}.qrPayments[${JSON.stringify(first.account_uuid)}]?.applied_at`);
    await evaluate(`${pos}.openQrPayment(${pos}.qrPayments[${JSON.stringify(first.account_uuid)}])`);await shot('06-recuperacion');
    const paid=JSON.parse(await evaluate(`JSON.stringify(${pos}.qrSelected)`));assert.ok(paid.sale_id);
    const publicResponse=await fetch(paid.customer_url+'/estado');assert.equal(publicResponse.status,200);const publicState=(await publicResponse.json()).data;assert.equal(publicState.status,'approved');assert.ok(publicState.receipt_url);assert.equal(publicState.customer_phone,undefined);
    assert.deepEqual(errors,[]);results.push({qr:true,independentAccount:true,backgroundSettlement:true,reloadRecovery:true,publicResult:true,responsive:true});
    await writeFile(join(output,'resultado.json'),JSON.stringify({results,errors},null,2));console.log(JSON.stringify({results,errors}));
} finally {
    socket?.close();chrome.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});
}
