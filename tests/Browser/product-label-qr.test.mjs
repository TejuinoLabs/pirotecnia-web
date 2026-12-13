import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || 'docs/implementacion/M07-etiquetas/qr/evidencia');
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
    await command('Page.navigate',{url:origin+'/settings/products/labels'});
    await wait(`document.querySelectorAll('[data-search-results] .lp-result').length>0`);
    await evaluate(`document.querySelector('[data-search]').value='00002';document.querySelector('[data-search-form]').requestSubmit()`);
    await wait(`document.querySelectorAll('[data-search-results] .lp-result').length===1`);
    await evaluate(`document.querySelector('[data-search-results] button').click();document.querySelector('[data-qr-preset]').value='10';document.querySelector('[data-qr-preset]').dispatchEvent(new Event('change'))`);
    await wait(`!document.querySelector('[data-pdf]').disabled&&document.querySelector('[data-summary]').textContent.includes('10 × 10 mm')`);
    assert.equal(await evaluate(`document.querySelector('[name=human_readable]').checked`),false);
    assert.equal(await evaluate(`document.querySelector('[name=show_product]').checked`),false);
    assert.equal(await evaluate(`document.querySelector('[name=show_presentation]').checked`),false);
    await evaluate(`document.querySelector('[name=dpi]').value='203';document.querySelector('[name=dpi]').dispatchEvent(new Event('input'))`);
    await wait(`!document.querySelector('[data-pdf]').disabled&&document.querySelector('[data-issues]').textContent.includes('puntos por módulo')`);
    await evaluate(`window.__validQR=document.querySelector('[data-paper]').innerHTML;document.querySelector('[name=qr_size]').value=12;document.querySelector('[name=qr_size]').dispatchEvent(new Event('input'))`);
    await wait(`document.querySelector('[data-field-error=qr_size]').textContent.includes('no caben')`);
    assert.ok(await evaluate(`document.querySelector('[data-pdf]').disabled&&document.querySelector('[data-paper]').innerHTML===window.__validQR`));
    await evaluate(`document.querySelector('[data-qr-preset]').value='20';document.querySelector('[data-qr-preset]').dispatchEvent(new Event('change'))`);
    await wait(`!document.querySelector('[data-pdf]').disabled&&document.querySelector('[data-summary]').textContent.includes('20 × 20 mm')`);
    assert.equal(await evaluate(`document.querySelector('[data-field-error=qr_size]').textContent`),'');
    await evaluate(`document.querySelector('[name=format]').value='both';document.querySelector('[name=format]').dispatchEvent(new Event('input'));document.querySelector('[name=label_width]').value=55;document.querySelector('[name=label_width]').dispatchEvent(new Event('input'));document.querySelector('[name=label_height]').value=30;document.querySelector('[name=label_height]').dispatchEvent(new Event('input'))`);
    await wait(`!document.querySelector('[data-pdf]').disabled&&document.querySelector('[data-summary]').textContent.includes('6 etiquetas')`);
    results.push({qr_micro_only:true,dpi_warning:true,incompatible_blocked:true,last_valid_preview:true,errors_clear:true,both_separate_labels:true});
    for(const [viewport,width,height]of [['escritorio',1440,1000],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await evaluate(`document.querySelector('[data-advanced]').open=false;window.scrollTo(0,0)`); await delay(100);
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,viewport+'-qr.png'),Buffer.from(shot.data,'base64'));
        results.push({viewport,no_overflow:true});
    }
    await evaluate(`document.querySelector('[data-template-save]').click();document.querySelector('[data-template-name]').value='QR y barras';document.querySelector('[data-template-form]').requestSubmit(document.querySelector('[data-template-form] button[type=submit]'))`);
    await wait(`!document.querySelector('[data-template-dialog]').open&&document.querySelector('[data-template]').value.startsWith('user:')`);
    await command('Page.reload');await delay(200);await wait(`document.readyState==='complete'&&document.querySelectorAll('[data-search-results] .lp-result').length>0`);
    assert.equal(await evaluate(`document.querySelector('[name=format]').value`),'both');
    assert.ok(await evaluate(`[...document.querySelector('[data-template]').options].some(o=>o.textContent==='QR y barras')`));
    results.push({qr_templates_persist:true});
    await writeFile(join(output,'navegador-qr.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
