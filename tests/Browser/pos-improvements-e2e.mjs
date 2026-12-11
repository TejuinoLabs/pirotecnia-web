import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run php85 tests/Browser/render-public-website-admin.php first.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve('docs/implementacion/M01-mejoras-pos-2026-12/evidencia');
const profile = await mkdtemp(join(tmpdir(), 'psr-pos-improvements-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn(process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
    '--headless', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--password-store=basic', '--use-mock-keychain', '--allow-file-access-from-files', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank',
], { stdio: 'ignore' });
let socket;
const results = [];
try {
    let port;
    for (let i = 0; i < 100; i++) {
        try { port = (await readFile(join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]; break; }
        catch { if (browser.exitCode !== null) throw Error('Chrome terminó antes de iniciar'); await delay(100); }
    }
    assert.ok(port, 'Chrome no inició');
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket = new WebSocket(targets.find(t => t.type === 'page').webSocketDebuggerUrl);
    await new Promise((ok, fail) => { socket.addEventListener('open', ok, { once: true }); socket.addEventListener('error', fail, { once: true }); });
    let serial = 0;
    const pending = new Map();
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data), request = pending.get(message.id);
        if (!request) return;
        clearTimeout(request.timer); pending.delete(message.id);
        message.error ? request.fail(Error(message.error.message)) : request.ok(message.result);
    });
    const command = (method, params = {}) => new Promise((ok, fail) => {
        const id = ++serial, timer = setTimeout(() => { pending.delete(id); fail(Error(method + ' timeout')); }, 20000);
        pending.set(id, { ok, fail, timer }); socket.send(JSON.stringify({ id, method, params }));
    });
    const evaluate = async expression => {
        const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        assert.ok(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
        return result.result.value;
    };
    await command('Page.enable');
    const root='http://127.0.0.1:8797';
    const model=`Alpine.$data(document.querySelector('.pos'))`;
    const wait=async expression=>{for(let i=0;i<120;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};
    const shot=async name=>{const result=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(result.data,'base64'));};
    await command('Emulation.setDeviceMetricsOverride',{width:1280,height:800,deviceScaleFactor:1,mobile:false});
    await command('Page.navigate',{url:root+'/cashier'});
    await wait(`window.Alpine&&document.querySelector('.pos')&&${model}.draftReady&&${model}.context&&!${model}.busy`);
    await evaluate(`window.confirm=()=>true;${model}.changeLocation(1)`);
    await wait(`${model}.visibleProducts.length===2&&!${model}.locked`);
    await evaluate(`${model}.keepCart=true;${model}.changeCartRetention()`);
    await evaluate(`${model}.add(${model}.visibleProducts.find(p=>p.id===1))`);await delay(100);
    await evaluate(`${model}.add(${model}.visibleProducts.find(p=>p.id===2))`);await delay(150);
    assert.ok(await evaluate(`${model}.priceDraft!==null`));
    await evaluate(`${model}.pendingPrice();${model}.form.client_name='Responsable de integración';${model}.flushDraft()`);
    assert.equal(await evaluate(`${model}.form.sale_mode`),'consignment');
    assert.equal(await evaluate(`${model}.form.items[1].unit_price`),null);
    await command('Page.reload');
    await wait(`window.Alpine&&document.querySelector('.pos')&&${model}.recoveryRequired&&!${model}.busy`);
    assert.equal(await evaluate(`${model}.form.items.length`),2);
    await shot('escritorio-recuperacion');
    await evaluate(`${model}.recoveryChoice('continue')`);
    await evaluate(`${model}.editPrice(${model}.form.items[0])`);await delay(100);
    await evaluate(`${model}.priceInput='8.00';${model}.confirmPrice()`);
    await evaluate(`${model}.flushDraft()`);
    assert.equal(await evaluate(`${model}.form.items[0].entered_price`),'8.00');
    await evaluate(`${model}.suspendSale()`);
    assert.equal(await evaluate(`${model}.form.items.length`),0);
    await evaluate(`${model}.listSuspended()`);
    assert.equal(await evaluate(`${model}.suspendedDrafts.length`),1);
    await evaluate(`${model}.restoreSuspended(${model}.suspendedDrafts[0].uuid)`);
    assert.equal(await evaluate(`${model}.form.items[0].entered_price`),'8.00');
    await evaluate(`${model}.openPayment()`);await delay(100);
    await evaluate(`${model}.physicalConfirmed=true;${model}.confirmPayment()`);
    assert.equal(await evaluate(`${model}.selected?.receipt?.pricing_status`),'partial',await evaluate(`${model}.error`));
    const valuation=await evaluate(`(async()=>{const p=${model},op=p.selected.commercial_operations.find(o=>o.type==='delivery');const before=await(await fetch('/__fixture/evidence')).json();const d=(await p.api('/consignments/'+op.id)).data;const l=d.lines.find(l=>l.unit_price_cents==null);const result=await p.api('/consignments/'+op.id+'/prices','POST',{request_id:crypto.randomUUID(),revision:d.pricing_revision,reason:'Precio acordado en integración',items:[{id:l.id,unit_price:'12.50'}]});const after=await(await fetch('/__fixture/evidence')).json();return {before,after,status:result.data.pricing_status,known:result.data.amount_cents};})()`);
    assert.equal(valuation.status,'valued');assert.equal(valuation.known,2050);assert.equal(valuation.before.movements,valuation.after.movements);
    results.push({scenario:'POS completo HTTP: persistencia, recuperación, precio manual, suspensión, consignación y valoración',...valuation});
    for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await command('Page.navigate',{url:root+'/cashier'});await wait(`window.Alpine&&document.querySelector('.pos')&&${model}.draftReady&&!${model}.busy`);
      await evaluate(`(async()=>{if(${model}.selected)await ${model}.newSale();${model}.prefs.enabled=true;${model}.prefs.contrast=true;${model}.mobilePane='cart';})()`);await delay(150);
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' sin overflow');await shot(name+'-pos-accesible');
      await command('Page.navigate',{url:root+'/catalogo'});await wait(`document.readyState==='complete'&&document.querySelector('[data-public-add]')`);
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' catálogo sin overflow');await shot(name+'-catalogo');
      results.push({viewport:name,width,height,pos_accessible:true,public_catalog:true,no_horizontal_overflow:true});
    }
    await evaluate(`document.querySelector('[data-public-add]').click();location.hash='datos'`);
    await wait(`!document.querySelector('[data-shop-panel=datos]').hidden`);
    await evaluate(`const f=document.querySelector('[data-public-request]');f.elements.name.value='Solicitante de integración';f.elements.phone.value='3125559999';f.elements.email.value='browser@example.test';f.elements.address.value='Calle de prueba 123, Colima';f.elements.privacy_consent.checked=true;f.requestSubmit()`);
    await wait(`document.querySelector('[data-request-reference]').textContent.includes('SOL-')`);
    const final=await evaluate(`fetch('/__fixture/evidence').then(r=>r.json())`);assert.equal(final.requests,1);assert.equal(final.checkouts,1);assert.equal(final.movements,valuation.after.movements);
    await evaluate(`document.querySelector('[data-request-result]').scrollIntoView({block:'center'})`);await delay(100);
    await shot('telefono-solicitud-recibida');results.push({scenario:'Solicitud pública real por HTTP, sin movimientos ni ventas adicionales',...final});
    await writeFile(join(output,'resultados.json'),JSON.stringify({browser:'Chrome headless; tamaños emulados; servidor real Laravel con SQLite aislado y autenticación sintética solo en router de pruebas',results},null,2));
    console.log(JSON.stringify({status:'passed',results:results.length,output}));
} finally {
 socket?.close();browser.kill();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});
}
