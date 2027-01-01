import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797',pdf=process.argv[2];assert.ok(pdf,'Pass the explicitly supplied catalog PDF path.');
const output=resolve('docs/implementacion/importacion-catalogo-paquetes/evidencia/feedback');await mkdir(output,{recursive:true});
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
 await command('Page.navigate',{url:origin+'/settings/packages/import-catalog'});await wait(`document.readyState==='complete' && !!window.Alpine && !!document.querySelector('[data-catalog-file-form]')`);
 const input=await command('Runtime.evaluate',{expression:`document.querySelector('input[name=document]')`,returnByValue:false});await command('DOM.setFileInputFiles',{objectId:input.result.objectId,files:[pdf]});
 await evaluate(`document.querySelector('[data-catalog-file-form]').requestSubmit()`);await wait(`document.querySelectorAll('[data-import-item]').length===14`);
 const clickConfirm=()=>evaluate(`(()=>{const button=document.querySelector('[data-catalog-confirm]');button.scrollIntoView({block:'center'});button.click();})()`);
 const focusedRow=()=>evaluate(`document.activeElement.closest('[data-import-item]')?.dataset.importItem`);
 await clickConfirm();await wait(`document.activeElement?.getAttribute('aria-invalid')==='true'`);assert.equal(await focusedRow(),'0');
 assert.ok(await evaluate(`(()=>{const r=document.activeElement.getBoundingClientRect();return r.top>=0&&r.bottom<=innerHeight})()`));
 // A different import must never inherit another resource's pending confirmation.
 await evaluate(`(()=>{const key=Object.keys(localStorage).find(k=>k.startsWith('psr:package-catalog:'));const old=JSON.parse(localStorage.getItem(key));old.id=crypto.randomUUID();old.pendingConfirm={revision:999,decisions:[]};localStorage.setItem(key,JSON.stringify(old));})()`);
 await command('Page.reload');await wait(`document.querySelectorAll('[data-import-item]').length===14`);assert.equal(await evaluate(`document.querySelector('[data-catalog-confirm]').textContent`),'Importar 14 servicios');
 for(let i=0;i<14;i++){
  await evaluate(`(()=>{const select=document.querySelector('[data-import-item="${i}"] [data-decision-field="action"]');select.value='update';select.dispatchEvent(new Event('change',{bubbles:true}));})()`);
  await evaluate(`(()=>{const select=document.querySelector('[data-import-item="${i}"] [data-decision-field="target"]');if(!select.value){select.value=[...select.options].find(option=>option.value&&!option.disabled).value;select.dispatchEvent(new Event('change',{bubbles:true}));}})()`);
  if(i!==7)await evaluate(`document.querySelector('[data-import-item="${i}"] [data-decision-field="legacy"]').click()`);
 }
 assert.equal(await evaluate(`Array.from(document.querySelectorAll('[data-decision-field=target]')).some(select=>select.options.length===3)`),true);
 await clickConfirm();await wait(`document.activeElement?.dataset.decisionField==='legacy'`);assert.equal(await focusedRow(),'7');
 await evaluate(`document.querySelector('[data-import-item="7"] [data-decision-field="legacy"]').click()`);
 await evaluate(`(()=>{window.realCatalogFetch=window.fetch;window.confirmBodies=[];window.catalogResponseMode='conflict';window.fetch=async(...args)=>{if(String(args[0]).endsWith('/confirm')){window.confirmBodies.push(args[1].body);if(window.catalogResponseMode==='conflict')return new Response(JSON.stringify({message:'El paquete cambió. Actualiza las coincidencias.'}),{status:409,headers:{'Content-Type':'application/json'}});if(window.catalogResponseMode==='offline')throw new TypeError('Synthetic offline test');await new Promise(resolve=>setTimeout(resolve,300));}return window.realCatalogFetch(...args);};})()`);
 await clickConfirm();await wait(`document.querySelector('[data-catalog-feedback]')?.textContent.includes('El paquete cambió')`);
 await wait(`document.activeElement.hasAttribute('data-catalog-feedback')`);
 assert.ok(await evaluate(`(()=>{const r=document.activeElement.getBoundingClientRect();return r.top>=0&&r.bottom<=innerHeight})()`));
 assert.equal(await evaluate(`document.querySelectorAll('[data-decision-field="legacy"]:checked').length`),14);
 await evaluate(`window.catalogResponseMode='offline'`);await clickConfirm();await wait(`document.querySelector('[data-catalog-confirm]')?.textContent==='Recuperar misma importación'`);
 assert.match(await evaluate(`document.querySelector('[data-catalog-feedback]').textContent`),/sin duplicarlo/);
 await command('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:true});await evaluate(`document.querySelector('[data-catalog-feedback]').scrollIntoView({block:'center'})`);await delay(100);
 assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
 const screenshot=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'error-visible-telefono.png'),Buffer.from(screenshot.data,'base64'));
 await evaluate(`window.catalogResponseMode='success'`);await clickConfirm();await wait(`document.querySelector('[data-catalog-confirm]')?.textContent==='Importando servicios…'`);
 assert.equal(await evaluate(`document.querySelector('[data-catalog-confirm]').disabled`),true);
 await wait(`!!document.querySelector('[data-landing-question]')`);
 assert.equal(await evaluate(`window.confirmBodies[1]===window.confirmBodies[2]`),true);
 const state=await evaluate(`fetch(document.querySelector('[data-package-catalog-import]').dataset.api+'/'+new URLSearchParams(location.search).get('import')).then(r=>r.json()).then(r=>r.data)`);
 assert.equal(state.status,'imported');assert.equal(state.result.items.filter(i=>i.action==='updated').length,14);assert.equal(state.result.items.filter(i=>i.action==='created').length,0);assert.equal(state.landing_decision,null);
 const after=await(await fetch(origin+'/__fixture/evidence')).json();assert.equal(after.movements,before.movements);assert.equal(after.balances_hash,before.balances_hash);
 const result={services:14,updated:14,preexisting_duplicate_target_explicit:true,legacy_contracts_each:2,unresolved_row_focused:true,legacy_ack_focused:true,conflict_visible_at_button:true,selections_preserved:true,network_retry_identical:true,busy_button:true,other_import_cache_isolated:true,landing_prompt:true,publication_not_performed:true,inventory_unchanged:true};await writeFile(join(output,'resultado.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
