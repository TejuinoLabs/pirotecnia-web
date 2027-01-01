import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797';
const output=resolve('docs/implementacion/paquetes-versionados/evidencia');
await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-package-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}assert.ok(port);
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map();socket.addEventListener('message',event=>{const m=JSON.parse(event.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});
 const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('State not reached: '+expression);};
 await command('Page.enable');await command('Runtime.enable');await command('Network.enable');await command('Network.setBlockedURLs',{urls:['*youtube*','*vimeo*','*google-analytics*']});
 const fixture=await(await fetch(origin+'/__fixture/evidence')).json();assert.ok(fixture.database.startsWith('/private/tmp/psr-event-operations-'));
 await command('Page.navigate',{url:origin+'/settings/packages/create'});
 await wait(`document.querySelector('[data-package-tabs] button')`);
 const click=text=>evaluate(`[...document.querySelectorAll('.package-configurator button')].find(b=>b.textContent===${JSON.stringify(text)}).click()`);
 const fill=async(label,value)=>evaluate(`(()=>{const l=[...document.querySelectorAll('.pkg-fields label')].find(l=>l.firstChild.textContent===${JSON.stringify(label)});const i=l.querySelector('input,textarea,select');i.value=${JSON.stringify(value)};i.dispatchEvent(new Event('input',{bubbles:true}));})()`);
 await fill('Nombre comercial','Paquete capturado desde interfaz QA');await fill('Descripción corta','Resumen público');await fill('Descripción completa','Servicio para prueba de editor');await fill('Precio base MXN (vacío si requiere cotización)','1500.00');
 await click('Requerimientos');await click('+ Agregar requerimiento');await fill('Nombre descriptivo','Requerimiento genérico sin SKU');await fill('Cantidad comercial (opcional en genéricos)','1.500');await fill('Unidad comercial','servicios');
 await click('Guardar borrador');await wait(`document.querySelector('[data-package-configurator]').dataset.packageId`);
 const results=[];
 for(const [name,width,height]of [['telefono',390,844],['ipad',820,1180],['escritorio',1440,1000]]){
  await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<500});await evaluate('window.scrollTo(0,0)');await delay(250);assert.equal(await evaluate('document.documentElement.scrollWidth>innerWidth+1'),false,name+' overflow');const shot=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'editor-'+name+'.png'),Buffer.from(shot.data,'base64'));results.push({name,width,height,no_horizontal_overflow:true});
 }
 await click('Vista previa comercial');assert.equal(await evaluate(`document.querySelector('[data-package-panel]').textContent.includes('Requerimiento genérico sin SKU')`),false);
 await writeFile(join(output,'web.json'),JSON.stringify({draft_created_from_ui:true,generic_without_sku:true,decimal_commercial_quantity:true,internal_requirement_excluded_from_preview:true,viewports:results},null,2));console.log(JSON.stringify(results));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
