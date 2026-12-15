import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run seed-pos-promotion-code.php against a new temporary SQLite, then serve-pos-improvements.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve(process.argv[3] || '/private/tmp/psr-explicit-public-code');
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
    await command('Page.addScriptToEvaluateOnNewDocument',{source:`
      window.__promoCalls=[];window.__promoCompleted=0;window.__orderCalls=[];
      const originalFetch=window.fetch.bind(window);
      window.fetch=async(url,options={})=>{
        if(String(url).includes('/catalogo/solicitudes')){window.__orderCalls.push(JSON.parse(options.body));return new Response(JSON.stringify({message:'Envío interceptado en prueba'}),{status:422,headers:{'Content-Type':'application/json'}});}
        if(!String(url).includes('/promociones/estimar'))return originalFetch(url,options);
        const body=JSON.parse(options.body),hold=window.__holdCode===body.code?900:0;
        window.__promoCalls.push(body);const response=await originalFetch(url,options);
        if(hold)await new Promise(resolve=>setTimeout(resolve,hold));
        window.__promoCompleted++;return response;
      };`});
    const before=await (await fetch(root+'/__fixture/evidence')).json();
    await command('Page.navigate',{url:root+'/catalogo'});
    await wait(`document.readyState==='complete'&&document.querySelector('[data-public-add]')`);
    await evaluate(`document.querySelector('[data-public-add]').click();location.hash='carrito';document.querySelector('[data-promotion-summary] details').open=true;`);
    await wait(`window.__promoCompleted>0&&document.querySelector('.shop-card-total').textContent.includes('$10.00')`);
    await delay(600);
    const count=await evaluate(`window.__promoCalls.length`);
    const type=async value=>evaluate(`{const input=document.querySelector('[data-promotion-code]');input.value=${JSON.stringify(value)};input.dispatchEvent(new Event('input',{bubbles:true}));}`);
    const click=()=>evaluate(`document.querySelector('[data-apply-promotion]').click()`);
    const enter=async()=>{
      await evaluate(`document.querySelector('[data-promotion-code]').focus()`);
      await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Enter',code:'Enter',windowsVirtualKeyCode:13});
      await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Enter',code:'Enter',windowsVirtualKeyCode:13});
    };
    await type('DECORA10');await delay(650);
    assert.equal(await evaluate(`window.__promoCalls.length`),count,'Escribir no consulta promociones');
    assert.ok(await evaluate(`document.querySelector('.shop-card-total').textContent.includes('$10.00')`));
    await enter();await wait(`document.querySelector('[data-promotion-code-status]').textContent.includes('Promoción aplicada')`);
    assert.equal(await evaluate(`window.__promoCalls.at(-1).code`),'DECORA10');
    assert.equal(await evaluate(`window.__orderCalls.length`),0,'Enter no envía el pedido');
    assert.ok(await evaluate(`document.querySelector('.shop-card-total').textContent.includes('$9.00')`));
    const confirmedCount=await evaluate(`window.__promoCalls.length`);
    await type('OTRO');await delay(650);
    assert.equal(await evaluate(`window.__promoCalls.length`),confirmedCount);
    assert.ok(await evaluate(`document.querySelector('.shop-card-total').textContent.includes('$9.00')`),'Editar conserva el descuento confirmado');
    await evaluate(`document.querySelector('.shop-quantity button:last-child').click()`);
    await wait(`document.querySelector('.shop-card-total').textContent.includes('$18.00')`);
    assert.equal(await evaluate(`window.__promoCalls.at(-1).code`),'DECORA10','Cambiar cantidad usa el último código confirmado');
    await click();await wait(`document.querySelector('[data-promotion-code]').getAttribute('aria-invalid')==='true'`);
    assert.ok(await evaluate(`document.querySelector('[data-promotion-code-status]').textContent.includes('no cumple')`));
    assert.ok(await evaluate(`document.querySelector('.shop-card-total').textContent.includes('$20.00')`));
    await type('DECORA10');await click();await wait(`document.querySelector('[data-promotion-code-status]').textContent.includes('Promoción aplicada')`);
    // Submit the real form with a different, unconfirmed draft code. The network boundary is intercepted.
    await type('SINCONFIRMAR');
    await evaluate(`{location.hash='datos';const form=document.querySelector('[data-public-request]');form.elements.name.value='Cliente de prueba';form.elements.phone.value='3125550011';form.elements.address.value='Domicilio sintético';form.elements.privacy_consent.checked=true;form.requestSubmit(form.querySelector('[type=submit]'));}`);
    await wait(`window.__orderCalls.length===1&&!document.querySelector('[data-public-request]').hasAttribute('aria-busy')`);
    assert.equal(await evaluate(`window.__orderCalls[0].promotion_code`),'DECORA10','Enviar conserva el código confirmado');
    await evaluate(`location.hash='carrito'`);
    await type('');await click();await wait(`document.querySelector('[data-promotion-code-status]').textContent.includes('Sin código')`);
    assert.equal(await evaluate(`window.__promoCalls.at(-1).code`),'');
    assert.ok(await evaluate(`document.querySelector('.shop-card-total').textContent.includes('$20.00')`));
    // A delayed valid response must not overwrite a more recent rejected-code response.
    await evaluate(`window.__holdCode='DECORA10'`);const previousCount=await evaluate(`window.__promoCalls.length`);
    await type('DECORA10');await click();await wait(`window.__promoCalls.length>${previousCount}`);
    await type('OTRO');await enter();await wait(`document.querySelector('[data-promotion-code]').getAttribute('aria-invalid')==='true'`);await delay(1000);
    assert.ok(await evaluate(`document.querySelector('.shop-card-total').textContent.includes('$20.00')`));
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await evaluate(`document.querySelector('[data-promotion-code]').scrollIntoView({block:'center'})`);await delay(100);
      assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Sin desbordamiento '+name);
      assert.ok(await evaluate(`document.querySelector('[data-apply-promotion]').getBoundingClientRect().height>=48`));
      await shot('codigo-'+name);
    }
    const after=await (await fetch(root+'/__fixture/evidence')).json();assert.deepEqual(after,before);
    console.log('OK: escritura sin consultas; Enter y botón; código confirmado al cambiar cantidades y enviar; borrado explícito; rechazo y respuestas fuera de orden; escritorio/iPad/móvil; sin efectos operativos.');
} finally {socket?.close();browser.kill('SIGTERM');await delay(250);await rm(profile,{recursive:true,force:true});}
