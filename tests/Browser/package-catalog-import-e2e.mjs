import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797',pdf=process.argv[2];assert.ok(pdf,'Pass the explicitly supplied catalog PDF path.');
const output=resolve('docs/implementacion/importacion-catalogo-paquetes/evidencia');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-catalog-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}assert.ok(port);
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map();socket.addEventListener('message',event=>{const m=JSON.parse(event.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});
 const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),30000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async expression=>{for(let i=0;i<250;i++){if(await evaluate(expression))return;await delay(100);}throw Error('State not reached: '+expression+' · '+await evaluate(`document.querySelector('[data-catalog-status]')?.textContent`));};
 await command('Page.enable');await command('Runtime.enable');await command('Network.enable');await command('Network.setBlockedURLs',{urls:['*photos.app.goo.gl*','*facebook.com*','*youtube*','*vimeo*','*fonts.googleapis*','*fonts.gstatic*']});
 const before=await(await fetch(origin+'/__fixture/evidence')).json();assert.ok(before.database.startsWith('/private/tmp/psr-event-operations-'));
 await command('Page.navigate',{url:origin+'/settings/packages/import-catalog'});await wait(`!!document.querySelector('[data-catalog-file-form]')`);
 const input=await command('Runtime.evaluate',{expression:`document.querySelector('input[name=document]')`,returnByValue:false});await command('DOM.setFileInputFiles',{objectId:input.result.objectId,files:[pdf]});
 await evaluate(`document.querySelector('[data-catalog-file-form]').requestSubmit()`);
 await wait(`document.querySelectorAll('[data-import-item]').length===14`);
 const choose=async(index,action)=>{await evaluate(`(()=>{const s=document.querySelector('[data-import-item="${index}"] select');s.value=${JSON.stringify(action)};s.dispatchEvent(new Event('change',{bubbles:true}));})()`);};
 await choose(0,'update');await choose(1,'rename');
 await evaluate(`(()=>{const input=document.querySelector('[data-import-item="1"] input');input.value='Fiesta especial del catálogo';input.dispatchEvent(new Event('input',{bubbles:true}));})()`);
 const viewports=[];
 for(const [name,width,height]of [['telefono',390,844],['ipad',820,1180],['escritorio',1440,1000]]){
  await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<500});await evaluate('window.scrollTo(0,0)');await delay(250);assert.equal(await evaluate('document.documentElement.scrollWidth>innerWidth+1'),false,name+' overflow');const shot=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'revision-'+name+'.png'),Buffer.from(shot.data,'base64'));viewports.push({name,width,height,no_horizontal_overflow:true});
 }
 const click=label=>evaluate(`[...document.querySelectorAll('[data-catalog-content] button')].find(b=>b.textContent===${JSON.stringify(label)}).click()`);
 await click('Importar 14 servicios');await wait(`document.querySelector('[data-catalog-content]')?.textContent.includes('¿Deseas agregarlos a la landing page?')`);
 const id=await evaluate(`new URL(location.href).searchParams.get('import')`);
 const state=await evaluate(`fetch('/inventory/operations/packages/catalog-imports/${id}',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(r=>r.data)`);
 assert.equal(state.status,'imported');assert.equal(state.result.items.filter(i=>i.action==='updated').length,1);assert.equal(state.result.items.filter(i=>i.action==='created').length,13);assert.equal(state.landing_decision,null);
 const prior=await evaluate(`fetch('/paquetes',{headers:{Accept:'application/json'}}).then(r=>r.json())`);assert.equal(prior.total,1);assert.equal(prior.items[0].price.amount_cents,50000);
 await command('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true});await evaluate(`document.querySelector('[data-catalog-content] section').scrollIntoView({block:'start'})`);await delay(250);const prompt=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'pregunta-landing.png'),Buffer.from(prompt.data,'base64'));
 await evaluate(`(()=>{const box=document.querySelector('[data-catalog-content] input[type=checkbox]');box.checked=true;box.dispatchEvent(new Event('change',{bubbles:true}));})()`);await click('Sí, agregar a la landing');await wait(`document.querySelector('[data-catalog-content]')?.textContent.includes('ya están disponibles en la landing')`);
 const published=await evaluate(`fetch('/paquetes',{headers:{Accept:'application/json'}}).then(r=>r.json())`);assert.equal(published.total,14);
 const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const key of ['movements','allocations','pickings','balances_hash'])assert.equal(after[key],before[key],key+' unchanged');
 await command('Page.reload');await wait(`document.querySelector('[data-catalog-content]')?.textContent.includes('ya están disponibles en la landing')`);
 const result={source:'user-supplied PDF; temporary database only',detected:14,created:13,updated:1,renamed_without_overwriting:true,previous_landing_preserved_before_decision:true,published_only_after_confirmation:true,public_services:14,inventory_unchanged:true,reload_recovers_completed_import:true,viewports};await writeFile(join(output,'web.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
