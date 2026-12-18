import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || 'docs/implementacion/preparacion-eventos/evidencia');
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
    const before=await(await fetch(origin+'/__fixture/evidence')).json();
    await command('Page.navigate',{url:origin+'/events/544/preparation'});
    await wait(`document.querySelectorAll('.ep-requirement').length===4`);
    // This script only targets the disposable fixture event; reset its checklist for repeatable browser runs.
    await evaluate(`(async()=>{const base=document.querySelector('#inventory-panel').dataset.base;const headers={Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('#inventory-csrf').value};const state=await fetch(base+'/events/544/preparation?physical_only=1',{headers}).then(r=>r.json());for(const row of state.requirements){if(row.status==='pending')continue;const response=await fetch(base+'/events/544/preparation/items/'+row.id,{method:'POST',headers,body:JSON.stringify({status:'pending',expected_fingerprint:row.expected_fingerprint})});if(!response.ok)throw Error(await response.text());}})()`);
    await command('Page.reload');await delay(200);await wait(`document.querySelectorAll('[data-ep-ready]').length===4`);
    assert.equal(await evaluate(`document.querySelectorAll('[data-ep-ready]').length`),4);
    assert.ok(await evaluate(`!document.querySelector('#inventory-content').textContent.includes('Revisar existencias')&&!document.querySelector('#inventory-content').textContent.includes('Reservar')`));
    await evaluate(`document.querySelector('[data-requirement-id="618"] [data-ep-ready]').click()`);
    await wait(`document.querySelector('[data-requirement-id="618"]')?.dataset.status==='ready'`);
    await evaluate(`document.querySelector('[data-requirement-id="619"] [data-ep-unavailable]').click()`);
    await wait(`document.querySelector('[data-requirement-id="619"]')?.dataset.status==='unavailable'`);
    await evaluate(`document.querySelector('[data-requirement-id="619"] [data-ep-replace]').click()`);
    await wait(`document.querySelector('dialog[open] [role=combobox]')`);
    await evaluate(`const input=document.querySelector('dialog [role=combobox]');input.focus();input.value='Producto disponible';input.dispatchEvent(new Event('input',{bubbles:true}))`);
    await wait(`document.querySelector('dialog [role=option]')?.textContent==='Producto disponible'`);
    await evaluate(`document.querySelector('dialog [role=option]').click();document.querySelector('dialog form').requestSubmit(document.querySelector('dialog button[type=submit]'))`);
    await wait(`document.querySelector('[data-requirement-id="619"]')?.dataset.status==='ready'&&!document.querySelector('dialog').open`);
    assert.ok(await evaluate(`document.querySelector('[data-requirement-id="619"]').textContent.includes('Cambié Producto con cero confirmado por Producto disponible')`));
    results.push({single_click_ready_with_unknown_stock:true,missing_recorded:true,replacement_recorded_without_inventory:true});
    for(const [viewport,width,height]of [['escritorio',1440,900],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      for(const mode of ['dark','light']){
        await command('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:mode}]});await evaluate('window.scrollTo(0,0)');await delay(100);
        assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
        assert.equal(await evaluate(`getComputedStyle(document.querySelector('.ep-summary')).backgroundColor`),'rgb(19, 31, 72)');
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,viewport+'-'+mode+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport,mode,system_colors:true,no_overflow:true});
      }
    }
    await evaluate(`document.querySelector('.shell').dataset.navAccessible='true'`);
    assert.ok(await evaluate(`document.querySelector('[data-ep-ready]').getBoundingClientRect().height>=52`));
    for(const id of [620,621]){
      await evaluate(`document.querySelector('[data-requirement-id="${id}"] [data-ep-ready]').click()`);
      await wait(`document.querySelector('[data-requirement-id="${id}"]')?.dataset.status==='ready'`);
    }
    await wait(`document.querySelector('.ep-summary').textContent.includes('3 de 4 partidas completas')`);
    await command('Page.reload');await delay(200);await wait(`document.querySelector('.ep-summary')?.textContent.includes('3 de 4 partidas completas')`);
    assert.ok(await evaluate(`document.querySelector('[data-requirement-id="619"]').textContent.includes('Producto disponible')`));
    const after=await(await fetch(origin+'/__fixture/evidence')).json();
    for(const key of ['movements','allocations','pickings','balances_hash'])assert.equal(after[key],before[key],key+' changed');
    assert.equal(after.fixture_physical_items,4);
    results.push({ready_persisted:true,replacement_persisted:true,accessible_targets:true,no_inventory_mutations:true});
    await writeFile(join(output,'navegador.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
