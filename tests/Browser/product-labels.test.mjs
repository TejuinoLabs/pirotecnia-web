import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || 'docs/implementacion/M07-etiquetas/evidencia');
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
    await wait(`document.readyState==='complete'&&document.querySelectorAll('[data-search-results] .lp-result').length>0`);
    await evaluate(`document.querySelector('[data-search]').value='00002';document.querySelector('[data-search-form]').requestSubmit()`);
    await wait(`document.querySelectorAll('[data-search-results] .lp-result').length===1`);
    await evaluate(`document.querySelector('[data-search-results] button').click()`);
    await wait(`document.querySelector('[data-queue-count]').textContent==='3'&&!document.querySelector('[data-pdf]').disabled`);
    assert.equal(await evaluate(`document.querySelector('[name=mode]').value`),'external');
    assert.equal(await evaluate(`document.querySelectorAll('[data-selection-key]:checked').length`),3);
    await evaluate(`document.querySelector('[data-copies]').value=20;document.querySelector('[data-apply-copies]').click()`);
    await wait(`document.querySelector('[data-summary]').textContent.includes('60 etiquetas')&&!document.querySelector('[data-pdf]').disabled`);
    for(const [viewport,width,height] of [['escritorio',1440,1000],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(150);
      const state=await evaluate(`({width:innerWidth,scroll:document.documentElement.scrollWidth,queue:document.querySelector('[data-queue-count]').textContent,svg:!!document.querySelector('[data-paper] svg')})`);
      assert.ok(state.scroll<=width+1,JSON.stringify(state));assert.equal(state.queue,'3');assert.ok(state.svg);
      const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,viewport+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport,...state});
    }
    for(const mode of ['internal','barcode','external']){
      await evaluate(`document.querySelector('[name=label_height]').value=20;document.querySelector('[name=label_height]').dispatchEvent(new Event('input'));document.querySelector('[name=mode]').value='${mode}';document.querySelector('[name=mode]').dispatchEvent(new Event('input'))`);
      await wait(`!document.querySelector('[data-pdf]').disabled&&document.querySelector('[data-summary]').textContent.includes('${{internal:'Identificación interior',barcode:'Solo código',external:'Identificación exterior'}[mode]}')`);
    }
    await evaluate(`document.querySelector('[data-template-save]').click();document.querySelector('[data-template-name]').value='Prueba temporal';document.querySelector('[data-template-form]').requestSubmit(document.querySelector('[data-template-form] button[type=submit]'))`);
    await wait(`!document.querySelector('[data-template-dialog]').open&&document.querySelector('[data-template]').value.startsWith('user:')`);
    assert.equal(await evaluate(`document.querySelector('[data-template] option:checked').textContent`),'Prueba temporal');
    await command('Page.reload');await delay(200);await wait(`document.readyState==='complete'&&document.querySelector('[name=label_height]')?.value==='20'&&document.querySelectorAll('[data-search-results] .lp-result').length>0`);
    assert.equal(await evaluate(`document.querySelector('[name=label_height]').value`),'20');
    assert.ok(await evaluate(`[...document.querySelector('[data-template]').options].some(o=>o.textContent==='Prueba temporal')`));
    await evaluate(`document.querySelector('[data-search]').value='abc';document.querySelector('[data-search-form]').requestSubmit()`);
    await wait(`document.querySelectorAll('[data-search-results] .lp-result').length===1&&document.querySelector('[data-search-results]').textContent.includes('Código incompatible')&&document.querySelector('[data-search-results]').textContent.includes('No disponible')`);
    assert.ok(await evaluate(`document.querySelector('[data-search-results] input[type=checkbox]').disabled`));
    assert.ok(await evaluate(`document.querySelector('[data-pdf]').disabled`));
    results.push({modes:true,templates_persisted:true,last_configuration:true,invalid_codes_blocked:true});
    await command('Page.navigate',{url:'file://'+join(output,'antes.html')});await wait(`document.readyState==='complete'`);
    const old=await command('Page.printToPDF',{paperWidth:8.5,paperHeight:11,preferCSSPageSize:true,printBackground:true,displayHeaderFooter:false});await writeFile(join(output,'antes.pdf'),Buffer.from(old.data,'base64'));
    await writeFile(join(output,'navegador.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
