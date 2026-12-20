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
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:['ignore','ignore','pipe']});let socket;browser.stderr.on('data',data=>{if(!data.toString().includes('CVDisplayLink')&&!data.toString().includes('allocator'))process.stderr.write(data);});
const results=[];
try{
    let port;
    for(let i=0;i<500;i++) { try {port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch {await delay(100);} }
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
    const reload=async()=>{const old=await evaluate('performance.timeOrigin');await command('Page.reload');await wait(`performance.timeOrigin!==${old}&&document.readyState==='complete'`);};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};

    const scenarios=fixture.redesign;assert.ok(scenarios);
    const card=id=>`document.querySelector('[data-requirement-id="${id}"]')`;
    const before=await(await fetch(origin+'/__fixture/evidence')).json();
    for(const count of [2,10,30,100]){
      await command('Page.navigate',{url:origin+'/events/'+scenarios[count]+'/preparation'});
      await wait(`document.querySelectorAll('.ep-checklist-row').length===${count}`);
      await wait(`!document.querySelector('.ep-status-strip').textContent.includes('Consultando')`);
      if(count===10){await evaluate(`(async()=>{const base=document.querySelector('#inventory-panel').dataset.base,csrf=document.querySelector('#inventory-csrf').value;const state=await fetch(base+'/events/${scenarios[count]}/preparation?physical_only=1',{headers:{Accept:'application/json'}}).then(r=>r.json());const row=state.requirements[0];await fetch(base+'/events/${scenarios[count]}/preparation/items/'+row.id,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf,'Idempotency-Key':crypto.randomUUID()},body:JSON.stringify({status:'ready',quantity:'3',notes:'Tres radios apartados; faltan dos.',expected_fingerprint:row.expected_fingerprint})});})()`);await reload();await wait(`document.querySelectorAll('.ep-checklist-row').length===10`);}
      assert.equal(await evaluate(`!![...document.querySelectorAll('.ep-checklist-row input, .ep-checklist-row textarea')].find(n=>n.tagName==='TEXTAREA')`),false,'Observaciones ocultas');
      assert.equal(await evaluate(`!![...document.querySelectorAll('.ep-row-name')].find(n=>['N/A','undefined','null'].some(text=>n.textContent.includes(text)))`),false,'Sin marcadores vacíos');
      assert.equal(await evaluate(`!![...document.querySelectorAll('.ep-header-tools > .ep-secondary')].length`),false,'Sin tarjetas grandes de PDF');
      for(const [name,width,height] of [['escritorio',1440,900],['ipad-horizontal',1194,834],['ipad-vertical',768,1024],['movil',390,844]]){
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(120);
        assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Overflow '+count+' '+name);
        if(count===10||count===100){const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,`preparacion-${count}-${name}.png`),Buffer.from(shot.data,'base64'));}
      }
      if(count===2){
        await evaluate(`[...document.querySelectorAll('button')].find(n=>n.textContent==='Finalizar preparación').click()`);await wait(`document.querySelector('dialog[open] form')`);
        await evaluate(`document.querySelector('dialog[open] form').requestSubmit()`);await wait(`!document.querySelector('dialog').open&&document.querySelector('.ep-compact-header')`);
        const sealed=await evaluate(`fetch(document.querySelector('#inventory-panel').dataset.base+'/events/${scenarios[count]}/technician-sheet',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(r=>r.data.sheet.warehouse_review.sealed)`);
        assert.equal(sealed,true,'Finalizar no exige inventario registrado');results.push({complete_with_inventory_pending:true});
      }
      if(count===100){
        await evaluate(`document.querySelectorAll('.ep-checklist-row')[99].scrollIntoView({block:'start'})`);await delay(100);
        assert.ok(await evaluate(`document.querySelectorAll('.ep-checklist-row')[99].getBoundingClientRect().bottom<=document.querySelector('.ep-operation-bar').getBoundingClientRect().top+2`),'La última partida queda accesible sobre la barra');
      }
      if(count===10){
        const id=await evaluate(`document.querySelector('.ep-checklist-row').dataset.requirementId`);
        // Autosave updates one row while preserving the rest of the checklist.
        await evaluate(`window.unchangedRow=document.querySelectorAll('.ep-checklist-row')[1];(()=>{const n=${card(id)}.querySelector('input');n.value='4';n.dispatchEvent(new Event('input',{bubbles:true}));})()`);
        await wait(`${card(id)}.querySelector('.ep-row-quantity strong').textContent.startsWith('4 /')`);
        assert.ok(await evaluate(`window.unchangedRow===document.querySelectorAll('.ep-checklist-row')[1]`),'No remontar las otras filas');
        await evaluate(`${card(id)}.querySelector('details').open=true;[...${card(id)}.querySelectorAll('button')].find(n=>n.textContent==='Observaciones').click()`);
        await wait(`document.querySelector('dialog[open] textarea')`);
        assert.equal(await evaluate(`document.querySelector('dialog[open] textarea').value`),'Tres radios apartados; faltan dos.');
        await evaluate(`document.querySelector('dialog[open] textarea').value='Cuatro radios, falta uno';document.querySelector('dialog[open] form').requestSubmit()`);
        await wait(`!document.querySelector('dialog').open&&document.querySelectorAll('.ep-checklist-row').length===10`);
        await evaluate(`[...document.querySelectorAll('.ep-header-tools>button')].find(n=>n.textContent==='Responsable').click()`);
        await wait(`document.querySelector('dialog[open] select')`);
        assert.ok(await evaluate(`Number(document.querySelector('dialog[open] select').value)>0`),'Precarga equipo ya asignado');
        await evaluate(`document.querySelector('dialog[open] [name=planned_departure_at]').value='2026-12-20T18:00';document.querySelector('dialog[open] form').requestSubmit()`);
        await wait(`!document.querySelector('dialog').open&&document.querySelector('.ep-compact-header')?.textContent.includes('Lucía')`);
        await evaluate(`[...document.querySelectorAll('.ep-header-tools>button')].find(n=>n.textContent==='Responsable').click()`);await wait(`document.querySelector('dialog[open] select')`);
        assert.equal(await evaluate(`document.querySelector('[name=planned_departure_at]').value`),'2026-12-20T18:00');
        await evaluate(`document.querySelector('#inventory-dialog-close').click()`);
        await evaluate(`document.querySelector('[aria-label="Buscar partida"]').value='inexistente';document.querySelector('[aria-label="Buscar partida"]').dispatchEvent(new Event('input'))`);
        assert.equal(await evaluate(`document.querySelectorAll('.ep-checklist-row:not([hidden])').length`),0);
        await reload();await wait(`document.querySelectorAll('.ep-checklist-row').length===10`);assert.equal(await evaluate(`document.querySelector('[aria-label="Buscar partida"]').value`),'inexistente');
      }
      if(count===30){
        await command('Emulation.setDeviceMetricsOverride',{width:768,height:1024,deviceScaleFactor:1,mobile:false});
        await evaluate(`document.documentElement.style.fontSize='200%'`);await delay(100);
        assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Texto 200% sin desbordamiento');
        const enlarged=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'texto-ampliado-ipad.png'),Buffer.from(enlarged.data,'base64'));
        await evaluate(`document.documentElement.style.fontSize=''`);
      }
      results.push({articles:count,compact_rows:true,no_overflow:true});
    }
    // Single-unit direct preparation and individually identified equipment use real API persistence.
    await evaluate(`(async()=>{const base=document.querySelector('#inventory-panel').dataset.base,csrf=document.querySelector('#inventory-csrf').value;const state=await fetch(base+'/events/${scenario.event_id}/preparation?physical_only=1',{headers:{Accept:'application/json'}}).then(r=>r.json());for(const row of state.requirements){if(row.status==='pending')continue;await fetch(base+'/events/${scenario.event_id}/preparation/items/'+row.id,{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf,'Idempotency-Key':crypto.randomUUID()},body:JSON.stringify({status:'pending',expected_fingerprint:row.expected_fingerprint})});}})()`);
    await command('Page.navigate',{url:origin+'/events/'+scenario.event_id+'/preparation'});await wait(`document.querySelectorAll('.ep-checklist-row').length===3`);
    const [single,multiple,identified]=scenario.requirements;
    await evaluate(`${card(single)}.querySelector('[data-ep-ready]').click()`);await wait(`${card(single)}?.dataset.preparationState==='prepared'`);
    assert.equal(await evaluate(`${card(single)}.textContent.includes('Vincular referencia')`),false,'Equipo manual preparado no solicita producto');
    await evaluate(`[...${card(identified)}.querySelectorAll('button')].find(n=>n.textContent==='Seleccionar unidades').click()`);await wait(`document.querySelector('dialog[open] [name=asset_codes]')`);
    await evaluate(`document.querySelector('[name=asset_codes]').value='TOOL-MANUAL-1';document.querySelector('dialog[open] form').requestSubmit()`);await wait(`!document.querySelector('dialog').open&&${card(identified)}?.dataset.preparationState==='prepared'`);
    const menuId=multiple;
    await evaluate(`${card(menuId)}.querySelector('details').open=true;[...${card(menuId)}.querySelectorAll('button')].find(n=>n.textContent==='Registrar faltante').click()`);await wait(`${card(menuId)}?.dataset.preparationState==='missing'`);
    await evaluate(`[...document.querySelectorAll('.ep-filter-chips button')].find(n=>n.textContent.startsWith('Faltantes')).click()`);
    assert.equal(await evaluate(`document.querySelectorAll('.ep-checklist-row:not([hidden])').length`),1);
    await evaluate(`[...document.querySelectorAll('.ep-filter-chips button')].find(n=>n.textContent.startsWith('Todos')).click();${card(menuId)}.querySelector('details').open=true;[...${card(menuId)}.querySelectorAll('button')].find(n=>n.textContent==='Marcar pendiente').click()`);await wait(`${card(menuId)}?.dataset.preparationState==='pending'`);
    await evaluate(`document.querySelector('.ep-header-tools>details').open=true;document.querySelector('.ep-header-tools .ep-secondary').open=true`);
    await wait(`document.querySelector('.ep-header-tools .ep-secondary button')`);
    await evaluate(`document.querySelector('.ep-header-tools .ep-secondary button').click()`);
    await wait(`document.querySelector('.ep-header-tools .ep-secondary a')`);
    const pdfUrl=await evaluate(`document.querySelector('.ep-header-tools .ep-secondary a').href`);
    const pdfResponse=await fetch(pdfUrl);assert.equal(pdfResponse.status,200);assert.match(pdfResponse.headers.get('content-type'),/pdf/);
    await command('Page.navigate',{url:origin+'/events/'+scenario.event_id+'/technician-sheet#history'});await wait(`document.querySelector('#sheet-history')?.textContent.includes('Historial de revisiones')`);
    results.push({filters_work:true,missing_and_pending_persist:true,pdf_downloads:true,history_deep_link:true,large_text_no_overflow:true});
    const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const key of ['balances_hash','movements','allocations','pickings'])assert.equal(after[key],before[key],key+' no debe cambiar al preparar');
    results.push({one_tap:true,manual_prepared_without_link_prompt:true,identified_manual_selection:true,notes_persist:true,assignment_and_time_prefilled:true,search_retained:true,other_rows_preserved:true,stock_unchanged:true});
    await writeFile(join(output,'aceptacion-ui.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();browser.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
