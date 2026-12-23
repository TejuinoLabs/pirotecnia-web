import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Actual Chrome layout/keyboard checks; no browser automation dependency required.
const url = process.argv[2] || 'http://127.0.0.1:8798/login';
const output = resolve(process.argv[3] || 'docs/ui-ux/evidence/after');
const before = process.argv.includes('--before');
assert.ok(['127.0.0.1', 'localhost'].includes(new URL(url).hostname), 'Solo servidor local');
const profile = await mkdtemp(join(tmpdir(), 'psr-public-site-'));
await mkdir(output, { recursive: true });
const browser = spawn(process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
    '--headless', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--password-store=basic', '--use-mock-keychain', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank',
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
    for (const [width,height] of [[320,568],[375,812],[390,844],[430,932],[768,1024],[820,1180],[1024,768],[1366,768],[1440,900],[1920,1080]]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await command('Page.navigate',{url});
        for(let i=0;i<100;i++){if(await evaluate("document.readyState==='complete' && !!document.querySelector('#email')"))break;await delay(100);}
        await delay(200);
        const state=await evaluate(`({width:innerWidth,scrollWidth:document.documentElement.scrollWidth,heading:[...document.querySelectorAll('h1')].some(h=>h.getBoundingClientRect().width>0),exit:!!document.querySelector('a[href="/"]'),errors:[...document.querySelectorAll('[aria-invalid=true]')].length})`);
        results.push({width,height,...state});
        if(!before){assert.ok(state.scrollWidth<=width+1, 'Desbordamiento '+width);assert.ok(state.heading,'Encabezado visible '+width);assert.ok(state.exit,'Salida pública');}
        if([320,390,820,1440].includes(width)){
            const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});
            await writeFile(join(output,'login-'+width+'.png'),Buffer.from(shot.data,'base64'));
        }
    }
    await evaluate(`document.querySelector('[data-password-toggle]').click()`);
    if(!before){assert.equal(await evaluate("document.querySelector('#password').type"),'text');assert.equal(await evaluate("document.querySelector('[data-password-toggle]').getAttribute('aria-pressed')"),'true');}
    await command('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});
    await evaluate("document.documentElement.style.fontSize='200%'");
    if(!before)assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),'Texto al 200%');
    if(!before){
        await command('Page.navigate',{url:new URL('/eventos/solicitar',url).href});
        for(let i=0;i<100;i++){if(await evaluate("document.readyState==='complete' && !!document.querySelector('[data-professional-request]')"))break;await delay(100);}
        await delay(300);
        await evaluate(`window.fetch=async()=>new Response(JSON.stringify({errors:{name:['Escribe tu nombre completo.'],guests:['Revisa la cantidad.']}}),{status:422,headers:{'Content-Type':'application/json'}});const f=document.querySelector('[data-professional-request]');f.elements.name.value='María';window.requestId=f.elements.request_id.value;f.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));`);
        await delay(300);
        assert.equal(await evaluate('document.activeElement.name'),'name','Primer campo inválido');
        assert.ok(await evaluate('document.querySelector("details").open'),'Error opcional visible');
        assert.equal(await evaluate('document.querySelector("[name=name]").value'),'María','Captura conservada');
        assert.equal(await evaluate('document.querySelector("[name=request_id]").value===window.requestId'),true,'Misma solicitud al reintentar');
        await evaluate(`const originalTimeout=window.setTimeout;window.setTimeout=(fn,ms,...args)=>originalTimeout(fn,ms===30000?10:ms,...args);window.fetch=(url,options)=>new Promise((resolve,reject)=>options.signal.addEventListener('abort',()=>reject(new DOMException('Aborted','AbortError'))));document.querySelector('[data-professional-request]').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));`);
        await delay(200);
        assert.equal(await evaluate('document.querySelector("[data-professional-request] [type=submit]").disabled'),false,'Reintento tras demora');
        assert.ok(await evaluate('document.querySelector("[data-professional-error]").textContent.includes("tardando")'),'Demora explicada sin afirmar fracaso');
        console.log('PASS: real public request 422 and timeout recovery with mocked network; no request sent');
    }
    await writeFile(join(output,'login-results.json'),JSON.stringify({before,results},null,2));
    console.log(JSON.stringify({before,viewports:results.length,results}));
} finally {socket?.close();browser.kill();}
