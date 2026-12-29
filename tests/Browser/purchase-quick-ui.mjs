import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8798';
const output=resolve(process.argv[3]||'/private/tmp/psr-purchase-quick-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-simple-tracking-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
const runtimeErrors=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.method==='Runtime.exceptionThrown')runtimeErrors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);const r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
const model=`Alpine.$data(document.querySelector('.purchase-quick'))`;
try {
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
 assert.ok(port,'Chrome iniciado');const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();const page=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await page.command('Page.enable');await page.command('Runtime.enable');
 const shot=async name=>{const s=await page.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(s.data,'base64'));};
 const key=async key=>{await page.command('Input.dispatchKeyEvent',{type:'keyDown',key,code:key,windowsVirtualKeyCode:{Enter:13,Tab:9,ArrowDown:40,Escape:27}[key]||0});await page.command('Input.dispatchKeyEvent',{type:'keyUp',key,code:key});};
 await page.command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
 await page.command('Page.navigate',{url:origin+'/panel/purchases/create'});await page.wait(`window.Alpine&&document.querySelector('[data-purchase-workspace]')&&Alpine.$data(document.querySelector('[data-purchase-workspace]')).form.items.length`);await shot('antes-escritorio');
 let baselineClicks=0;
 const click=async expression=>{const rect=await page.evaluate(`(()=>{const element=${expression};element.scrollIntoView({block:'center'});const r=element.getBoundingClientRect();return{x:r.x+r.width/2,y:r.y+r.height/2};})()`);await page.command('Input.dispatchMouseEvent',{type:'mousePressed',button:'left',clickCount:1,...rect});await page.command('Input.dispatchMouseEvent',{type:'mouseReleased',button:'left',clickCount:1,...rect});baselineClicks++;};
 const baselineStart=performance.now();
 for(let i=0;i<10;i++){
  await click(`document.querySelectorAll('[data-purchase-line]')[${i}].querySelector('select')`);await key('ArrowDown');await key('Enter');
  await click(`document.querySelectorAll('[data-purchase-line]')[${i}].querySelector('input[aria-label^="Cantidad"]')`);await page.command('Input.insertText',{text:'2'});
  await click(`document.querySelectorAll('[data-purchase-line]')[${i}].querySelector('input[aria-label^="Costo"]')`);await page.command('Input.insertText',{text:'5.00'});
  if(i<9){await click(`[...document.querySelectorAll('button')].find(button=>button.textContent.trim()==='Agregar concepto')`);await page.wait(`Alpine.$data(document.querySelector('[data-purchase-workspace]')).form.items.length===${i+2}`);}
 }
 const baselineMs=Math.round(performance.now()-baselineStart);
 await page.evaluate(`Alpine.$data(document.querySelector('[data-purchase-workspace]')).markPristine()`);
 await page.command('Page.navigate',{url:origin+'/panel/purchases/quick-capture'});await page.wait(`window.Alpine&&document.querySelector('.purchase-quick')&&${model}.config.user&&${model}.recent`);
 const evidenceBefore=await(await fetch(origin+'/__fixture/evidence')).json();
 const purchasesBefore=(await(await fetch(origin+'/inventory/operations/purchases')).json()).total;
 const keyboardStart=performance.now();let keyboardEvents=0;
 for(let row=0;row<10;row++){
  if(row===0)await page.evaluate(`document.querySelector('[data-capture-row] [role=combobox]').focus()`);
  else await page.wait(`document.activeElement===document.querySelectorAll('[data-capture-row]')[${row}].querySelector('[role=combobox]')`);
  await page.command('Input.insertText',{text:'TEST-POS-1'});
  await page.wait(`${model}.payload.items[${row}].matches?.length>0`);
  await key('ArrowDown');await key('Enter');keyboardEvents+=2;
  await page.wait(`document.activeElement?.dataset.field==='quantity'`);
  await page.command('Input.insertText',{text:'2'});await key('Enter');keyboardEvents++;
  await page.wait(`document.activeElement?.dataset.field==='unit_cost'`);
  await page.command('Input.insertText',{text:'5.00'});await key('Enter');keyboardEvents++;
  await page.wait(`${model}.payload.items.length===${row+2}`);
 }
 const keyboardMs=Math.round(performance.now()-keyboardStart);
 await key('Enter');await key('Enter');assert.equal(await page.evaluate(`${model}.payload.items.length`),11,'Enter repetido no duplica renglones vacíos');
 await page.evaluate(`${model}.payload.purchase_date='2026-12-28';${model}.payload.tax='0.00';${model}.payload.warehouse_location_id=${model}.config.locations[0].id;${model}.payload.supplier_name='Proveedor sintético';${model}.changed()`);
 await page.wait(`!${model}.saving`);await page.evaluate(`${model}.saveDraft()`);await page.wait(`!${model}.saving&&!${model}.pending`);
 assert.equal(await page.evaluate(`${model}.error`),'',await page.evaluate(`${model}.error`));
 await page.command('Page.reload');await page.wait(`window.Alpine&&document.querySelector('.purchase-quick')&&${model}.recovery`);
 await page.evaluate(`${model}.recoverLocal()`);await page.wait(`${model}.payload.items.length===11`);
 const results=[];
 for(const [name,width,height,font]of[['escritorio',1440,1000,16],['ipad',820,1180,16],['iphone',390,844,16],['android',412,915,16],['texto-ampliado',390,844,24]]){
  await page.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await page.evaluate(`document.documentElement.style.fontSize='${font}px';window.scrollTo(0,0)`);await delay(100);
  assert.ok(await page.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),name+' sin desbordamiento');await shot(name);
  results.push({viewport:name,no_overflow:true});
 }
 const pasted='Descripción\tCantidad\tCosto unitario\nArtículo con precio\t3\t4.50';
 await page.evaluate(`${model}.mode='paste';${model}.paste=${JSON.stringify(pasted)};${model}.preparePaste();${model}.matchPreview()`);
 await page.wait(`!${model}.busy&&${model}.preview[0]?.presentation_id`);assert.equal(await page.evaluate(`${model}.preview[0].reviewed`),false);
 await page.evaluate(`${model}.applyPreview()`);assert.equal(await page.evaluate(`${model}.preview.length`),1,'La revisión explícita es obligatoria');
 await page.evaluate(`${model}.preview[0].reviewed=true;${model}.applyPreview()`);assert.equal(await page.evaluate(`${model}.payload.items.length`),11);
 await page.evaluate(`${model}.mode='scan'`);await shot('escanear-sin-configuracion');
 await page.evaluate(`${model}.mode='manual';${model}.saveDraft()`);await page.wait(`!${model}.saving&&!${model}.pending`);
 assert.deepEqual(await(await fetch(origin+'/__fixture/evidence')).json(),evidenceBefore,'Capturar y recuperar no crea compras ni mueve inventario');
 assert.equal((await(await fetch(origin+'/inventory/operations/purchases')).json()).total,purchasesBefore,'Capturar y recuperar no crea compras');
 await page.evaluate(`${model}.reviewConfirmed=true;${model}.confirmPurchase()`);await page.wait(`location.pathname.startsWith('/panel/purchases/')&&Number(location.pathname.split('/').at(-1))>0`);
 await page.wait(`window.Alpine&&document.querySelector('[data-purchase-workspace]')&&Alpine.$data(document.querySelector('[data-purchase-workspace]')).purchase`);
 assert.equal(await page.evaluate(`Alpine.$data(document.querySelector('[data-purchase-workspace]')).purchase.status`),'received');await shot('compra-registrada-con-ingreso');
 assert.equal((await(await fetch(origin+'/inventory/operations/purchases')).json()).total,purchasesBefore+1);
 assert.deepEqual(runtimeErrors,[],'Sin errores JavaScript ni Alpine');
 results.push({keyboard_lines:10,keyboard_events:keyboardEvents,typing_events:30,pointer_selections_during_quick_capture:0,keyboard_elapsed_ms:keyboardMs,baseline_pointer_clicks:baselineClicks,baseline_elapsed_ms:baselineMs,baseline_note:'Recorrido automatizado con 10 conceptos sintéticos; no mide tiempo humano ni lectura de papel',draft_recovery:true,review_before_paste:true,draft_without_inventory_side_effects:true,receipt_at_registration:true});
 await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
