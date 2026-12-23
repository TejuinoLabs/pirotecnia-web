import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Isolated DOM fixture exercises the production modal focus controller without network or business data.
const output = resolve('docs/ui-ux/evidence/after');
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
    const fixture = join(profile, 'modal.html');
    const moduleUrl = new URL('../../resources/js/modal-accessibility.js', import.meta.url).href;
    await writeFile(fixture, `<button id="origin">Abrir</button><div id="modal" data-app-modal aria-hidden="true" role="dialog" tabindex="-1" style="display:none"><button id="close">Cerrar</button><input id="field"><button id="last">Guardar</button></div><button id="outside">Fuera</button><script type="module">import '${moduleUrl}';window.addEventListener('app-modal-close',()=>{modal.style.display='none';modal.setAttribute('aria-hidden','true')});window.ready=true;</script>`);
    await command('Page.navigate', {url: 'file://' + fixture});
    for(let i=0;i<100 && !await evaluate('window.ready');i++) await delay(50);
    assert.ok(await evaluate('window.ready'), 'Módulo cargado');
    await evaluate(`document.getElementById('origin').focus();modal.style.display='block';modal.setAttribute('aria-hidden','false')`);
    await delay(50);
    assert.equal(await evaluate('document.activeElement.id'),'close','Foco inicial dentro');
    await evaluate('last.focus()');
    await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});
    assert.equal(await evaluate('document.activeElement.id'),'close','Tab contenido');
    await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9,modifiers:8});
    assert.equal(await evaluate('document.activeElement.id'),'last','Shift+Tab contenido');
    await evaluate('outside.focus()');
    assert.equal(await evaluate('document.activeElement.id'),'close','Foco externo protegido');
    await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
    await delay(50);
    assert.equal(await evaluate('modal.getAttribute("aria-hidden")'),'true','Escape cierra');
    assert.equal(await evaluate('document.activeElement.id'),'origin','Foco restaurado');
    console.log('PASS: modal focus, Tab, Shift+Tab, external focus, Escape and restoration (Chrome)');
    const php = process.env.PHP_BIN || '/Users/sergiolopez/Library/Application Support/Herd/bin/php85';
    const pagination = execFileSync(php, [resolve('tests/Browser/render-ui-ux-components.php')], {encoding:'utf8'});
    const manifest = JSON.parse(await readFile(resolve('public/build/manifest.json'),'utf8'));
    const css = 'file://' + resolve('public/build/' + manifest['resources/css/app.css'].file);
    await writeFile(fixture, `<link rel="stylesheet" href="${css}"><style>html{font-size:200%}</style>${pagination}`);
    await command('Emulation.setDeviceMetricsOverride',{width:320,height:568,deviceScaleFactor:1,mobile:false});
    await command('Page.navigate',{url:'file://' + fixture + '?pagination'});
    await delay(300);
    assert.ok(await evaluate('document.querySelector("nav")'),'Paginación Blade renderizada');
    assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth'), '320px y texto 200% sin desbordamiento');
    assert.ok(await evaluate('[...document.querySelectorAll("nav a")].every(a=>a.getBoundingClientRect().height>=44)'), 'Objetivos táctiles de paginación');
    const screenshot = await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
    await writeFile(join(output,'pagination-320-text-200.png'),Buffer.from(screenshot.data,'base64'));
    console.log('PASS: production pagination at 320px, 200% text and touch targets');

} finally {
    socket?.close();browser.kill();
    await rm(profile,{recursive:true,force:true,maxRetries:10,retryDelay:100});
}
