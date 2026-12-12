import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8798';
const output = resolve(process.argv[3] || 'docs/implementacion/plataforma-publica/evidencia');
const profile = await mkdtemp(join(tmpdir(), 'psr-platform-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'], { stdio:'ignore' });
let socket;
const results = [];
try {
    let port;
    for(let i=0;i<100;i++) { try {port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch {await delay(100);} }
    assert.ok(port,'Chrome no inició');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
    let serial=0;const pending=new Map();
    socket.addEventListener('message',event=>{const message=JSON.parse(event.data),r=pending.get(message.id);if(!r)return;clearTimeout(r.timer);pending.delete(message.id);message.error?r.fail(Error(message.error.message)):r.ok(message.result);});
    const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
    const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
    await command('Page.enable');
    for(const [viewport,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        for(const [page,path] of [['inicio','/'],['solicitar','/eventos/solicitar'],['fechas','/disponibilidad'],['portal','/mi-cuenta?fixture_role=customer'],['evento','/mi-cuenta/eventos/1?fixture_role=customer'],['administracion','/panel/website?tab=access&fixture_role=admin'],['permisos','/settings/website?section=claims&fixture_role=admin'],['registro','/mi-cuenta/registro'],['recuperar','/mi-cuenta/recuperar'],['verificar-evento','/consultar-evento'],['perfil','/mi-cuenta?section=profile&fixture_role=customer'],['estado-cuenta','/mi-cuenta?section=statement&fixture_role=customer'],['comunidad','/mi-cuenta?section=community&fixture_role=customer'],['configuracion','/panel/website?tab=configuration&fixture_role=admin'],['publicacion','/panel/website?tab=catalog&fixture_role=admin']]) {
            await command('Page.navigate',{url:origin+path});
            for(let i=0;i<100;i++){if(await evaluate(`document.readyState==='complete'&&!!document.querySelector('h1')`))break;await delay(100);}
            await evaluate('document.fonts.ready');await delay(250);
            const measured=await evaluate(`({title:document.title,width:innerWidth,scrollWidth:document.documentElement.scrollWidth,h1:document.querySelectorAll('h1').length,fields:[...document.querySelectorAll('input:not([type=hidden]),select,textarea')].filter(e=>e.getBoundingClientRect().height>0).map(e=>({name:e.name,label:e.labels?.length||!!e.getAttribute('aria-label'),height:e.getBoundingClientRect().height})),body:document.body.innerText.slice(0,250)})`);
            assert.equal(measured.h1,1,`${viewport}/${page}: encabezado único`);
            assert.ok(measured.scrollWidth<=width+1,`${viewport}/${page}: desbordamiento ${measured.scrollWidth}/${width}`);
            assert.ok(measured.fields.every(f=>f.label),`${viewport}/${page}: controles sin etiqueta ${JSON.stringify(measured.fields.filter(f=>!f.label))}`);
            if(page==='permisos') {
                assert.ok(await evaluate(`(()=>{const e=document.querySelector('[name=rights_confirmed]');return !!e&&e.getClientRects().length>0&&getComputedStyle(e.closest('label')).display!=='none';})()`),'La verificación documental debe poder confirmarse en el CMS');
            }
            await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9});
            const focused=await evaluate(`!!document.activeElement&&document.activeElement!==document.body`);
            assert.ok(focused,`${viewport}/${page}: navegación por teclado`);
            await evaluate('document.activeElement?.blur()');
            const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
            await writeFile(join(output,`${viewport}-${page}.png`),Buffer.from(shot.data,'base64'));
            delete measured.body;results.push({viewport,page,...measured,keyboard:true});
        }
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));
    console.log(`${results.length} escenarios visuales aprobados.`);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
