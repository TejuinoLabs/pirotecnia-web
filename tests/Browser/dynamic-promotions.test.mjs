import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run seed-dynamic-promotions.php against a new temporary SQLite, then serve-pos-improvements.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve(process.argv[3] || 'docs/implementacion/M01-catalogo-tienda/evidencia');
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

    const before=await (await fetch(root+'/__fixture/evidence')).json();
    for(const [name,width,height]of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
     await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
     await command('Page.navigate',{url:root+'/panel/promociones?edit=1'});
     await wait(`document.readyState==='complete'&&document.querySelector('[data-rule-builder] button')`);
     assert.ok(await evaluate(`document.querySelector('[name=name]').value.includes('Bienvenida en decoración')`));
     assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Administración sin desbordamiento horizontal');
     await shot(name+'-administracion');
     await evaluate(`document.querySelector('.promotion-editor').scrollIntoView()`);await shot(name+'-configuracion');
     await evaluate(`document.querySelector('[data-editor-step="1"]').click();document.querySelector('[data-rule-builder]').scrollIntoView()`);await shot(name+'-reglas');
     const count=await evaluate(`document.querySelectorAll('.promotion-editor .promo-rule-row').length`);
     await evaluate(`[...document.querySelectorAll('.promotion-editor [data-rule-builder] button')].find(b=>b.textContent==='Agregar condición').click()`);
     assert.equal(await evaluate(`document.querySelectorAll('.promotion-editor .promo-rule-row').length`),count+1);
     await command('Page.navigate',{url:root+'/panel/promociones?view=simulador'});await wait(`document.readyState==='complete'&&document.querySelector('[data-promotion-simulator]')`);
     await evaluate(`document.querySelector('[data-promotion-simulator]').scrollIntoView();document.querySelector('[data-promotion-simulator]').requestSubmit()`);
     await wait(`document.querySelector('[data-simulation-result]').textContent.includes('No cumple')`);
     await shot(name+'-simulador');
     await evaluate(`window.Alpine.$data(document.querySelector('.shell')).accessible=true`);
     await wait(`document.querySelector('.shell').dataset.navAccessible==='true'`);
     assert.ok(await evaluate(`parseFloat(getComputedStyle(document.querySelector('[data-promotion-simulator] button')).minHeight)>=52`));
     assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Accesibilidad sin desbordamiento');
     await shot(name+'-accesibilidad');
     await evaluate(`window.Alpine.$data(document.querySelector('.shell')).accessible=false`);

     await command('Page.navigate',{url:root+'/promociones'});
     await wait(`document.readyState==='complete'&&document.body.innerText.includes('Decora tu celebración')`);
     assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Página pública sin desbordamiento');
     assert.ok(await evaluate(`!document.body.innerText.includes('minimum_margin_bps')&&!document.body.innerText.includes('purchase_cost')`));
     await shot(name+'-publico');
     await command('Page.navigate',{url:root+'/'});await wait(`document.readyState==='complete'&&document.querySelector('[aria-label="Promociones disponibles"]')`);
     await evaluate(`document.querySelector('[aria-label="Promociones disponibles"]').scrollIntoView()`);await shot(name+'-landing');
     results.push({viewport:name,width,height,no_overflow:true,nested_rule_builder:true,simulator_explains_unverified_identity:true,public_privacy:true});
    }
    const after=await (await fetch(root+'/__fixture/evidence')).json();assert.deepEqual(after,before,'El simulador y las visitas no alteran ventas, solicitudes ni inventario');
    await writeFile(join(output,'resultados.json'),JSON.stringify({results,before,after},null,2));
    process.stdout.write('Promociones: 3 tamaños, constructor visual, simulación y publicación correctos.\n');
}finally{socket?.close();browser.kill('SIGTERM');await delay(250);await rm(profile,{recursive:true,force:true});}
