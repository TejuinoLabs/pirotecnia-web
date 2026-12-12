import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8798';
const output = resolve(process.argv[3] || 'docs/implementacion/plataforma-publica/logo-calendario/evidencia');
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
    for (const [viewport,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      for (const [mode,path] of [['claro','/disponibilidad?month=2027-08'],['oscuro','/disponibilidad?month=2028-02']]) {
        await command('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:mode==='oscuro'?'dark':'light'}]});
        await command('Page.navigate',{url:origin+path});
        await wait(`document.readyState==='complete'&&!!document.querySelector('.web-month-table')`);
        await evaluate('document.fonts.ready');await delay(150);
        const state=await evaluate(`(() => { const t=document.querySelector('.web-month-table'); const cells=[...t.querySelectorAll('td[data-date]')];return {headers:t.querySelectorAll('th').length,days:cells.length,first:cells[0].cellIndex,width:innerWidth,scrollWidth:document.documentElement.scrollWidth,rows:[...t.tBodies[0].rows].map(r=>r.cells.length),logo:document.querySelector('.web-brand__logo').naturalWidth>0}; })()`);
        assert.equal(state.headers,7);assert.equal(state.days,mode==='oscuro'?29:31);assert.equal(state.first,mode==='oscuro'?1:6);assert.ok(state.rows.every(n=>n===7));assert.ok(state.logo);assert.ok(state.scrollWidth<=width+1,viewport+' overflow');
        await evaluate(`document.querySelector('a.web-month-date').focus()`);
        assert.ok(await evaluate(`document.activeElement.getAttribute('aria-label').includes('Solicitar esta fecha')`));
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,viewport+'-'+mode+'.png'),Buffer.from(shot.data,'base64'));
        const alpha=await evaluate(`(() => {const image=document.querySelector('.web-brand__logo');const canvas=document.createElement('canvas');canvas.width=image.naturalWidth;canvas.height=image.naturalHeight;const context=canvas.getContext('2d');context.drawImage(image,0,0);return context.getImageData(100,100,1,1).data[3];})()`);
        assert.equal(alpha,0,'Logo background is transparent');
        await evaluate(`document.querySelector('a[rel="next"]').click()`);
        await wait(`document.readyState==='complete'&&document.querySelector('#calendar-picker')?.value==='${mode==='oscuro'?'2028-03':'2027-09'}'`);
        results.push({viewport,mode,...state,transparent_background:true,month_navigation:true});
      }
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(results.length+' escenarios de calendario aprobados.');
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
