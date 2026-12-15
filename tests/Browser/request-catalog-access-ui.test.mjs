import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run seed-request-catalog-access.php against a new temporary SQLite, then serve-pos-improvements.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve(process.argv[3] || '/private/tmp/psr-family-evidence');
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

    const fixture=JSON.parse(await readFile(process.env.PSR_FIXTURE_DB+'.json','utf8'));
    const before=await (await fetch(root+'/__fixture/evidence')).json();
    const model=`Alpine.$data(document.querySelector('.request-workspace'))`;
    const navigate=async path=>{await command('Page.navigate',{url:root+path});await wait(`document.readyState==='complete'`);};
    await navigate('/cashier/solicitudes#solicitud-'+fixture.id);
    await wait(`${model}.detail?.id===${fixture.id}&&!${model}.busy`);
    await evaluate(`Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim()==='Configurar familias').click()`);
    await wait(`${model}.familyAccess!==null&&!${model}.busy`);
    const selected=await evaluate(`document.querySelector('.rq-family-options input[value="${fixture.family}"]').checked`);
    if(!selected){
      await evaluate(`document.querySelector('.rq-family-options input[value="${fixture.family}"]').click()`);
      await wait(`${model}.familyAccessDirty()`);
      await evaluate(`Array.from(document.querySelectorAll('button')).find(b=>b.textContent.trim()==='Guardar familias').click()`);
      await wait(`!${model}.busy&&!${model}.familyAccessDirty()&&${model}.message.includes('Familias actualizadas')`);
    }
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await evaluate(`document.querySelector('.rq-family-access').scrollIntoView({block:'center'})`);
      await delay(100);
      assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Panel sin desbordamiento '+name);
      await shot('familias-'+name);
    }
    await navigate('/catalogo');await wait(`document.querySelector('.shop-revision-banner')`);
    assert.ok(await evaluate(`document.body.textContent.includes('Tienes familias adicionales habilitadas')`));
    assert.equal(await evaluate(`document.body.textContent.includes('Accesorio exclusivo de prueba')`),false);
    await navigate('/catalogo?pedido='+fixture.id);await wait(`document.body.textContent.includes('Accesorio exclusivo de prueba')`);
    assert.ok(await evaluate(`document.body.textContent.includes('Volver a enviar solicitud')`));
    await shot('catalogo-cuenta-movil');
    await navigate('/catalogo?solicitud='+encodeURIComponent(fixture.token));await wait(`document.body.textContent.includes('Accesorio exclusivo de prueba')`);
    assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
    await shot('catalogo-enlace-movil');
    const privateCard=`Array.from(document.querySelectorAll('.shop-product')).find(card=>card.textContent.includes('Accesorio exclusivo de prueba'))`;
    await wait(`document.querySelector('[data-draft-save-status]').textContent.includes('Borrador guardado')`);
    await evaluate(`${privateCard}.querySelector('[data-public-add]').click()`);
    await wait(`${privateCard}.querySelector('[data-public-quantity]').textContent==='1'`);
    await wait(`document.querySelector('[data-draft-save-status]').textContent.includes('Borrador guardado')`);
    await command('Page.reload');
    await wait(`document.readyState==='complete'&&${privateCard}?.querySelector('[data-public-quantity]')?.textContent==='1'`);
    assert.ok(await evaluate(`${privateCard}.querySelector('[data-public-add]').hidden`),'Producto privado conservado al recargar');
    const after=await (await fetch(root+'/__fixture/evidence')).json();
    assert.deepEqual(after,before,'Sin cambios en ventas, inventario o solicitudes');
    console.log('OK: selección y guardado reales, escritorio/iPad/móvil, acceso por cuenta y enlace, agregar producto privado y recuperar borrador, aislamiento del catálogo general y sin efectos operativos.');
} finally {
    socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});
}
