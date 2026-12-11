import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run the isolated POS fixture, then seed-public-request-workspace.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve('docs/implementacion/M01-pedidos-venta-seguimiento/evidencia');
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
    const wait=async expr=>{for(let i=0;i<100;i++){if(await evaluate(expr))return;await delay(100);}throw Error('No se cumplió: '+expr);};
    const shot=async name=>{await evaluate('document.fonts.ready.then(()=>true)');const r=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(r.data,'base64'));};
    await command('Runtime.enable');
    await command('Emulation.setDeviceMetricsOverride',{width:1280,height:800,deviceScaleFactor:1,mobile:false});
    await command('Page.navigate',{url:root+'/catalogo'});await wait(`document.querySelector('[data-public-add]')&&document.readyState==='complete'`);
    assert.equal(await evaluate(`document.querySelector('[data-keep-public-cart]').checked`),false);
    await evaluate(`document.querySelector('[data-public-add]').click()`);assert.equal(await evaluate(`localStorage.getItem('psr.public.cart.1')`),null);
    // Filter navigation retains memory without storing a cart.
    await evaluate(`const s=document.querySelector('[name=tipo]');s.value=s.options[1].value;s.dispatchEvent(new Event('change'))`);await wait(`location.search.includes('tipo=')&&!document.querySelector('[data-catalog-browser]').hasAttribute('aria-busy')`);
    assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'1');assert.equal(await evaluate(`localStorage.getItem('psr.public.cart.1')`),null);
    await command('Page.reload');await wait(`document.querySelector('[data-public-add]')&&document.readyState==='complete'`);assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'0');
    await evaluate(`document.querySelector('[data-public-add]').click();const keep=document.querySelector('[data-keep-public-cart]');keep.checked=true;keep.dispatchEvent(new Event('change'))`);
    assert.ok(await evaluate(`!!localStorage.getItem('psr.public.cart.1')`));
    await command('Page.reload');await wait(`document.querySelector('[data-public-add]')&&document.readyState==='complete'`);assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'1');await evaluate(`location.hash='carrito'`);await shot('catalogo-guardado-explicito');
    await evaluate(`const keep=document.querySelector('[data-keep-public-cart]');keep.checked=false;keep.dispatchEvent(new Event('change'))`);assert.equal(await evaluate(`localStorage.getItem('psr.public.cart.1')`),null);
    // Public request edit is one save, no regulatory checklist required for capturing changes.
    await command('Page.navigate',{url:root+'/cashier/solicitudes#solicitud-1'});
    const state=`Alpine.$data(document.querySelector('.request-workspace'))`;
    await wait(`document.querySelector('.request-workspace')&&window.Alpine&&${state}.detail?.id===1&&!${state}.busy`);
    const tracking=await evaluate(`${state}.detail.tracking_url`);
    await evaluate(`${state}.startItems()`);await wait(`${state}.editingItems&&!${state}.productLoading`);
    await evaluate(`${state}.itemDraft=${state}.itemDraft.filter(l=>l.presentation_id===1);${state}.itemDraft[0].quantity='3'`);
    for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' sin overflow');await shot(name+'-editar-productos');
    }
    await evaluate(`${state}.saveItems()`);await wait(`!${state}.busy&&!${state}.editingItems&&${state}.detail.items.length===1`);
    assert.equal(await evaluate(`${state}.detail.items[0].subtotal`),'30.00');
    await evaluate(`${state}.checks.regulatory=true;${state}.review(${state}.primaryActions().find(a=>a.status==='confirmed'))`);await wait(`!${state}.busy&&${state}.detail.status==='confirmed'`);
    await evaluate(`${state}.review(${state}.primaryActions().find(a=>a.status==='preparing'))`);await wait(`!${state}.busy&&${state}.detail.status==='preparing'`);
    await evaluate(`${state}.review(${state}.primaryActions().find(a=>a.status==='ready'))`);await wait(`!${state}.busy&&${state}.detail.status==='ready'`);
    await evaluate(`${state}.review(${state}.primaryActions().find(a=>a.status==='completed'))`);
    const pos=`Alpine.$data(document.querySelector('.pos'))`;
    await wait(`location.pathname==='/cashier'&&window.Alpine&&document.querySelector('.pos')&&${pos}.draftReady&&!${pos}.busy&&${pos}.form.items.length===1`);
    assert.equal(await evaluate(`${pos}.keepCart`),false);assert.equal(await evaluate(`${pos}.form.items[0].count`),3);assert.equal(await evaluate(`${pos}.form.client_name`),'María González');
    assert.ok(await evaluate(`!location.search.includes('solicitud_venta')`),'Handoff consumido');await shot('telefono-venta-abierta');
    await evaluate(`${pos}.openPayment();${pos}.physicalConfirmed=true;${pos}.cashReceived='30.00';${pos}.confirmPayment()`);await wait(`${pos}.selected?.receipt&&!${pos}.busy`);
    assert.ok(await evaluate(`!!${pos}.selected.sale.id`),'Venta real confirmada');await shot('telefono-venta-confirmada');
    const request=await evaluate(`${pos}.api('/public-requests/1').then(r=>r.data)`);assert.equal(request.status,'completed');assert.equal(request.sale_confirmed,true);
    await command('Page.navigate',{url:tracking});await wait(`document.readyState==='complete'&&document.querySelector('.shop-tracking-status')`);
    assert.equal(await evaluate(`document.querySelector('.shop-tracking-status').textContent`),'Completada');assert.ok(await evaluate(`!document.body.textContent.includes('3125550030')&&!document.body.textContent.includes('solicitud0@example.test')`));await shot('telefono-seguimiento');
    await command('Emulation.setDeviceMetricsOverride',{width:1280,height:800,deviceScaleFactor:1,mobile:false});await shot('escritorio-seguimiento');
    // A normal POS cart stays in memory unless the administrator explicitly opts in.
    await command('Page.navigate',{url:root+'/cashier'});await wait(`window.Alpine&&document.querySelector('.pos')&&${pos}.draftReady&&!${pos}.busy`);
    await evaluate(`(async()=>{if(${pos}.selected)await ${pos}.newSale();await ${pos}.changeLocation(1);${pos}.add(${pos}.visibleProducts.find(p=>p.id===1));})()`);await wait(`${pos}.form.items.length===1&&!${pos}.busy`);
    assert.equal(await evaluate(`${pos}.keepCart`),false);
    await command('Page.reload');await wait(`window.Alpine&&document.querySelector('.pos')&&${pos}.draftReady&&!${pos}.busy`);assert.equal(await evaluate(`${pos}.form.items.length`),0);
    await evaluate(`(async()=>{if(${pos}.selected)await ${pos}.newSale();await ${pos}.changeLocation(1);${pos}.add(${pos}.visibleProducts.find(p=>p.id===1));${pos}.keepCart=true;await ${pos}.changeCartRetention();})()`);await wait(`!${pos}.busy&&${pos}.draftCreated`);
    await command('Page.reload');await wait(`window.Alpine&&document.querySelector('.pos')&&${pos}.draftReady&&!${pos}.busy`);assert.equal(await evaluate(`${pos}.form.items.length`),1);assert.equal(await evaluate(`${pos}.keepCart`),true);await shot('pos-guardado-explicito');
    results.push({scenario:'Carritos sin persistencia por defecto, check de administrador en ambos, filtros en memoria, edición, POS con venta real y seguimiento privado',passed:true});
    await writeFile(join(output,'resultados.json'),JSON.stringify({browser:'Chrome HTTP/CSRF y SQLite aislado',results},null,2));
    console.log(JSON.stringify({status:'passed',screenshots:10,output}));
} finally {socket?.close();browser.kill();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
