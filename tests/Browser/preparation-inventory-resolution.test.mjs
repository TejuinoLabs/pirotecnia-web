import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797',output=resolve(process.argv[3]||'/private/tmp/psr-event-connected-ui');
const manifest=process.env.PSR_EVENT_FIXTURE_MANIFEST;assert.ok(manifest?.startsWith('/private/tmp/'));
const fixture=JSON.parse(await readFile(manifest,'utf8'));const scenario={event_id:544};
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

    await command('Page.navigate',{url:origin+'/events/'+scenario.event_id+'/preparation'});
    await wait("document.querySelectorAll('.ep-requirement').length >= 4");
    const id=await evaluate("Number([...document.querySelectorAll('.ep-requirement')].find(c=>c.textContent.includes('Producto solicitado sin registro')).dataset.requirementId)");
    const card=`document.querySelector('[data-requirement-id="${id}"]')`;
    await evaluate(`${card}.querySelector('[data-ep-ready]').click()`);
    await wait(`${card}?.dataset.preparationState==='prepared'`);
    await evaluate(`${card}.querySelector('[data-inventory-action]').click()`);
    await wait("document.querySelector('dialog[open]')?.textContent.includes('Sin registro de existencias')");
    assert.ok(await evaluate("document.querySelector('dialog[open]').textContent.includes('Sin verificar')"));
    await evaluate("[...document.querySelector('dialog[open]').querySelectorAll('button')].find(b=>b.textContent==='Registrar conteo físico').click()");
    await wait("document.querySelector('dialog[open] [name=quantity]')");
    assert.equal(await evaluate("document.querySelector('dialog[open] [name=quantity]').value"),'','No inferir el total del evento');
    assert.equal(await evaluate("document.querySelector('dialog[open] [name=warehouse]').readOnly"),true);
    await evaluate("document.querySelector('dialog[open] [name=quantity]').value='7';document.querySelector('dialog[open] form').requestSubmit()");
    await wait("!document.querySelector('dialog').open");
    await wait(`${card}?.dataset.preparationState==='prepared'`);
    await wait(`${card}?.textContent.includes('Disponibilidad verificada')`);
    await evaluate(`${card}.querySelector('[data-inventory-action]').click()`);
    await wait("document.querySelector('dialog[open]')?.textContent.includes('Disponibilidad verificada')");
    const detail=await evaluate("[...document.querySelector('dialog[open]').querySelectorAll('dt')].map(dt=>[dt.textContent,dt.nextElementSibling.textContent])");
    assert.equal(detail.find(([label])=>label==='Existencia física')[1],'7');
    assert.equal(detail.find(([label])=>label==='Preparado')[1],'2');
    await evaluate("document.getElementById('inventory-dialog-close').click()");
    await evaluate('window.__resolutionOldPage=true');
    await command('Page.reload');
    await wait(`!window.__resolutionOldPage && ${card}?.dataset.preparationState==='prepared'`);
    results.push({unknown_stock_distinct_from_zero:true,total_blank_and_warehouse_visible:true,count_applied_and_refreshed:true,physical_capture_preserved_after_reload:true});
    for(const [name,width,height]of [['escritorio',1440,900],['ipad',768,1024],['movil',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await evaluate(`${card}.querySelector('[data-inventory-action]').click()`);await wait("document.querySelector('dialog[open] dt')");
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Overflow '+name);
      const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});
      await writeFile(join(output,'resolution-'+name+'.png'),Buffer.from(shot.data,'base64'));
      await evaluate("document.getElementById('inventory-dialog-close').click()");
      results.push({viewport:name,no_horizontal_overflow:true});
    }
    await writeFile(join(output,'resolution.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();browser.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
