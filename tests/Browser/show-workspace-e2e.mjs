import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797',fixture=JSON.parse(await readFile(process.argv[2],'utf8'));assert.ok(fixture.scenario.design);
const output=resolve('docs/implementacion/disenador-espectaculos/evidencia/pantalla-completa');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-show-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}assert.ok(port);
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map();socket.addEventListener('message',event=>{const m=JSON.parse(event.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});
 const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),30000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true,userGesture:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async expression=>{for(let i=0;i<250;i++){if(await evaluate(expression))return;await delay(100);}throw Error('State not reached: '+expression+' · '+await evaluate(`document.querySelector('.sd-notice')?.textContent`));};
 await command('Page.enable');await command('Page.bringToFront');await command('Emulation.setFocusEmulationEnabled',{enabled:true});await command('Runtime.enable');await command('Network.enable');await command('Network.setBlockedURLs',{urls:['*photos.app.goo.gl*','*facebook.com*','*youtube*','*vimeo*','*fonts.googleapis*','*fonts.gstatic*']});
 const errors=[];socket.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.text+' '+(m.params.exceptionDetails.exception?.description||''));});
 await command('Emulation.setDeviceMetricsOverride',{width:1600,height:1000,deviceScaleFactor:1,mobile:false});
 const before=await(await fetch(origin+'/__fixture/evidence')).json();assert.ok(before.database.startsWith('/private/tmp/psr-event-operations-'));
 await command('Page.navigate',{url:origin+'/panel/show-designer'});
 await wait(`window.Alpine && document.querySelector('[x-data^="showDesignList"]') && Alpine.$data(document.querySelector('[x-data^="showDesignList"]')).canCreate`);
 await evaluate(`(async()=>{const root=Alpine.$data(document.querySelector('[x-data^="showDesignList"]'));root.newDesign();root.createForm.name='Edición completa · QA';await root.$nextTick();document.querySelector('dialog[x-ref="createDialog"] form').requestSubmit();})()`);
 const vm=`Alpine.$data(document.querySelector('.sd-editor'))`;
 await wait(`window.Alpine && document.querySelector('.sd-editor') && ${vm}.runtime() && ${vm}.effects.length>=4 && !${vm}.assetBusy`);
 const click=async selector=>{
  await evaluate(`new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))`);
  const box=await evaluate(`(()=>{const e=document.querySelector(${JSON.stringify(selector)});e.scrollIntoView({block:'center',inline:'nearest'});const b=e.getBoundingClientRect();return {x:b.x+b.width/2,y:b.y+b.height/2};})()`);
  assert.equal(await evaluate(`(()=>{const e=document.querySelector(${JSON.stringify(selector)});return e.contains(document.elementFromPoint(${box.x},${box.y}));})()`),true,'Visible click target: '+selector);
  await command('Input.dispatchMouseEvent',{type:'mouseMoved',x:box.x,y:box.y});await command('Input.dispatchMouseEvent',{type:'mousePressed',x:box.x,y:box.y,button:'left',clickCount:1});await command('Input.dispatchMouseEvent',{type:'mouseReleased',x:box.x,y:box.y,button:'left',clickCount:1});
 };
 const fill=async(model,value)=>evaluate(`(()=>{const input=document.querySelector('[x-model="${model}"]');input.value=${JSON.stringify(value)};input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));})()`);
 const snapshot=()=>evaluate(`JSON.stringify(${vm}.doc)`);
 const original=await snapshot();
 await evaluate(`window.qaClock=${vm}.runtime().clock;window.qaState=${vm}.runtime().state;window.qaRenderer=${vm}.runtime().renderer;${vm}.togglePanel('left');${vm}.togglePanel('right');${vm}.toggleTimeline();${vm}.changeZoom(1.5);${vm}.gridVisible=false;${vm}.rememberWorkspace();${vm}.fit();${vm}.toggleTimeline();${vm}.openLibrary();`);
 await delay(2400);assert.equal(await snapshot(),original);assert.equal(await evaluate(`${vm}.dirty`),false);assert.equal(await evaluate(`${vm}.revision`),1);
 await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='native'`);
 assert.equal(await evaluate(`document.fullscreenElement===document.querySelector('.sd-editor')`),true);
 assert.equal(await evaluate(`document.fullscreenElement.contains(document.querySelector('.sd-library'))&&document.fullscreenElement.contains(document.querySelector('.sd-inspector'))&&document.fullscreenElement.contains(document.querySelector('.sd-timeline'))&&document.fullscreenElement.contains(document.querySelector('dialog'))`),true);
 // Native exit and re-entry retain the same runtime, history and document.
 await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});await wait(`${vm}.fullscreenMode==='normal'`);
 await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='native'`);
 await evaluate(`${vm}.seek(800)`);
 for(const id of [fixture.scenario.effects['bomba-2'],fixture.scenario.effects['bomba-8'],fixture.scenario.effects['cake-49']]){await click(`[data-effect-id="${id}"] .sd-effect-preview`);await wait(`!${vm}.assetBusy`);}
 assert.equal(await evaluate(`${vm}.doc.items.length`),3);assert.equal(await evaluate(`${vm}.doc.items.every(i=>i.start_ms===800)`),true);assert.equal(await evaluate(`${vm}.rightOpen`),true);
 await evaluate(`${vm}.$refs.stage.focus()`);
 await command('Input.dispatchKeyEvent',{type:'keyDown',key:'d',code:'KeyD',modifiers:2,windowsVirtualKeyCode:68});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'d',code:'KeyD',modifiers:2,windowsVirtualKeyCode:68});await wait(`${vm}.doc.items.length===4`);
 await command('Input.dispatchKeyEvent',{type:'keyDown',key:'z',code:'KeyZ',modifiers:2,windowsVirtualKeyCode:90});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'z',code:'KeyZ',modifiers:2,windowsVirtualKeyCode:90});await wait(`${vm}.doc.items.length===3`);await evaluate(`${vm}.select(${vm}.doc.items[2],{})`);
 await fill('props.rotation','12.5');
 await evaluate(`(()=>{const slider=document.querySelector('input[aria-label="Rotación visual de la selección"]');slider.value='35';slider.dispatchEvent(new Event('input',{bubbles:true}));slider.dispatchEvent(new Event('change',{bubbles:true}));})()`);
 assert.equal(await evaluate(`${vm}.props.rotation`),35);assert.equal(await evaluate(`${vm}.runtime().state.selected()[0].rotation`),35);
 await evaluate(`${vm}.command('undo')`);assert.equal(await evaluate(`${vm}.props.rotation`),12.5);await evaluate(`${vm}.command('redo')`);
 // Exercise the actual Canvas rotation handle after the fullscreen resize.
 const geometry=await evaluate(`(()=>{const v=${vm},r=v.runtime(),i=r.state.selected()[0],e=r.cache.get(i.effect_id),s=v.visualSettings(),h=r.renderer.handle(i,e,s),box=v.$refs.stage.getBoundingClientRect(),view=r.renderer.view,distance=e.height*i.scale*i.anchor_y+24/view.scale,angle=Math.PI/3;return {from:{x:box.left+view.x+h.x*view.scale,y:box.top+view.y+h.y*view.scale},to:{x:box.left+view.x+(i.x*s.width+Math.sin(angle)*distance)*view.scale,y:box.top+view.y+(i.y*s.height-Math.cos(angle)*distance)*view.scale}};})()`);
 await command('Input.dispatchMouseEvent',{type:'mouseMoved',x:geometry.from.x,y:geometry.from.y});await command('Input.dispatchMouseEvent',{type:'mousePressed',x:geometry.from.x,y:geometry.from.y,button:'left',clickCount:1});await command('Input.dispatchMouseEvent',{type:'mouseMoved',x:geometry.to.x,y:geometry.to.y,buttons:1});await command('Input.dispatchMouseEvent',{type:'mouseReleased',x:geometry.to.x,y:geometry.to.y,button:'left',clickCount:1});
 assert.ok(Math.abs(await evaluate(`${vm}.props.rotation`)-60)<1);
 await evaluate(`${vm}.edit(d=>d.items[0].x=.30000000000000004);${vm}.select(${vm}.doc.items[0],{})`);assert.equal(await evaluate(`document.querySelector('[x-model="props.x"]').value`),'0.3');assert.equal(await evaluate(`${vm}.doc.items[0].x`),.30000000000000004);
 await evaluate(`${vm}.select(${vm}.doc.items[1],{shiftKey:true})`);assert.equal(await evaluate(`${vm}.props.x`),'');assert.equal(await evaluate(`${vm}.mixedProperties.includes('x')`),true);await evaluate(`${vm}.select(${vm}.doc.items[2],{})`);
 // Minimized timeline retains DOM scroll, selected track, blocks and playhead.
 await evaluate(`${vm}.timelineZoom=100;${vm}.rememberWorkspace();`);await delay(100);
 await evaluate(`${vm}.$refs.timeScroll.scrollLeft=140`);const timeline=await evaluate(`({scroll:${vm}.$refs.timeScroll.scrollLeft,selection:JSON.stringify(${vm}.selectedIds),track:${vm}.selectedTrack,time:${vm}.playhead})`);
 await evaluate(`${vm}.toggleTimeline()`);await delay(100);await evaluate(`${vm}.toggleTimeline()`);await delay(100);
 assert.deepEqual(await evaluate(`({scroll:${vm}.$refs.timeScroll.scrollLeft,selection:JSON.stringify(${vm}.selectedIds),track:${vm}.selectedTrack,time:${vm}.playhead})`),timeline);
 await evaluate(`${vm}.autoInspector=false;${vm}.rightOpen=false;${vm}.select(${vm}.doc.items[0],{})`);assert.equal(await evaluate(`${vm}.rightOpen`),false);
 await evaluate(`${vm}.autoInspector=true;${vm}.select(${vm}.doc.items[1],{})`);assert.equal(await evaluate(`${vm}.rightOpen`),true);
 // Existing upload dialog remains inside the fullscreen element, including errors.
 await click('[data-action="import-gif"]');await wait(`document.querySelector('dialog').open`);
 assert.equal(await evaluate(`document.fullscreenElement.contains(document.querySelector('dialog[open]'))`),true);
 const dom=await command('DOM.getDocument');let input=await command('DOM.querySelector',{nodeId:dom.root.nodeId,selector:'dialog input[type=file]'});
 await command('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[resolve('resources/show-effects/Bomba_3_pulgadas_pixel.gif')]});
 await fill('assetForm.name','GIF importado en pantalla completa '+Date.now());
 await evaluate(`document.querySelector('dialog form').requestSubmit()`);await wait(`!${vm}.libraryBusy&&!document.querySelector('dialog').open&&${vm}.importedEffect`);
 assert.equal(await evaluate(`${vm}.selectedEffectId===${vm}.importedEffect.id`),true);assert.equal(await evaluate(`${vm}.fullscreenMode`),'native');
 await click('.sd-imported-effect button');await wait(`!${vm}.assetBusy&&${vm}.doc.items.length===4`);
 const importedDoc=await snapshot();
 const invalid=join(profile,'invalid.gif');await writeFile(invalid,'not a GIF');
 await click('[data-action="import-gif"]');await wait(`document.querySelector('dialog').open`);input=await command('DOM.querySelector',{nodeId:dom.root.nodeId,selector:'dialog input[type=file]'});await command('DOM.setFileInputFiles',{nodeId:input.nodeId,files:[invalid]});await fill('assetForm.name','Archivo inválido QA');
 await evaluate(`document.querySelector('dialog form').requestSubmit()`);await wait(`!${vm}.libraryBusy&&${vm}.error`);
 assert.equal(await evaluate(`document.querySelector('dialog').open`),true);assert.equal(await evaluate(`${vm}.fullscreenMode`),'native');assert.equal(await snapshot(),importedDoc);await click('dialog button[aria-label="Cerrar recursos"]');
 await fill('meta.status','approved');await evaluate(`${vm}.save()`);await wait(`!${vm}.saving&&!${vm}.dirty`);
 const selectedDocument=await snapshot();await click('.sd-clip');assert.equal(await snapshot(),selectedDocument);assert.equal(await evaluate(`${vm}.doc.status`),'approved');assert.equal(await evaluate(`${vm}.dirty`),false);
 // UI changes and all mode transitions keep playback and the one editor alive.
 const saved=await snapshot(),revision=await evaluate(`${vm}.revision`),selection=await evaluate(`JSON.stringify(${vm}.selectedIds)`);
 await evaluate(`${vm}.seek(800);${vm}.togglePlay()`);await wait(`${vm}.playing`);await evaluate(`${vm}.togglePresentation()`);await delay(100);
 assert.equal(await evaluate(`getComputedStyle(document.querySelector('.sd-editor-tools')).display`),'none');assert.equal(await evaluate(`${vm}.runtime().renderer.last.presentation`),true);assert.equal(await evaluate(`${vm}.playing`),true);
 await evaluate(`${vm}.togglePresentation()`);assert.equal(await evaluate(`${vm}.playing`),true);assert.equal(await evaluate(`JSON.stringify(${vm}.selectedIds)`),selection);await evaluate(`${vm}.runtime().clock.pause()`);
 assert.equal(await evaluate(`${vm}.runtime().clock===window.qaClock&&${vm}.runtime().state===window.qaState&&${vm}.runtime().renderer===window.qaRenderer`),true);
 const shot=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'edicion-nativa.png'),Buffer.from(shot.data,'base64'));
 await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='normal'`);
 // Exercise the real fallback DOM, outside-page inertness and Escape handling.
 await evaluate(`Object.defineProperty(document.querySelector('.sd-editor'),'requestFullscreen',{configurable:true,value:undefined})`);
 await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='expanded'`);
 assert.equal(await evaluate(`document.body.style.overflow`),'hidden');assert.equal(await evaluate(`document.querySelector('.sd-editor').closest('[inert]')===null`),true);
 await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});await wait(`${vm}.fullscreenMode==='normal'`);assert.notEqual(await evaluate(`document.body.style.overflow`),'hidden');
 for(let cycle=0;cycle<3;cycle++){await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='expanded'`);await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='normal'`);}
 const viewports=[];
 for(const width of [1440,820,390]){
  await command('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:width===390});await evaluate(`${vm}.leftOpen=false;${vm}.rightOpen=false;${vm}.rememberWorkspace()`);await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='expanded'`);await delay(100);
  const bounds=await evaluate(`(()=>{const b=document.querySelector('.sd-editor').getBoundingClientRect(),c=document.querySelector('canvas').getBoundingClientRect();return {width:innerWidth,scroll:document.documentElement.scrollWidth,right:b.right,bottom:b.bottom,height:innerHeight,canvas_width:c.width,canvas_height:c.height};})()`);assert.ok(bounds.scroll<=width+1&&bounds.right<=width+1&&bounds.canvas_width>0&&bounds.canvas_height>0,JSON.stringify(bounds));viewports.push(bounds);
  const capture=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'edicion-'+width+'.png'),Buffer.from(capture.data,'base64'));await click('[data-action="workspace-fullscreen"]');
 }
 await delay(2300);assert.equal(await snapshot(),saved);assert.equal(await evaluate(`${vm}.dirty`),false);assert.equal(await evaluate(`${vm}.revision`),revision);
 await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
 await evaluate(`document.documentElement.style.fontSize='200%';${vm}.timelineOpen=false;${vm}.rememberWorkspace()`);await click('[data-action="workspace-fullscreen"]');await wait(`${vm}.fullscreenMode==='expanded'`);await delay(100);
 const enlarged=await evaluate(`(()=>{const c=document.querySelector('canvas').getBoundingClientRect(),b=document.querySelector('[data-action="workspace-fullscreen"]').getBoundingClientRect();return {canvas:c.height,exitBottom:b.bottom,viewport:innerHeight,overflow:document.documentElement.scrollWidth>innerWidth};})()`);assert.ok(enlarged.canvas>0&&enlarged.exitBottom<=enlarged.viewport&&!enlarged.overflow,JSON.stringify(enlarged));
 const enlargedShot=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,'texto-200.png'),Buffer.from(enlargedShot.data,'base64'));await evaluate(`document.documentElement.style.fontSize=''`);await click('[data-action="workspace-fullscreen"]');
 await evaluate(`${vm}.changeZoom(1.5);${vm}.gridVisible=false;${vm}.leftOpen=false;${vm}.rightOpen=false;${vm}.rememberWorkspace()`);
 const loaded=new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(Error('Reload timeout')),20000);const listener=event=>{const m=JSON.parse(event.data);if(m.method==='Page.loadEventFired'){clearTimeout(timer);socket.removeEventListener('message',listener);resolve();}};socket.addEventListener('message',listener);});await command('Page.reload');await loaded;await wait(`window.Alpine&&document.querySelector('.sd-editor')&&${vm}.doc.items.length===4&&!${vm}.assetBusy`);
 assert.equal(await evaluate(`${vm}.viewZoom`),1.5);assert.equal(await evaluate(`${vm}.gridVisible`),false);assert.equal(await evaluate(`${vm}.timelineOpen`),false);assert.equal(await evaluate(`${vm}.fullscreenMode`),'normal');assert.equal(await evaluate(`${vm}.revision`),revision);
 const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const key of ['movements','allocations','balances_hash','pickings','physical_items'])assert.equal(after[key],before[key],key+' unchanged');
 assert.deepEqual(errors,[]);
 const result={synthetic_database:true,native_fullscreen_editor:true,css_fallback:true,escape_and_repeated_transitions:true,same_clock_state_renderer:true,upload_inside_fullscreen:true,upload_failure_preserves_composition:true,imported_resource_selected:true,rotation_field_slider_handle:true,timeline_scroll_selection_retained:true,auto_inspector_preference:true,keyboard_duplicate_undo:true,display_precision_and_mixed_selection:true,preferences_survive_reload:true,text_200_percent:true,ui_changes_do_not_save_revisions:true,selection_preserves_approval:true,presentation_preserves_playback:true,viewports,inventory_unchanged:true,console_errors:errors};await writeFile(join(output,'resultado.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
