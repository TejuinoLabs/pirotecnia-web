import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797',fixture=JSON.parse(await readFile(process.argv[2],'utf8'));assert.ok(fixture.scenario.design);
const output=resolve('docs/implementacion/disenador-espectaculos/evidencia');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-show-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}assert.ok(port);
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map();socket.addEventListener('message',event=>{const m=JSON.parse(event.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});
 const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),30000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async expression=>{for(let i=0;i<250;i++){if(await evaluate(expression))return;await delay(100);}throw Error('State not reached: '+expression+' · '+await evaluate(`document.querySelector('.sd-notice')?.textContent`));};
 await command('Page.enable');await command('Runtime.enable');await command('Network.enable');await command('Network.setBlockedURLs',{urls:['*photos.app.goo.gl*','*facebook.com*','*youtube*','*vimeo*','*fonts.googleapis*','*fonts.gstatic*']});
 const errors=[];socket.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.text+' '+(m.params.exceptionDetails.exception?.description||''));});
 await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1100,deviceScaleFactor:1,mobile:false});
 const before=await(await fetch(origin+'/__fixture/evidence')).json();assert.ok(before.database.startsWith('/private/tmp/psr-event-operations-'));
 await command('Page.navigate',{url:origin+'/panel/show-designer'});
 await wait(`window.Alpine && document.querySelector('[x-data^="showDesignList"]') && Alpine.$data(document.querySelector('[x-data^="showDesignList"]')).canCreate`);
 await evaluate(`(async()=>{const root=Alpine.$data(document.querySelector('[x-data^="showDesignList"]'));root.newDesign();root.createForm.name='Noche de celebración · prueba de navegador';await root.$nextTick();document.querySelector('dialog[x-ref="createDialog"] form').requestSubmit();})()`);

 const vm=`Alpine.$data(document.querySelector('.sd-editor'))`;
 await wait(`window.Alpine && document.querySelector('.sd-editor') && ${vm}.runtime() && ${vm}.effects.length>=4 && !${vm}.assetBusy`);
 const designId=await evaluate(`${vm}.runtime().id`);
 const clickText=async text=>evaluate(`(()=>{const b=[...document.querySelectorAll('.sd-editor button')].find(b=>b.textContent.trim()===${JSON.stringify(text)});if(!b)throw Error('Button missing');b.click();})()`);
 for(const id of [fixture.scenario.effects['bomba-2'],fixture.scenario.effects['bomba-8'],fixture.scenario.effects['cake-49']]){
  await evaluate(`document.querySelector('[data-effect-id="${id}"] .sd-effect-preview').click()`);await wait(`!${vm}.assetBusy`);
 }
 await wait(`${vm}.doc.items.length===3`);assert.equal(await evaluate(`document.querySelectorAll('.sd-clip').length`),3);
 const fill=async(model,value)=>evaluate(`(()=>{const input=document.querySelector('[x-model="${model}"]');input.value=${JSON.stringify(value)};input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));})()`);
 await fill('props.rotation','25');await fill('props.x','0.72');
 assert.equal(await evaluate(`${vm}.doc.items.find(i=>${vm}.selectedIds.includes(i.id)).rotation`),25);
 await clickText('Duplicar');await wait(`${vm}.doc.items.length===4`);await clickText('Deshacer');await wait(`${vm}.doc.items.length===3`);await clickText('Rehacer');await wait(`${vm}.doc.items.length===4`);
 // Verify the same seek reconstructs the same Canvas pixels after play and pause.
 const checksum=()=>evaluate(`(async()=>{const c=document.querySelector('canvas');const raw=c.getContext('2d').getImageData(0,0,c.width,c.height).data;return [...new Uint8Array(await crypto.subtle.digest('SHA-256',raw))].map(n=>n.toString(16).padStart(2,'0')).join('');})()`);
 await evaluate(`${vm}.seek(500)`);const at500=await checksum();await clickText('Reproducir');await wait(`${vm}.playhead>850`);await clickText('Pausar');const paused=await evaluate(`${vm}.playhead`);await delay(150);assert.equal(await evaluate(`${vm}.playhead`),paused);await evaluate(`${vm}.seek(500)`);assert.equal(await checksum(),at500);await clickText('Detener');assert.equal(await evaluate(`${vm}.playhead`),0);
 await clickText('Guardar / recuperar');await wait(`!${vm}.dirty&&!${vm}.saving`);const revision=await evaluate(`${vm}.revision`);assert.ok(revision>=2);
 const viewports=[];
 for(const width of [1440,820,390]){await command('Emulation.setDeviceMetricsOverride',{width,height:1100,deviceScaleFactor:1,mobile:width===390});await delay(150);const state=await evaluate(`({width:innerWidth,scroll:document.documentElement.scrollWidth})`);assert.ok(state.scroll<=width+1,JSON.stringify(state));viewports.push(state);await evaluate(`${vm}.seek(1250)`);const shot=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,`editor-${width}.png`),Buffer.from(shot.data,'base64'));}
 const loaded=new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(Error('Reload timeout')),20000);const listener=event=>{const m=JSON.parse(event.data);if(m.method==='Page.loadEventFired'){clearTimeout(timer);socket.removeEventListener('message',listener);resolve();}};socket.addEventListener('message',listener);});await command('Page.reload');await loaded;await wait(`window.Alpine && document.querySelector('.sd-editor') && ${vm}.doc.items.length===4 && !${vm}.assetBusy`);assert.equal(await evaluate(`${vm}.doc.items.filter(i=>i.rotation===25).length`),2);
 const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const key of ['movements','allocations','balances_hash','pickings','physical_items'])assert.equal(after[key],before[key],key+' unchanged');
 await command('Page.navigate',{url:origin+'/panel/show-designer/designs/'+designId+'/presentation'});await wait(`window.Alpine&&document.querySelector('.sd-editor')&&${vm}.presentation&&${vm}.doc.items.length===4&&!${vm}.assetBusy`);
 assert.equal(await evaluate(`getComputedStyle(document.querySelector('.sd-editor-tools')).display`),'none');assert.equal(await evaluate(`${vm}.canEdit`),false);assert.equal(await evaluate(`document.querySelector('header.main-header,aside.main-sidebar')===null`),true);
 await evaluate(`${vm}.seek(1000)`);const presentation=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'presentacion.png'),Buffer.from(presentation.data,'base64'));
 assert.deepEqual(errors,[]);const result={synthetic_database:true,user_gifs:true,instances:4,simultaneous:true,rotation:25,undo_redo:true,central_clock_pause_seek:true,pixel_seek_identical:true,save_reload:true,revision,viewports,presentation_without_admin_tools:true,inventory_unchanged:true,console_errors:errors};await writeFile(join(output,'web.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
