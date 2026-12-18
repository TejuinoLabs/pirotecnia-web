import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797',output=resolve(process.argv[3]||'/private/tmp/psr-event-connected-ui');
const manifest=process.env.PSR_EVENT_FIXTURE_MANIFEST;assert.ok(manifest?.startsWith('/private/tmp/'));
const fixture=JSON.parse(await readFile(manifest,'utf8'));const scenario=fixture.checklist;assert.ok(scenario);
assert.match(origin,/^http:\/\/127\.0\.0\.1:\d+$/,'Only the isolated loopback server is allowed.');
const profile=await mkdtemp(join(tmpdir(),'psr-event-connected-chrome-'));await mkdir(output,{recursive:true});
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});let socket;
const results=[];
try{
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
    const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}throw Error('Estado no alcanzado: '+expression+' · '+await evaluate(`document.querySelector('dialog[open]')?.textContent||document.querySelector('#inventory-content')?.textContent`));};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};

    const before=await(await fetch(origin+'/__fixture/evidence')).json();
    const [single,multiple,identified]=scenario.requirements;
    const card=id=>`document.querySelector('[data-requirement-id="${id}"]')`;
    const state=async(id,value)=>wait(`${card(id)}?.dataset.preparationState==='${value}'`);
    const click=async(id,text)=>evaluate(`(()=>{const b=[...${card(id)}.querySelectorAll('button')].find(b=>b.textContent.trim()===${JSON.stringify(text)});if(!b)throw Error('No existe '+${JSON.stringify(text)});b.click()})()`);
    const quantity=async(id,value)=>{await evaluate(`(()=>{const i=${card(id)}.querySelector('[data-prepared-quantity]');i.value=${JSON.stringify(value)};i.dispatchEvent(new Event('input',{bubbles:true}))})()`);await delay(800);};
    await command('Page.navigate',{url:origin+'/events/'+scenario.event_id+'/preparation'});await wait(`document.querySelectorAll('.ep-requirement').length===3`);
    await evaluate(`(async()=>{const base=document.querySelector('#inventory-panel').dataset.base,csrf=document.querySelector('#inventory-csrf').value;const s=await fetch(base+'/events/${scenario.event_id}/preparation?physical_only=1',{headers:{Accept:'application/json'}}).then(r=>r.json());for(const row of s.requirements){if(row.status==='pending')continue;const r=await fetch(base+'/events/${scenario.event_id}/preparation/items/'+row.id,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf,'Idempotency-Key':crypto.randomUUID()},body:JSON.stringify({status:'pending',expected_fingerprint:row.expected_fingerprint})});if(!r.ok)throw Error(await r.text());}})()`);
    await command('Page.reload');await state(single,'pending');await state(multiple,'pending');await state(identified,'pending');
    assert.equal(await evaluate(`${card(single)}.querySelector('[data-ep-ready]').disabled`),false,'Equipo heredado debe tener acción principal funcional');
    await evaluate(`${card(single)}.querySelector('[data-ep-ready]').click();${card(single)}.querySelector('[data-ep-ready]').click()`);await state(single,'prepared');
    await quantity(multiple,'3');await state(multiple,'partial');assert.ok(await evaluate(`${card(multiple)}?.textContent.includes('Pendiente 2')`));
    await click(multiple,'+');await wait(`Number(${card(multiple)}?.querySelector('input')?.value)===4&&${card(multiple)}?.textContent.includes('Preparado 4')`);
    await click(multiple,'−');await wait(`${card(multiple)}?.textContent.includes('Preparado 3')`);
    await click(multiple,'Listo');await state(multiple,'prepared');await click(multiple,'Marcar pendiente');await state(multiple,'pending');
    await click(multiple,'No hay');await state(multiple,'missing');await quantity(multiple,'3');await state(multiple,'partial');
    await evaluate(`(()=>{const n=${card(multiple)}.querySelector('textarea');n.value='Tres herramientas separadas; faltan dos';n.dispatchEvent(new Event('input',{bubbles:true}))})()`);await delay(1000);await wait(`${card(multiple)}?.querySelector('textarea')?.value==='Tres herramientas separadas; faltan dos'&&!${card(multiple)}?.querySelector('input')?.disabled`);
    await click(identified,'Seleccionar activos o capturar código');await wait(`document.querySelector('dialog[open] [name=asset_codes]')`);
    await evaluate(`(()=>{const d=document.querySelector('dialog[open]');[...d.querySelectorAll('button')].find(b=>b.textContent.includes('TOOL-MANUAL-1')).click();d.querySelector('form').requestSubmit()})()`);await state(identified,'prepared');await wait(`!document.querySelector('dialog').open`);
    await click(multiple,'Consultar existencia');await wait(`${card(multiple)}?.querySelector('[data-stock]')`);
    assert.equal(await evaluate(`[...document.querySelectorAll('button')].find(b=>b.textContent==='Finalizar preparación').disabled`),true,'El parcial debe bloquear finalizar');
    await command('Page.reload');await state(multiple,'partial');await state(single,'prepared');await state(identified,'prepared');
    assert.equal(await evaluate(`${card(multiple)}?.querySelector('textarea')?.value`),'Tres herramientas separadas; faltan dos');
    const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const key of ['balances_hash','movements','allocations','pickings'])assert.equal(after[key],before[key],key+' no debe cambiar al preparar');
    results.push({manual_legacy_tool:true,partial_3_of_5:true,increment_decrement:true,complete_unmark_missing_correct:true,manual_asset_selection:true,notes_persist_after_reload:true,no_stock_dispatch_or_reservation_changes:true});
    for(const [name,width,height]of [['escritorio',1440,900],['ipad',768,1024],['movil',390,844]]){await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(100);assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Overflow '+name);const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,'checklist-'+name+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport:name,no_horizontal_overflow:true});}
    await writeFile(join(output,'checklist.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();browser.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
