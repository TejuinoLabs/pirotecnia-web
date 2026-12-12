import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8798';
const output = resolve(process.argv[3] || 'docs/implementacion/plataforma-publica/vista-previa-real/evidencia');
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
    const previewPath=process.env.PSR_PREVIEW_PATH||'/settings/website/1/preview?fixture_role=admin';
    for(const [viewport,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      const layouts=[];
      for(const [page,path] of [['publica','/'],['previa',previewPath]]) {
        await command('Page.navigate',{url:origin+path});
        await wait(`document.readyState==='complete'&&!!document.querySelector('#nosotros')`);
        await evaluate('document.fonts.ready');await delay(100);
        const state=await evaluate(`(() => {const main=document.querySelector('#contenido'), section=document.querySelector('#nosotros');return {sections:[...main.children].map(e=>e.className),sectionClass:section.className,grid:getComputedStyle(section.firstElementChild).gridTemplateColumns,header:!!document.querySelector('[data-public-header]'),preview:!!document.querySelector('.web-preview-notice'),overflow:document.documentElement.scrollWidth>innerWidth+1};})()`);
        assert.ok(state.header);assert.equal(state.preview,page==='previa');assert.ok(!state.overflow);
        layouts.push(state);
        await evaluate(`document.querySelector('#nosotros').scrollIntoView()`);
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,viewport+'-'+page+'.png'),Buffer.from(shot.data,'base64'));
        results.push({viewport,page,...state});
      }
      assert.deepEqual(layouts[0].sections,layouts[1].sections,'Same landing structure');assert.equal(layouts[0].grid,layouts[1].grid,'Same editorial layout');
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(results.length+' escenarios de vista previa aprobados.');
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
