import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8798';
const output = resolve(process.argv[3] || 'docs/implementacion/plataforma-publica/aprobacion-eventos/evidencia');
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
    const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}throw Error('Estado no alcanzado: '+expression);};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};
    const sourceId=process.env.PSR_WEBSITE_REQUEST_ID||'1';
    assert.match(sourceId,/^[1-9][0-9]*$/);
    for(const [viewport,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      for(const [page,path] of [['bandeja','/panel/events?fixture_role=admin'],['aprobacion',`/panel/events/create?website_request=${sourceId}&fixture_role=admin`]]) {
        await command('Page.navigate',{url:origin+path});
        await wait(`document.readyState==='complete'&&document.body.textContent.includes('Pendiente de aprobación')`);
        await evaluate('document.fonts.ready');await delay(300);
        const state=await evaluate(`({overflow:document.documentElement.scrollWidth>innerWidth+1,pending:document.body.textContent.includes('Pendiente de aprobación'),legacy:!!document.querySelector('form[action*="/confirm-legacy"]'),approve:[...document.querySelectorAll('a,button')].some(e=>e.textContent.includes('Aprobar y crear evento')),reject:!!document.querySelector('form[action*="/reject"]')})`);
        assert.ok(!state.overflow,viewport+'/'+page+' overflow');assert.ok(state.pending);assert.ok(state.approve);
        if(page==='bandeja'){assert.ok(state.reject);assert.ok(state.legacy);await evaluate(`document.querySelector('a[href*="website_request="]').focus()`);assert.ok(await evaluate(`document.activeElement.textContent.includes('Aprobar')`));}
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,viewport+'-'+page+'.png'),Buffer.from(shot.data,'base64'));
        results.push({viewport,page,...state});
      }
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(results.length+' escenarios de aprobación de eventos aprobados.');
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
