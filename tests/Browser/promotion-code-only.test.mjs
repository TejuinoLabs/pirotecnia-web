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
    await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await command('Page.navigate',{url:root+'/panel/promociones?edit=1'});
    await wait(`document.readyState==='complete'&&document.querySelector('[data-editor-ready]')`);
    await evaluate(`{const select=document.querySelector('[name="configuration[automatic]"]');select.value='0';select.dispatchEvent(new Event('change',{bubbles:true}));document.querySelector('[data-editor-step="2"]').click();}`);
    assert.ok(await evaluate(`document.querySelector('[name="configuration[code]"]').required`));
    assert.equal(await evaluate(`document.querySelector('[name="configuration[code]"]').checkValidity()`),false);
    assert.ok(await evaluate(`document.querySelector('[data-promotion-application-help]').textContent.includes('aún no está guardado')`));
    await shot('codigo-obligatorio');
    await evaluate(`{const form=document.querySelector('[data-promotion-editor]');form.elements.namedItem('configuration[code]').value='BIENVENIDA10';form.elements.namedItem('conditions').value='';form.elements.namedItem('configuration[customer_limit]').value='';form.requestSubmit();}`);
    await wait(`document.readyState==='complete'&&document.querySelector('[name=version]')?.value==='2'`);
    await wait(`document.querySelector('[data-editor-ready]')`);
    assert.equal(await evaluate(`document.querySelector('[name="configuration[automatic]"]').value`),'0');
    assert.ok(await evaluate(`document.querySelector('[data-saved-application]').dataset.savedApplication==='0'`));
    await evaluate(`document.querySelector('[data-editor-step="2"]').click()`);await shot('solo-codigo-guardado');
    const quotes=await evaluate(`(async()=>{const token=document.querySelector('[name=_token]').value;const product=document.querySelector('[data-product-option] input:checked').value;const out=[];for(const code of ['', 'INCORRECTO','BIENVENIDA10']){const data=new FormData();data.set('_token',token);data.set('promotion_id','1');data.set('product_id',product);data.set('quantity','1');data.set('channel','online');if(code)data.set('code',code);const response=await fetch('/panel/promociones/simular',{method:'POST',body:data,credentials:'same-origin',headers:{Accept:'application/json'}});if(!response.ok)throw Error(await response.text());out.push(await response.json());}return out;})()`);
    assert.equal(quotes[0].discount_cents,0);assert.equal(quotes[1].discount_cents,0);assert.equal(quotes[2].discount_cents,100);
    const after=await (await fetch(root+'/__fixture/evidence')).json();assert.deepEqual(after,before);
    await writeFile(join(output,'codigo-resultados.json'),JSON.stringify({required_code:true,persisted_mode:'code_only',without_code:quotes[0].discount_cents,wrong_code:quotes[1].discount_cents,correct_code:quotes[2].discount_cents,before,after},null,2));
    process.stdout.write('Código promocional: obligatorio, guardado persistente, sin código=0, incorrecto=0, correcto=100 centavos.\n');
} finally {socket?.close();browser.kill('SIGTERM');await delay(250);await rm(profile,{recursive:true,force:true});}
