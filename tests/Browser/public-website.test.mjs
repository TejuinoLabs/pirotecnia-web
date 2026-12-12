import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Actual Chrome layout/keyboard checks; no browser automation dependency required.
const url = process.argv[2] || 'http://127.0.0.1:8794/';
const output = resolve(process.argv[3] || 'docs/implementacion/sitio-web-publico/evidencia/despues');
const before = process.argv.includes('--before');
const requireMedia = process.argv.includes('--media');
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
    for (const [name, width, height] of [['escritorio',1280,800], ['iphone',390,844], ['android',412,915], ['ipad-vertical',768,1024], ['ipad-horizontal',1024,768]]) {
        await command('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
        await command('Page.navigate', { url });
        for (let i = 0; i < 120; i++) {
            if (await evaluate(`document.readyState === 'complete' && !!document.querySelector('h1')`)) break;
            await delay(100);
        }
        await evaluate('document.fonts.ready'); await delay(500);
        if (!before) await evaluate(`Promise.all([...document.images].map(async i=>{i.loading='eager';try{await i.decode()}catch{}}))`);
        const measurements = await evaluate(`({width:innerWidth, scrollWidth:document.documentElement.scrollWidth, headings:document.querySelectorAll('h1').length, title:document.title, canonical:document.querySelector('link[rel=canonical]')?.href, images:[...document.images].map(i=>({alt:i.alt,loaded:i.complete&&i.naturalWidth>0}))})`);
        if (!before) {
            assert.equal(measurements.headings, 1);
            assert.ok(measurements.scrollWidth <= width + 1, name + ': desbordamiento horizontal');
            assert.ok(measurements.images.every(i => i.loaded && i.alt.trim()), name + ': imagen rota o sin alternativa');
            if (requireMedia) {
                assert.ok(measurements.images.length >= 2, 'El escenario multimedia debe cargar la galería');
                assert.ok(await evaluate(`!!document.querySelector('video')`), 'El escenario multimedia debe incluir un video publicado');
            }
            assert.ok(await evaluate(`![...document.querySelectorAll('.web-gallery-item img')].some(i=>i.getBoundingClientRect().height>i.getBoundingClientRect().width)`), 'Miniaturas mantienen una proporción compacta');
            assert.ok(measurements.canonical?.startsWith('https://pirotecniasanrafael.com/'));
            assert.ok(await evaluate(`![...document.querySelectorAll('a')].some(a => a.getAttribute('href') === '#')`), 'Enlace provisional');
            assert.ok(await evaluate(`document.body.textContent.includes('312') && !document.body.textContent.includes('5000-0000')`));
            assert.ok(await evaluate(`!document.querySelector('iframe') && !document.querySelector('script[src*="app-"]')`), 'No incrustar contenido operativo');
        }
        const shot = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
        await writeFile(join(output, name + '.png'), Buffer.from(shot.data, 'base64'));
        if (!before) {
            const full = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip: {x:0,y:0,width,height:await evaluate('document.documentElement.scrollHeight'),scale:1} });
            await writeFile(join(output, name + '-completo.png'), Buffer.from(full.data, 'base64'));
        }
        results.push({ viewport: name, ...measurements });
    }
    if (!before) {
        await command('Emulation.setDeviceMetricsOverride', {width:390,height:844,deviceScaleFactor:1,mobile:false});
        await command('Page.navigate', {url}); await delay(800);
        await command('Input.dispatchKeyEvent', {type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});
        await command('Input.dispatchKeyEvent', {type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});
        assert.ok(await evaluate(`document.activeElement.tagName==='A' && document.activeElement.getAttribute('href')?.startsWith('#')`), 'Enlace de salto accesible con Tab');
        const key = async (key, code, number) => {
            for (const type of ['keyDown','keyUp']) await command('Input.dispatchKeyEvent', {type,key,code,windowsVirtualKeyCode:number,...(key==='Enter'&&type==='keyDown'?{text:'\r'}:{})});
        };
        await evaluate(`document.querySelector('[data-public-nav-toggle]').focus()`);
        await key('Enter','Enter',13); await delay(80);
        assert.ok(await evaluate(`!document.querySelector('[data-public-nav]').hidden`), 'Enter abre el menú móvil');
        await key('Escape','Escape',27);
        assert.ok(await evaluate(`document.querySelector('[data-public-nav]').hidden && document.activeElement.matches('[data-public-nav-toggle]')`), 'Escape cierra y restaura foco');
        await evaluate(`document.querySelector('.web-faq-list summary').focus()`);
        await key('Enter','Enter',13); await delay(80);
        assert.ok(await evaluate(`document.querySelector('.web-faq-list details').open`), 'FAQ operable con Enter');
        if (await evaluate(`!!document.querySelector('[data-gallery-filters]')`)) {
            await evaluate(`document.querySelectorAll('[data-gallery-filter]')[1].click()`);
            assert.ok(await evaluate(`document.querySelectorAll('[data-gallery-item]:not([hidden])').length===1`), 'Filtro de categoría');
            await command('Emulation.setDeviceMetricsOverride', {width:1024,height:768,deviceScaleFactor:1,mobile:false});
            assert.ok(await evaluate(`document.querySelectorAll('[data-gallery-item]:not([hidden])').length===1`), 'Orientación conserva filtro');
            await evaluate(`document.querySelector('[data-gallery-filter]').click()`);
            assert.ok(await evaluate(`document.querySelectorAll('[data-gallery-item]:not([hidden])').length>=2`), 'Restablecer galería');
            results.push({gallery:'Filtros, restablecimiento y conservación en rotación aprobados'});
        }
        if (await evaluate(`!!document.querySelector('video')`)) {
            const video = await evaluate(`(async()=>{const v=document.querySelector('video');v.load();await Promise.race([new Promise((ok,fail)=>{v.addEventListener('loadeddata',ok,{once:true});v.addEventListener('error',()=>fail(Error('Video no disponible')),{once:true})}),new Promise((_,fail)=>setTimeout(()=>fail(Error('Timeout de video')),10000))]);await v.play();v.pause();return {ready:v.readyState,error:v.error?.code??null,source:v.currentSrc,autoplay:v.autoplay}})()`);
            assert.ok(video.ready>=2 && !video.error && !video.autoplay, 'Video WebM reproducible sin autoplay');
            results.push({video});
        }
        const resources = await evaluate(`performance.getEntriesByType('resource').map(r=>({url:r.name,bytes:r.encodedBodySize}))`);
        assert.ok(resources.every(r=>new URL(r.url).origin===new URL(url).origin), 'La página pública no necesita recursos de terceros');
        assert.ok(resources.some(r=>/\/build\/.*public-site.*\.css/.test(r.url)), 'Usar CSS compilado');
        assert.ok(!resources.some(r=>r.url.includes('@vite/client')||/\/assets\/app-.*\.js/.test(r.url)), 'No cargar HMR ni JavaScript administrativo');
        results.push({resources});
        await command('Emulation.setDeviceMetricsOverride', {width:320,height:568,deviceScaleFactor:1,mobile:false});
        await delay(100);
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=320`), 'Reflow a 320px sin desplazamiento horizontal');
        results.push({reflow_320px:true});
        await command('Emulation.setEmulatedMedia', {features:[{name:'prefers-reduced-motion',value:'reduce'}]});
        assert.ok(await evaluate(`matchMedia('(prefers-reduced-motion: reduce)').matches`));
        results.push({keyboard:'Tab alcanza el enlace de salto', reduced_motion:true});
    }
    await writeFile(join(output,'resultados.json'), JSON.stringify({url,mode:before?'before':'after',browser:'Chrome headless; viewports emulados, no dispositivos físicos',results},null,2));
    console.log(JSON.stringify({mode:before?'before':'after',viewports:results.filter(r=>r.viewport).length,checks:results.length,output}));
} finally {
    socket?.close(); browser.kill(); await delay(150);
    await rm(profile, {recursive:true,force:true,maxRetries:3});
}
