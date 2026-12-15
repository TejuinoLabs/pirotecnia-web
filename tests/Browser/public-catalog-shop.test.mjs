import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run php85 tests/Browser/render-public-website-admin.php first.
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
    if(process.env.PSR_CHECK_INFORMATIONAL_ONLY==='1') {
      for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await command('Page.navigate',{url:root+'/catalogo'});await wait(`document.readyState==='complete'&&document.querySelector('.shop-product')`);
        assert.ok(await evaluate(`!document.querySelector('[data-public-add]')&&!document.querySelector('[data-public-request]')&&!document.querySelector('[data-open-cart]')`),'El catálogo regulado no ofrece adquisición ni carrito');
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Catálogo informativo sin overflow');
        await evaluate(`document.querySelector('[data-open-filters]').click()`);assert.ok(await evaluate(`document.querySelector('[data-filter-drawer]').open`));
        await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
        await wait(`!document.querySelector('[data-filter-drawer]').open`);await shot(name+'-informativo');
        results.push({viewport:name,width,height,informational:true,no_cart:true,filters_keyboard:true});
      }
      await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log('4 escenarios de catálogo regulado informativo aprobados.');
    } else if(process.env.PSR_CHECK_PAGINATION_ONLY==='1') {
      for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await command('Page.navigate',{url:root+'/catalogo'});await wait(`document.readyState==='complete'&&document.querySelector('.shop-pages [rel=next]')`);
        await evaluate(`document.querySelector('[data-public-add]').click();document.querySelector('.shop-pages [rel=next]').click()`);
        await wait(`location.search.includes('page=2')&&document.querySelector('.shop-page-position')?.textContent.includes('2 de 2')`);
        assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'1');
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Paginación sin overflow');
        assert.ok(await evaluate(`[...document.querySelectorAll('.shop-pages [aria-hidden]')].every(e=>e.getBoundingClientRect().height<=26&&e.getBoundingClientRect().width<=20)`),'Flechas compactas');
        await wait(`document.querySelector('[data-cart-feedback]').hidden`);
        await evaluate(`document.querySelector('.shop-pages').scrollIntoView({block:'center'})`);await delay(250);
        assert.ok(await evaluate(`(()=>{const r=document.querySelector('.shop-pages').getBoundingClientRect();return r.top>=0&&r.bottom<=innerHeight-80;})()`),'Paginación visible sobre el resumen fijo');await shot(name+'-paginacion');
        await evaluate(`document.querySelector('.shop-pages [rel=prev]').click()`);await wait(`document.querySelector('.shop-page-position')?.textContent.includes('1 de 2')`);
        assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'1');
      }
      console.log(JSON.stringify({status:'passed',pagination_viewports:4,cart_preserved:true}));
    } else {
    await command('Network.enable');
    await command('Page.navigate',{url:root+'/catalogo'});
    await wait(`document.querySelector('[data-public-add]')&&document.readyState==='complete'`);
    const before=await evaluate(`fetch('/__fixture/evidence').then(r=>r.json())`);
    await evaluate(`localStorage.removeItem('psr.public.cart');localStorage.removeItem('psr.public.cart.1');location.reload()`);
    await wait(`document.readyState==='complete'&&document.querySelector('[data-public-add]')`);
    assert.equal(await evaluate(`document.querySelector('[data-keep-public-cart]')`),null);
    // Enable shipping in the disposable fixture only, without touching operational settings.
    await evaluate(`(async()=>{const base='/inventory/operations/cashier/public-requests/configuration',headers={'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content};const d=(await(await fetch(base,{headers})).json()).data;const r=await fetch(base,{method:'PUT',headers,body:JSON.stringify({...d.configuration,revision:d.revision,delivery_enabled:true,origin_latitude:19.24,origin_longitude:-103.72,max_km:20,minimum_fee:'50.00',ranges:[{up_to_km:20,fee:'80.00'}]})});if(!r.ok)throw Error(await r.text());})()`);
    for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await command('Page.navigate',{url:root+'/catalogo'});await wait(`document.readyState==='complete'&&document.querySelector('[data-shop-panel=catalogo]')&&!document.querySelector('[data-shop-panel=catalogo]').hidden`);
      assert.ok(await evaluate(`!document.querySelector('.shop-steps')&&getComputedStyle(document.querySelector('[data-open-cart]')).borderTopWidth==='0px'`),'Tienda sin wizard y carrito como icono');
      assert.ok(await evaluate(`document.querySelector('[data-shop-panel=carrito]').hidden&&document.querySelector('[data-shop-panel=datos]').hidden`),'El catálogo no muestra formularios de checkout');
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' catálogo sin overflow');await shot(name+'-productos');
      await evaluate(`document.querySelector('[data-open-filters]').click()`);await wait(`document.querySelector('[data-filter-drawer]').open`);await delay(250);
      assert.ok(await evaluate(`(()=>{const r=document.querySelector('[data-filter-drawer]').getBoundingClientRect();return Math.abs(r.right-innerWidth)<2&&r.width<=innerWidth;})()`),name+' panel derecho adaptativo');await shot(name+'-panel-filtros');
      await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
      await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
      await wait(`!document.querySelector('[data-filter-drawer]').open`);
      await wait(`document.activeElement===document.querySelector('[data-open-filters]')`);

      if(name==='escritorio'){
        assert.equal(await evaluate(`document.querySelector('[data-keep-public-cart]')`),null);
        await evaluate(`document.querySelectorAll('[data-public-add]')[0].click();document.querySelectorAll('[data-public-add]')[1].click()`);
        assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'2');
        await evaluate(`document.querySelector('[data-open-filters]').click()`);await wait(`document.querySelector('[data-filter-drawer]').open`);await delay(250);await shot('escritorio-filtros-abiertos');
        await evaluate(`const s=document.querySelector('[name=tipo]');s.value=s.options[1].value;s.form.requestSubmit()`);
        await wait(`location.search.includes('tipo=')&&document.readyState==='complete'&&document.querySelectorAll('.shop-product').length===1`);
        assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'2','Filtrar conserva carrito');await shot('escritorio-filtrado');
        await evaluate(`document.querySelector('.shop-clear-filters').click()`);
        await wait(`!location.search&&document.readyState==='complete'&&document.querySelectorAll('.shop-product').length===2`);
        await evaluate(`document.querySelector('[data-open-filters]').click();(()=>{const priceFilters=document.querySelector('[data-catalog-filters]');priceFilters.elements.min_price.value='0';priceFilters.elements.max_price.value='10';priceFilters.requestSubmit()})()`);
        await wait(`location.search.includes('max_price=10')&&document.querySelectorAll('.shop-product').length===1`);
        assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'2','Filtrar por precio conserva carrito');await shot('escritorio-precio-filtrado');
        await evaluate(`document.querySelector('.shop-clear-filters').click()`);await wait(`!location.search&&document.querySelectorAll('.shop-product').length===2`);

      }
      await evaluate(`document.querySelector('[data-open-cart]').click()`);await wait(`!document.querySelector('[data-shop-panel=carrito]').hidden`);
      assert.equal(await evaluate(`document.querySelectorAll('.shop-cart-line').length`),2);
      if(name==='escritorio'){await evaluate(`const i=document.querySelector('.shop-quantity input');i.value='2';i.dispatchEvent(new Event('change',{bubbles:true}))`);assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'3');}
      assert.ok(await evaluate(`document.querySelector('[data-cart-summary]').textContent.includes('20.00')&&document.querySelector('[data-cart-summary]').textContent.includes('pendiente')`),'Conserva importe conocido y pendiente separados');
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' carrito sin overflow');await shot(name+'-carrito');
      await evaluate(`document.querySelector('[data-checkout-link]').click()`);await wait(`!document.querySelector('[data-shop-panel=datos]').hidden`);
      await evaluate(`const f=document.querySelector('[data-public-request]');f.elements.name.value='Solicitante de prueba';f.elements.phone.value='3125551234';f.elements.email.value='tienda@example.test';f.elements.address.value='Calle de prueba 123, Colima';f.elements.privacy_consent.checked=true;location.hash='carrito'`);
      await wait(`!document.querySelector('[data-shop-panel=carrito]').hidden`);
      await evaluate(`location.hash='datos'`);await wait(`!document.querySelector('[data-shop-panel=datos]').hidden`);
      assert.ok(await evaluate(`document.querySelector('[data-cart-feedback]').hidden`),'No se superpone un aviso antiguo al formulario');
      assert.equal(await evaluate(`document.querySelector('[data-public-request]').elements.email.value`),'tienda@example.test','Volver al carrito conserva datos');
      assert.ok(await evaluate(`document.querySelector('[data-public-request]').elements.delivery.checked`),'Envío solicitado por defecto cuando está habilitado');
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' datos sin overflow');await shot(name+'-datos');
      results.push({viewport:name,width,height,stages:3,no_overflow:true,persisted_cart:true,back_preserves_contact:true});
    }
    await command('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0});
    const reference=await evaluate(`document.querySelector('[data-public-request]').elements.request_id.value`);
    await evaluate(`document.querySelector('[data-public-request]').requestSubmit()`);
    await wait(`!document.querySelector('[data-request-error]').hidden`);
    assert.ok(await evaluate(`document.querySelector('[data-request-error]').textContent.includes('Conservamos tu carrito')`));
    assert.equal(await evaluate(`document.querySelector('[data-public-request]').elements.email.value`),'tienda@example.test');
    await command('Network.emulateNetworkConditions',{offline:false,latency:0,downloadThroughput:-1,uploadThroughput:-1});
    assert.equal(await evaluate(`document.querySelector('[data-public-request]').elements.request_id.value`),reference);
    await evaluate(`document.querySelector('[data-public-request]').requestSubmit()`);
    await wait(`!document.querySelector('[data-shop-panel=confirmacion]').hidden&&document.querySelector('[data-request-reference]').textContent.includes('SOL-')`);
    assert.ok(await evaluate(`(()=>{const r=document.querySelector('[data-copy-tracking]').getBoundingClientRect();return r.height>=48&&r.top>=0&&r.bottom<=innerHeight;})()`),'Copiar enlace visible al confirmar en móvil');
    await shot('telefono-confirmacion');
    assert.ok(await evaluate(`!document.querySelector('[data-tracking-link]').hidden&&document.querySelector('[data-tracking-link]').href.includes('/pedido/')`),'Enlace de seguimiento disponible al cliente');
    assert.ok(await evaluate(`document.querySelector('[data-shop-panel=confirmacion]').textContent.includes('Es importante conservarlo para dar seguimiento o actualizar tu pedido')`),'Aviso de conservar enlace tras enviar');
    await evaluate(`Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async value=>{window.__copiedTracking=value;}}});document.querySelector('[data-copy-tracking]').click()`);
    await wait(`document.querySelector('[data-copy-tracking-status]').textContent.includes('copiado')`);
    assert.equal(await evaluate(`window.__copiedTracking`),await evaluate(`document.querySelector('[data-tracking-link]').href`),'Copia exactamente el enlace de esta solicitud');
    await evaluate(`navigator.clipboard.writeText=async()=>{throw Error('clipboard denied')};document.querySelector('[data-copy-tracking]').click()`);
    await wait(`!document.querySelector('[data-copy-tracking-fallback]').hidden`);
    assert.equal(await evaluate(`document.querySelector('[data-copy-tracking-value]').value`),await evaluate(`document.querySelector('[data-tracking-link]').href`));
    assert.ok(await evaluate(`document.querySelector('[data-copy-tracking-status]').textContent.includes('Tu solicitud ya se envió')`),'Fallo de portapapeles no se confunde con fallo de envío');
    assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Enlace largo no desborda en móvil');
    await shot('telefono-confirmacion-copia-manual');

    assert.equal(await evaluate(`document.querySelector('[data-keep-public-cart]')`),null,'Guardado automático sin casilla');
    assert.equal(await evaluate(`document.querySelector('[data-cart-count]').textContent`),'0');
    const after=await evaluate(`fetch('/__fixture/evidence').then(r=>r.json())`);assert.equal(after.requests,before.requests+1);assert.equal(after.movements,before.movements);assert.equal(after.sales,before.sales);
    results.push({scenario:'Error de red conserva datos y UUID; reintento real crea una solicitud sin venta ni inventario',before,after});
    await command('Emulation.setDeviceMetricsOverride',{width:1280,height:800,deviceScaleFactor:1,mobile:false});
    await command('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'dark'}]});
    await command('Page.navigate',{url:root+'/catalogo'});await wait(`document.readyState==='complete'&&document.querySelector('[data-public-add]')`);await shot('escritorio-oscuro');
    await writeFile(join(output,'resultados.json'),JSON.stringify({browser:'Chrome; Laravel HTTP real, sesión/CSRF real y SQLite aislado, usuarios sintéticos únicamente en fixture; sin datos operativos',results},null,2));
    console.log(JSON.stringify({status:'passed',viewports:4,stages:3,screenshots:22,output}));
    }
} finally {socket?.close();browser.kill();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
