import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797',output=resolve(process.argv[3]||'/private/tmp/psr-event-connected-ui');
const phase=process.argv[4]||'prepare';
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

    const fixture=await(await fetch(origin+'/__fixture/connected')).json(),scenario=fixture.scenario;
    const click=async text=>{await evaluate(`(()=>{const b=[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===${JSON.stringify(text)});if(!b)throw Error('Botón no encontrado: '+${JSON.stringify(text)});b.click();})()`);};
    const navigate=async path=>{await command('Page.navigate',{url:origin+path});await wait(`document.querySelector('#inventory-content')&&document.querySelector('#inventory-content').getAttribute('aria-busy')!=='true'`);};
    const prepare=async event=>{
      await navigate('/events/'+event+'/preparation');await wait(`document.querySelector('.ep-requirement')`);
      for(let i=0;i<10;i++){const exists=await evaluate(`!!document.querySelector('[data-ep-ready]:not(:disabled)')`);if(!exists)break;await evaluate(`document.querySelector('[data-ep-ready]:not(:disabled)').click()`);await delay(250);await wait(`!document.querySelector('#inventory-content').hasAttribute('aria-busy')||document.querySelector('#inventory-content').getAttribute('aria-busy')==='false'`);}
      await click('Finalizar preparación');await wait(`document.querySelector('dialog[open] form')`);await evaluate(`document.querySelector('dialog[open] form').requestSubmit(document.querySelector('dialog[open] button[type=submit]'))`);await wait(`!document.querySelector('dialog[open]')`);await delay(250);
      results.push({event,prepared_through_panel:true});
    };
    if(phase==='prepare'){
      if(!fixture.departures.length){for(const event of scenario.events)await prepare(event);
      await navigate('/panel/events/preparations');await wait(`document.querySelectorAll('.ep-board-event').length>=2`);
      for(const id of scenario.events)await evaluate(`(()=>{const c=[...document.querySelectorAll('.ep-board-event')].find(c=>c.querySelector('h3').textContent.startsWith('#${id} ·'));if(!c)throw Error('Evento no encontrado');c.querySelector('input[type=checkbox]').click();})()`);
      await click('Crear salida (2)');await wait(`document.querySelector('form input[name=review]')`);await evaluate(`document.querySelector('input[name=review]').click();document.querySelector('input[name=review]').closest('form').requestSubmit()`);await wait(`document.querySelector('#inventory-content h2')?.textContent.startsWith('SAL-')`);
      await evaluate(`const d=[...document.querySelectorAll('details')].find(d=>d.querySelector('summary')?.textContent==='Equipo, cambios y cierre');d.open=true;`);
      await click('Asignar kit disponible');await wait(`!![...document.querySelectorAll('button')].find(b=>b.textContent.includes('Kit de aceptación'))`);await evaluate(`const b=[...document.querySelectorAll('button')].find(b=>b.textContent.includes('Kit de aceptación'));b.click()`);await delay(400);
      }
      await prepare(scenario.events[0]);
      await navigate('/panel/events/preparations');await wait(`document.querySelector('#inventory-content h2')?.textContent.startsWith('SAL-')||!![...document.querySelectorAll('button')].find(b=>b.textContent==='Abrir salida agrupada')`);if(!await evaluate(`document.querySelector('#inventory-content h2')?.textContent.startsWith('SAL-')`))await click('Abrir salida agrupada');await wait(`!![...document.querySelectorAll('button')].find(b=>b.textContent==='Revisar cambios de preparación')`);await click('Revisar cambios de preparación');await wait(`!![...document.querySelectorAll('button')].find(b=>b.textContent==='Revisar cambios de preparación'&&!b.disabled)`);await wait(`document.querySelector('form input[name^=q]')`);
      await evaluate(`(()=>{const f=[...document.querySelectorAll('form')].find(f=>f.querySelector('h3')?.textContent==='Registrar entrega');if(!f)throw Error('No hay formulario de entrega');for(const input of f.querySelectorAll('input[name^=q]')){const match=input.closest('label').textContent.match(/Pendiente ([0-9.]+)/);if(!match)throw Error('Cantidad pendiente no visible');input.value=match[1];input.dispatchEvent(new Event('input',{bubbles:true}));}f.requestSubmit();})()`);await wait(`document.querySelector('#inventory-content')?.textContent.includes('Entregado 3.000')`);
      const final=await(await fetch(origin+'/__fixture/connected')).json();assert.equal(final.departures.length,1);assert.equal(final.movements.length,0,'La entrega previa a recepción no mueve custodia');
      results.push({departure:final.departures[0].folio,kit:scenario.kit,delivery_through_panel:true,no_custody_before_independent_receipt:true});
    } else {
      await navigate('/panel/events/preparations');await wait(`!![...document.querySelectorAll('button')].find(b=>b.textContent==='Salidas y recepción')`);await click('Salidas y recepción');await wait(`!![...document.querySelectorAll('button')].find(b=>b.textContent==='Abrir salida')`);await evaluate(`(()=>{const card=[...document.querySelectorAll('.ep-secondary')].find(c=>c.textContent.includes(${JSON.stringify(fixture.departures[0].folio)}));if(!card)throw Error('No se encontró la salida conectada');[...card.querySelectorAll('button')].find(b=>b.textContent==='Abrir salida').click();})()`);await delay(400);
    }
    for(const [name,width,height]of [['escritorio',1440,900],['ipad',768,1024],['movil',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(200);assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+2`),'Desbordamiento '+name);const image=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,phase+'-'+name+'.png'),Buffer.from(image.data,'base64'));results.push({viewport:name,no_horizontal_overflow:true});
    }
    await writeFile(join(output,phase+'.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();browser.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
