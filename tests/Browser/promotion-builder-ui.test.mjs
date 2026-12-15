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

    const layoutGroups=async()=>assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
    const before=await (await fetch(root+'/__fixture/evidence')).json();
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await command('Page.navigate',{url:root+'/panel/promociones?view=segmentos'});
      await wait(`document.readyState==='complete'&&document.querySelector('.promo-segment-form [data-rule-builder] button')`);
      await evaluate(`document.querySelector('.promo-segment-form [data-rule-builder] button').click()`);
      await wait(`document.querySelector('.promo-segment-form .promo-rule-row')`);
      const assertLayout=async()=>{
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Sin desbordamiento horizontal');
        assert.ok(await evaluate(`(()=>{const root=document.querySelector('.promo-audience-section');return [...root.querySelectorAll('input,select')].filter(e=>e.getBoundingClientRect().width>0).every(e=>e.getBoundingClientRect().width<=e.parentElement.getBoundingClientRect().width+1);})()`),'Los controles caben en su campo');
        assert.ok(await evaluate(`(()=>{for(const row of document.querySelectorAll('.promo-segment-form .promo-rule-row')){const boxes=[...row.children].map(e=>e.getBoundingClientRect()).filter(r=>r.width>0&&r.height>0);for(let i=0;i<boxes.length;i++)for(let j=i+1;j<boxes.length;j++){const a=boxes[i],b=boxes[j];if(Math.min(a.right,b.right)-Math.max(a.left,b.left)>1&&Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>1)return false;}}return true;})()`),'Las columnas y botones no se superponen');
        assert.ok(await evaluate(`[...document.querySelectorAll('.promo-rule-remove')].filter(e=>e.getBoundingClientRect().height>0).every(e=>e.getBoundingClientRect().height<=64)`),'Botones de quitar compactos');
      };
      await assertLayout();
      await evaluate(`document.querySelector('.promo-audience-section').scrollIntoView()`);await shot(name+'-segmentos');
      await evaluate(`document.querySelector('.promo-segment-form [data-rule-builder]').scrollIntoView()`);await shot(name+'-constructor');
      assert.equal(await evaluate(`document.querySelector('.promo-segment-form .promo-value-control').type`),'number');
      await evaluate(`[...document.querySelectorAll('.promo-segment-form .promo-rule-actions button')].find(e=>e.textContent==='Agregar grupo').click()`);
      await evaluate(`{const fields=document.querySelectorAll('.promo-segment-form [aria-label="Campo"]');const field=fields[fields.length-1];field.value='account_status';field.dispatchEvent(new Event('change',{bubbles:true}));}`);
      assert.equal(await evaluate(`document.querySelectorAll('.promo-segment-form .promo-rule-row')[1].querySelector('.promo-value-control option').textContent`),'Invitado');
      assert.ok(await evaluate(`document.querySelectorAll('.promo-segment-form .promo-rule-row')[1].querySelector('[aria-label="Período en días"]').disabled`));
      assert.ok(await evaluate(`JSON.parse(document.querySelector('.promo-segment-form [name="conditions"]').value).rules[1].rules[0].value==='guest'`));
      await assertLayout();await shot(name+'-subgrupo');
      await evaluate(`{const buttons=[...document.querySelectorAll('.promo-segment-form .promo-rule-children > .promo-rule-group > .promo-rule-actions button')].filter(e=>e.textContent==='Quitar grupo');buttons[0].click();}`);
      await evaluate(`{const op=document.querySelector('.promo-segment-form [aria-label="Comparación"]');op.value='between';op.dispatchEvent(new Event('change',{bubbles:true}));const inputs=document.querySelectorAll('.promo-segment-form .promo-value-control');[1,5].forEach((n,i)=>{inputs[i].value=n;inputs[i].dispatchEvent(new Event('input',{bubbles:true}));});}`);
      assert.deepEqual(await evaluate(`JSON.parse(document.querySelector('.promo-segment-form [name="conditions"]').value).rules[0].value`),[1,5]);
      await evaluate(`{const field=document.querySelector('.promo-segment-form [aria-label="Campo"]');field.value='last_eligible_purchase';field.dispatchEvent(new Event('change',{bubbles:true}));}`);
      assert.equal(await evaluate(`document.querySelector('.promo-segment-form .promo-value-control').type`),'date');
      await evaluate(`{const field=document.querySelector('.promo-segment-form [aria-label="Campo"]');field.value='completed_eligible_online_purchases';field.dispatchEvent(new Event('change',{bubbles:true}));}`);
      await evaluate(`window.Alpine.$data(document.querySelector('.shell')).accessible=true`);
      await wait(`document.querySelector('.shell').dataset.navAccessible==='true'`);
      await assertLayout();await evaluate(`document.querySelector('.promo-segment-form [data-rule-builder]').scrollIntoView()`);await shot(name+'-baja-vision');
      await evaluate(`window.Alpine.$data(document.querySelector('.shell')).accessible=false;document.documentElement.style.fontSize='150%'`);
      await assertLayout();await evaluate(`document.querySelector('.promo-segment-form [data-rule-builder]').scrollIntoView()`);await shot(name+'-texto-grande');
      await evaluate(`document.documentElement.style.fontSize=''`);
      await evaluate(`[...document.querySelectorAll('.promo-segment-form .promo-rule-actions button')].find(e=>e.textContent==='Quitar grupo').click();document.querySelector('.promo-segment-form [name="name"]').value='Segmento de prueba';document.querySelector('.promo-segment-form').requestSubmit()`);
      assert.ok(await evaluate(`document.querySelector('.promo-segment-form .promo-builder-error')?.textContent.includes('Agrega al menos una condición')`),'Impide guardar un segmento vacío');
      await command('Page.navigate',{url:root+'/panel/promociones?view=grupos'});await wait(`document.readyState==='complete'&&document.querySelector('.promo-membership-form')`);await layoutGroups();await shot(name+'-grupos');
      results.push({viewport:name,width,height,no_overlap:true,no_overflow:true,compact_actions:true,nested_rules:true,typed_values:true,spanish_account_values:true,large_text:true,low_vision:true,required_segment_feedback:true});
    }
    const after=await (await fetch(root+'/__fixture/evidence')).json();assert.deepEqual(after,before);
    await writeFile(join(output,'resultados.json'),JSON.stringify({results,before,after},null,2));
    process.stdout.write('Segmentos y grupos: diseño, reglas y accesibilidad correctos en 3 tamaños.\n');
} finally {socket?.close();browser.kill('SIGTERM');await delay(250);await rm(profile,{recursive:true,force:true});}
