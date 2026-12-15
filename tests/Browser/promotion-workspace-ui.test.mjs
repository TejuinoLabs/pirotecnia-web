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

    const before=await (await fetch(root+'/__fixture/evidence')).json();
    const navigate=async path=>{await command('Page.navigate',{url:root+path});await wait(`document.readyState==='complete'&&document.querySelector('[data-promotion-workspace]')`);await delay(150);};
    const layout=async()=>{assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Sin desbordamiento horizontal');};
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad-horizontal',1180,820],['ipad',768,1024],['movil',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      for(const screen of ['resumen','promociones','segmentos','grupos','simulador','resultados','auditoria']) {
        await navigate('/panel/promociones?view='+screen+(screen==='auditoria'?'&edit=1':''));
        assert.equal(await evaluate(`document.querySelector('[data-promotion-workspace]').dataset.screen`),screen);
        assert.equal(await evaluate(`!!document.querySelector('[data-promotion-editor]')`),false,'Editor ausente en las demás pantallas');
        if(screen==='segmentos')await evaluate(`document.querySelector('.promo-segment-form [data-rule-builder] button').click()`);
        if(screen==='simulador'){
          await evaluate(`document.querySelector('[data-promotion-simulator]').requestSubmit()`);
          await wait(`document.querySelector('[data-simulation-result]').textContent.includes('No cumple')`);
          assert.ok(await evaluate(`document.querySelector('[data-simulation-result]').textContent.includes('Ahorro estimado')`));
        }
        if(screen==='promociones'){
          await evaluate(`{const input=document.querySelector('[data-promotion-search]');input.value='inexistente';input.dispatchEvent(new Event('input'));}`);
          assert.ok(await evaluate(`!document.querySelector('[data-promotion-no-results]').hidden`));
          await evaluate(`{const input=document.querySelector('[data-promotion-search]');input.value='';input.dispatchEvent(new Event('input'));}`);
        }
        await layout();await shot(name+'-'+screen);
      }
      await navigate('/panel/promociones?view=nueva');
      await wait(`document.querySelectorAll('[data-editor-panel][hidden]').length===4`);
      assert.ok(await evaluate(`document.querySelector('[data-editor-save]').hidden`));
      await evaluate(`document.querySelector('[data-editor-next]').click()`);
      assert.ok(await evaluate(`!document.querySelector('[data-editor-panel="0"]').hidden`),'Requeridos mantienen el paso');
      await evaluate(`{const form=document.querySelector('[data-promotion-editor]');form.elements.namedItem('name').value='Campaña de prueba visual';form.elements.namedItem('configuration[title]').value='Una celebración especial';}`);
      for(let step=0;step<5;step++){
        assert.ok(await evaluate(`!document.querySelector('[data-editor-panel="${step}"]').hidden`));
        if(step===2)await evaluate(`document.querySelector('[data-product-option] input').click()`);
        await layout();await shot(name+'-paso-'+(step+1));
        if(step<4)await evaluate(`document.querySelector('[data-editor-next]').click()`);
      }
      assert.ok(await evaluate(`document.querySelector('[data-promotion-summary]').textContent.includes('Campaña de prueba visual')`));
      assert.ok(await evaluate(`document.querySelector('[data-preview-title]').textContent==='Una celebración especial'`));
      await evaluate(`document.querySelector('[data-editor-prev]').click();document.querySelector('[data-editor-prev]').click();document.querySelector('[data-editor-prev]').click();document.querySelector('[data-editor-prev]').click()`);
      assert.equal(await evaluate(`document.querySelector('[name=name]').value`),'Campaña de prueba visual');
      await navigate('/panel/promociones?edit=1');
      await wait(`document.querySelectorAll('[data-editor-panel][hidden]').length===4`);
      await evaluate(`document.querySelector('[data-editor-step="3"]').click()`);
      assert.ok(await evaluate(`!document.querySelector('[data-editor-panel="3"]').hidden`),'Edición accede directamente por secciones');
      assert.ok(await evaluate(`!document.querySelector('[data-editor-save]').hidden`));
      assert.ok(await evaluate(`[...document.querySelectorAll('[data-editor-step]')].every(button=>parseFloat(getComputedStyle(button).fontSize)>0)`),'La edición mantiene etiquetas legibles en todas las secciones');
      await shot(name+'-edicion');
      await evaluate(`window.Alpine.$data(document.querySelector('.shell')).accessible=true`);
      await wait(`document.querySelector('.shell').dataset.navAccessible==='true'`);await layout();
      assert.ok(await evaluate(`parseFloat(getComputedStyle(document.querySelector('[data-editor-next]')).minHeight)>=52`));
      await shot(name+'-baja-vision');
      await evaluate(`window.Alpine.$data(document.querySelector('.shell')).accessible=false`);
      results.push({viewport:name,width,height,separate_screens:true,wizard_steps:5,values_preserved:true,required_feedback:true,direct_edit:true,simulation:true,search:true,no_overflow:true,low_vision:true});
    }
    await navigate('/panel/promociones?edit=1');
    await wait(`document.querySelectorAll('[data-editor-panel][hidden]').length===4`);
    await evaluate(`window.__lookupDone=0;window.__lookupFetch=window.fetch;window.fetch=async(...args)=>{try{return await window.__lookupFetch(...args);}finally{if(String(args[0]).includes('q='))window.__lookupDone++;}};document.querySelector('[data-editor-step="2"]').click();window.__selectedProducts=[...new FormData(document.querySelector('[data-promotion-editor]')).getAll('configuration[product_ids][]')];{const input=document.querySelector('[data-product-filter]');input.value='sin-coincidencias-123';input.dispatchEvent(new Event('input'));}`);
    await wait(`window.__lookupDone===1&&!document.querySelector('.promo-product-options').hasAttribute('aria-busy')`);
    assert.deepEqual(await evaluate(`[...new FormData(document.querySelector('[data-promotion-editor]')).getAll('configuration[product_ids][]')]`),await evaluate(`window.__selectedProducts`),'La búsqueda sin coincidencias conserva los artículos seleccionados');
    await evaluate(`window.fetch=window.__lookupFetch`);
    const saved=await evaluate(`(async()=>{const form=document.querySelector('[data-promotion-editor]');const data=new FormData(form);const previous=Number(data.get('version'));const response=await fetch(form.action,{method:'POST',body:data,credentials:'same-origin'});const html=await response.text();return {ok:response.ok,url:response.url,previous,version:new DOMParser().parseFromString(html,'text/html').querySelector('[name=version]')?.value};})()`);
    assert.ok(saved.ok);assert.ok(saved.url.includes('edit=1'));assert.equal(Number(saved.version),saved.previous+1,'La edición conserva los campos y la versión se guarda por la operación existente');
    const after=await (await fetch(root+'/__fixture/evidence')).json();assert.deepEqual(after,before);
    await writeFile(join(output,'redesign-resultados.json'),JSON.stringify({results,before,after},null,2));
    process.stdout.write('Rediseño: 7 pantallas, 5 pasos y edición en 4 tamaños; operaciones sin cambios.\n');
} finally {socket?.close();browser.kill('SIGTERM');await delay(250);await rm(profile,{recursive:true,force:true});}
