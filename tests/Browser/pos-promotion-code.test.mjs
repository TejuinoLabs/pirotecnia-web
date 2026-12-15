import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run seed-dynamic-promotions.php against a new temporary SQLite, then serve-pos-improvements.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve(process.argv[3] || 'docs/promociones/redesign-evidencia');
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
    const root=process.argv[2] || 'http://127.0.0.1:8797';
    const wait=async expr=>{for(let i=0;i<100;i++){if(await evaluate(expr))return;await delay(100);}throw Error('No se cumplió: '+expr);};
    const shot=async name=>{const r=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(r.data,'base64'));};

    const model=`Alpine.$data(document.querySelector('.pos'))`;
    const before=await (await fetch(root+'/__fixture/evidence')).json();
    await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await command('Page.navigate',{url:root+'/cashier'});
    await wait(`window.Alpine&&document.querySelector('.pos')&&${model}.draftReady&&${model}.context&&!${model}.busy`);
    await evaluate(`window.confirm=()=>true;${model}.changeLocation(1)`);
    await wait(`${model}.visibleProducts.length===2&&!${model}.locked`);
    await evaluate(`${model}.add(${model}.visibleProducts.find(p=>p.id===1))`);
    await wait(`${model}.form.items.length===1&&!${model}.locked`);
    assert.equal(await evaluate(`${model}.keepCart`),false);
    await evaluate(`{const input=document.querySelector('#pos-promotion-code');input.value='DECORA10';input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',bubbles:true,cancelable:true}));}`);
    await wait(`${model}.promotionFeedback?.status==='applied'&&!${model}.promotionApplying`);
    assert.equal(await evaluate(`String(${model}.cartSubtotal)`),'1000');
    assert.equal(await evaluate(`String(${model}.cartDiscount)`),'100');
    assert.equal(await evaluate(`String(${model}.total)`),'900');
    assert.equal(await evaluate(`${model}.keepCart`),false);
    assert.ok(await evaluate(`document.querySelector('.pos-applied-promotions').textContent.includes('Bienvenida en decoración · 10% de descuento')`));
    assert.equal(await evaluate(`getComputedStyle(document.querySelector('.pos-applied-promotions')).color`),'rgb(169, 233, 207)');
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        if(width<1000)await evaluate(`${model}.mobilePane='cart'`);
        await evaluate(`document.querySelector('#pos-promotion-code').scrollIntoView({block:'center'})`);
        await delay(100);
        if(width===390)assert.ok(await evaluate(`document.querySelector('[data-pos-total]').getBoundingClientRect().bottom<=document.querySelector('.mobile-switch').getBoundingClientRect().top+1`),'El total queda visible sobre la navegación móvil');
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));await shot(name+'-codigo-aplicado');
    }
    await evaluate(`{const input=document.querySelector('#pos-promotion-code');input.value='INCORRECTO';input.dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('.pos-promotion-entry button').click();}`);
    await wait(`${model}.promotionFeedback?.status==='rejected'&&!${model}.promotionApplying`);
    assert.equal(await evaluate(`String(${model}.total)`),'1000');
    assert.equal(await evaluate(`String(${model}.cartDiscount)`),'0');
    assert.equal(await evaluate(`${model}.appliedPromotions().length`),0);
    assert.ok(await evaluate(`document.querySelector('#pos-promotion-feedback').textContent.includes('no es válido')`));await shot('movil-codigo-rechazado');
    const after=await (await fetch(root+'/__fixture/evidence')).json();assert.deepEqual(after,before,'Aplicar promociones no cobra ni modifica inventario');
    await writeFile(join(output,'pos-codigo-resultados.json'),JSON.stringify({enter:true,apply_button:true,keep_cart:false,subtotal_cents:1000,discount_cents:100,total_cents:900,invalid_total_cents:1000,before,after},null,2));
    process.stdout.write('POS: Enter y botón aplican; subtotal 1000, descuento 100, total 900; código inválido muestra mensaje y total 1000.\n');
} finally {socket?.close();browser.kill('SIGTERM');await delay(250);await rm(profile,{recursive:true,force:true});}
