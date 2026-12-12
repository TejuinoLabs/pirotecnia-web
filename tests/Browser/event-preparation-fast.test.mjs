import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || 'docs/implementacion/preparacion-eventos/flujo-rapido');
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
    await evaluate(`(async()=>{const base=document.querySelector('#inventory-panel').dataset.base;const headers={Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('#inventory-csrf').value};const data=await fetch(base+'/events/544/preparation?physical_only=1',{headers}).then(r=>r.json());for(const row of data.requirements){if(row.status==='pending')continue;const r=await fetch(base+'/events/544/preparation/items/'+row.id,{method:'POST',headers,body:JSON.stringify({status:'pending',expected_fingerprint:row.expected_fingerprint})});if(!r.ok)throw Error(await r.text());}})()`);
    await command('Page.reload');await delay(200);await wait(`document.querySelectorAll('[data-ep-ready]').length===4`);
    await evaluate(`document.querySelector('[data-requirement-id="618"] [data-ep-ready]').focus()`);await key('Enter','Enter',13);
    await wait(`document.querySelector('[data-requirement-id="618"]')?.dataset.status==='ready'`);
    assert.equal(await evaluate(`document.querySelectorAll('.ep-requirement[data-status=pending]').length`),3);
    await evaluate(`document.querySelector('[data-requirement-id="619"] [data-ep-unavailable]').click()`);
    await wait(`document.querySelector('[data-requirement-id="619"]')?.dataset.status==='unavailable'`);
    assert.ok(await evaluate(`document.querySelector('[data-requirement-id="619"] [data-ep-replace]')`));
    await evaluate(`document.querySelector('[data-requirement-id="619"] [data-ep-replace]').click()`);
    await wait(`document.querySelector('dialog').open`);await key('Escape','Escape',27);
    await wait(`!document.querySelector('dialog').open`);
    assert.equal(await evaluate(`document.querySelector('[data-requirement-id="619"]').dataset.status`),'unavailable');
    const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const field of ['movements','allocations','pickings','balances_hash'])assert.equal(after[field],before[field]);
    results.push({keyboard_ready:true,single_product_only:true,missing_without_inventory:true,cancel_replacement_preserves_missing:true,no_inventory_changes:true});
    await writeFile(join(output,'navegador.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
