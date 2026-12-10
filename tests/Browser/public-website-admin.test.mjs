import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run php85 tests/Browser/render-public-website-admin.php first.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve('docs/implementacion/sitio-web-publico/evidencia/cms-v2/despues');
const profile = await mkdtemp(join(tmpdir(), 'psr-website-admin-chrome-'));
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
    const key=async(key,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key,code,windowsVirtualKeyCode:number,...(key==='Enter'&&type==='keyDown'?{text:'\r'}:{})});};
    for (const [name, width, height] of [['escritorio',1280,800], ['telefono',390,844], ['android',412,915], ['ipad-vertical',768,1024], ['ipad-horizontal',1024,768]]) {
      for(const scenario of ['gallery','errors','approved']) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await command('Page.navigate',{url:`file:///private/tmp/psr-website-admin-${scenario}.html`});
        for(let i=0;i<100;i++){if(await evaluate(`document.readyState==='complete'&&!!document.querySelector('.wc-actions')&&!!window.Alpine&&typeof window.websiteEditor==='function'`))break;await delay(100);}
        await evaluate(`Promise.race([document.fonts.ready,new Promise(r=>setTimeout(r,1500))])`);await delay(200);
        const state=await evaluate(`(()=>{const root=document.querySelector('.website-workspace'),form=document.querySelector('#website-editor'),nav=document.querySelector('[data-section-navigation]');return {width:innerWidth,scrollWidth:document.documentElement.scrollWidth,actionBarPosition:getComputedStyle(document.querySelector('.wc-actions')).position,navigationOpen:nav.open,hasStatusSelector:!!document.querySelector('#website-status'),fields:[...form.querySelectorAll('input:not([type=hidden]),textarea')].filter(e=>e.getClientRects().length).map(e=>({id:e.id,left:e.getBoundingClientRect().left,right:e.getBoundingClientRect().right})),inlineErrors:[...form.querySelectorAll('[aria-invalid=true]')].map(e=>({id:e.id,description:e.getAttribute('aria-describedby')})),errorLinks:[...root.querySelectorAll('[data-error-link]')].map(a=>({href:a.hash,target:!!document.querySelector(a.hash)}))}})()`);
        assert.equal(state.actionBarPosition,'fixed','Barra inferior persistente fuera del formulario');
        assert.equal(state.hasStatusSelector,false,'Estados separados de las acciones');
        assert.ok(state.scrollWidth<=width+1,`${scenario}/${name}: desbordamiento`);
        assert.ok(state.fields.every(f=>f.left>=-1&&f.right<=width+1),`${scenario}/${name}: campo fuera de pantalla`);
        assert.equal(state.navigationOpen,width>=1200,'Navegación adaptativa');
        const capture=async(suffix='')=>{const r=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,`${name}-${scenario}${suffix}.png`),Buffer.from(r.data,'base64'));};
        if(scenario==='errors') {
          assert.equal(state.inlineErrors.length,2);
          assert.ok(state.errorLinks.length===2&&state.errorLinks.every(l=>l.target),'Resumen apunta a los dos campos');
          await capture();
          await evaluate(`document.querySelector('[data-error-link]').click()`);await delay(100);
          assert.ok(await evaluate(`document.activeElement.id==='website-hero-title'`),'Enlace enfoca el campo incorrecto');
          assert.ok(await evaluate(`document.activeElement.getBoundingClientRect().bottom<=document.querySelector('.wc-actions').getBoundingClientRect().top`),'El foco no queda bajo la barra');
        } else if(scenario==='approved') {
          assert.ok(await evaluate(`document.querySelector('[value=publish]').getClientRects().length>0&&!document.querySelector('[value=publish]').disabled`),'La revisión aprobada permite publicar');
          assert.ok(await evaluate(`document.querySelector('#website-rights-confirmed').getClientRects().length===0&&!document.querySelector('#website-rights-confirmed').checked`),'No se pide otra confirmación para la misma revisión aprobada');
          await capture();
          await evaluate(`window.publishAction=null;document.querySelector('#website-editor').addEventListener('submit',e=>{e.preventDefault();window.publishAction=new FormData(e.target).get('action')},{once:true});document.querySelector('[value=publish]').click()`);await delay(100);
          assert.equal(await evaluate('publishAction'),'publish');
          await evaluate(`Alpine.$data(document.querySelector('.website-workspace')).submitting=false;const field=document.querySelector('#website-title');field.value+=' cambiado';field.dispatchEvent(new Event('input',{bubbles:true}))`);await delay(100);
          assert.ok(await evaluate(`document.querySelector('[value=publish]').getClientRects().length===0&&document.querySelector('#website-rights-confirmed').getClientRects().length>0&&!document.querySelector('#website-rights-confirmed').checked`),'Editar exige una confirmación nueva y oculta publicar');
          await capture('-cambios');
        } else {
          assert.ok(await evaluate(`document.querySelector('.wc-media-preview').complete&&document.querySelector('.wc-media-preview').naturalWidth>0`),'Medio privado del borrador cargado');
          assert.ok(await evaluate(`document.querySelector('[name=rights_confirmed]').checked===false`),'El consentimiento anterior no se marca automáticamente');
          await capture();
          await evaluate(`const e=document.querySelector('#website-title');e.focus();e.value+=' editado';e.dispatchEvent(new Event('input',{bubbles:true}));`);await delay(60);
          assert.ok(await evaluate(`Alpine.$data(document.querySelector('.website-workspace')).dirty`),'Estado de cambios pendientes');
          await evaluate(`window.explicitAction=null;document.querySelector('#website-editor').addEventListener('submit',e=>{e.preventDefault();window.explicitAction=new FormData(e.target).get('action')},{once:true});document.querySelector('.wc-actions button[value=approve]').click()`);await delay(100);
          assert.equal(await evaluate('explicitAction'),'approve','Se conserva la acción aunque se deshabilite el botón al enviar');
          await evaluate(`Alpine.$data(document.querySelector('.website-workspace')).submitting=false`);

          await command('Emulation.setDeviceMetricsOverride',{width:height,height:width,deviceScaleFactor:1,mobile:false});await delay(180);
          assert.ok(await evaluate(`document.querySelector('#website-title').value.endsWith(' editado')&&Alpine.$data(document.querySelector('.website-workspace')).dirty`),'Rotación conserva los datos sin guardar');
          assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Rotación sin desbordamiento');
          await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(180);
          if(width<1200){await evaluate(`document.querySelector('[data-section-navigation] summary').focus()`);await key('Enter','Enter',13);}
          await evaluate(`document.querySelector('[data-editor-navigation]').click()`);await delay(80);
          assert.ok(await evaluate(`document.querySelector('.wc-leave-dialog').open&&document.querySelector('.wc-leave-dialog').contains(document.activeElement)`),'Confirmación modal con foco');
          await capture('-salir');
          await key('Escape','Escape',27);await delay(60);
          assert.ok(await evaluate(`!document.querySelector('.wc-leave-dialog').open&&Alpine.$data(document.querySelector('.website-workspace')).dirty`),'Escape conserva la captura');
          await evaluate(`document.querySelector('[data-editor-navigation]').click();window.savedDraft=null;document.querySelector('#website-editor').addEventListener('submit',e=>{e.preventDefault();window.savedDraft=Object.fromEntries(new FormData(e.target))},{once:true});document.querySelector('.wc-dialog-actions .wc-button-primary').click()`);await delay(80);
          assert.ok(await evaluate(`savedDraft.action==='draft'&&savedDraft.return_section==='general'&&savedDraft.title.endsWith(' editado')`),'Guardar y continuar incluye captura y destino');
          await evaluate(`const m=Alpine.$data(document.querySelector('.website-workspace'));document.querySelector('.wc-leave-dialog').close();m.dirty=false;m.submitting=false`);
        }
        await evaluate(`Alpine.$data(document.querySelector('.website-workspace')).dirty=false`);
        const full=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true,clip:{x:0,y:0,width,height:await evaluate('document.documentElement.scrollHeight'),scale:1}});await writeFile(join(output,`${name}-${scenario}-completo.png`),Buffer.from(full.data,'base64'));
        results.push({viewport:name,scenario,...state,keyboard_and_preservation:true});
      }
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify({fixture:'Blade/Alpine reales, SQLite aislado, medios sintéticos; persistencia HTTP validada por PHPUnit, submit de navegación interceptado solo en prueba de navegador',browser:'Chrome headless; viewports emulados',results},null,2));
    console.log(JSON.stringify({viewports:5,scenarios:results.length,output,status:'passed'}));
} finally {
    socket?.close();browser.kill();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});
}
