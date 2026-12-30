import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { readFile,writeFile,mkdir,mkdtemp,rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { join,resolve,extname } from 'node:path';
import { tmpdir } from 'node:os';
import { setTimeout as delay } from 'node:timers/promises';
const fixture='/private/tmp/psr-website-manager';
const meta=JSON.parse(await readFile(join(fixture,'fixture.json'),'utf8'));
const output=resolve('docs/implementacion/mi-sitio-web/evidencia');await mkdir(output,{recursive:true});
const results=[];let saves=0;const requests=[];const uploadRequests=[];
const server=createServer(async(req,res)=>{try{
 const url=new URL(req.url,'http://127.0.0.1:18476');let path;
 if(url.pathname.startsWith('/build/'))path=join(resolve('public'),url.pathname);
 else if(url.pathname.startsWith('/images/')||url.pathname.startsWith('/fonts/'))path=join(resolve('public'),url.pathname);
 else if(url.pathname==='/settings/website/visual-preview')path=join(fixture,'preview-'+url.searchParams.get('section')+'.html');
 else if(url.pathname==='/settings/website/library'&&req.method==='GET'&&req.headers.accept?.includes('application/json')){res.setHeader('Content-Type','application/json');res.end(JSON.stringify({data:{data:[meta.asset],current_page:1,last_page:1}}));return;}
 else if(url.pathname==='/settings/website/library'&&req.method==='POST'){let body='';for await(const chunk of req)body+=chunk;uploadRequests.push(body);res.setHeader('Content-Type','application/json');res.statusCode=uploadRequests.length%2?503:201;res.end(JSON.stringify({data:meta.asset}));return;}
 else if(url.pathname==='/settings/website/library/'+meta.asset.id){res.setHeader('Content-Type','application/json');res.end(JSON.stringify({data:meta.asset,uses:[]}));return;}
 else if(url.pathname.match(/\/(?:media|library)\//))path=meta.image;
 else if(url.pathname==='/settings/website'&&req.method==='POST'){
  let body='';for await(const chunk of req)body+=chunk;requests.push(body);saves++;res.setHeader('Content-Type','application/json');
  if(saves===1){res.statusCode=503;res.end(JSON.stringify({message:'Synthetic failed response'}));return;}
  res.end(JSON.stringify({data:{id:1,revision:2,status:'draft',approved:false,has_media:false,requires_evidence:false,live:false,published_revision:null,edit_url:'/hero.html',preview_url:'/preview-hero.html'}}));return;
 }else path=join(fixture,url.pathname==='/'?'overview.html':url.pathname.slice(1));
 if(!path.startsWith(fixture)&&!path.startsWith(resolve('public')+'/'))throw Error('Unsupported path');
 const body=await readFile(path);res.setHeader('Content-Type',({'.js':'application/javascript','.css':'text/css','.html':'text/html','.webp':'image/webp','.svg':'image/svg+xml','.png':'image/png','.woff2':'font/woff2'})[extname(path)]||'application/octet-stream');res.end(body);
 }catch{res.statusCode=404;res.end('Not found');}});
await new Promise(r=>server.listen(18476,'127.0.0.1',r));
const profile=await mkdtemp(join(tmpdir(),'psr-manager-chrome-'));
const browser=spawn(process.env.CHROME_BIN||'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{if(browser.exitCode!==null)throw Error('Chrome exited');await delay(100);}}
 assert.ok(port);const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map,exceptions=[];
 socket.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.method==='Runtime.exceptionThrown')exceptions.push(m.params.exceptionDetails.text+': '+(m.params.exceptionDetails.exception?.description||''));const p=pending.get(m.id);if(p){clearTimeout(p.timer);pending.delete(m.id);m.error?p.fail(Error(m.error.message)):p.ok(m.result);}});
 const cmd=(method,params={})=>new Promise((ok,fail)=>{const id=++serial;const timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},15000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await cmd('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 await cmd('Page.enable');await cmd('Runtime.enable');
 const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}throw Error('Timed out: '+expression+' '+JSON.stringify(await evaluate(`(()=>{const s=document.querySelector('[data-wm-editor]');return s?{error:Alpine.$data(s).error,submitting:Alpine.$data(s).submitting}:null})()`))+' saves='+saves);};
 const navigate=async scenario=>{await cmd('Page.navigate',{url:`http://127.0.0.1:18476/${scenario}.html`});await wait(`document.readyState==='complete'&&!!window.Alpine&&!!document.querySelector('[data-website-manager]')&&!!document.querySelector('[data-website-manager]')._x_dataStack`);await delay(100);};
 const capture=async name=>{const r=await cmd('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(r.data,'base64'));};
 for(const width of [360,390,768,1024,1440,1920]){
  await cmd('Emulation.setDeviceMetricsOverride',{width,height:width<768?844:1000,deviceScaleFactor:1,mobile:false});
  for(const scenario of ['overview','hero','general','services','gallery','library','hours','hours-editor','approved']){
   await navigate(scenario);
   const state=await evaluate(`(()=>{const header=document.querySelector('.wm-editor-actions');return {scrollWidth:document.documentElement.scrollWidth,width:innerWidth,mainCount:document.querySelectorAll('main').length,navigationOpen:document.querySelector('[data-wm-navigation]').open,actionPosition:header?getComputedStyle(header).position:null,overflow:[...document.querySelectorAll('.wm input,.wm textarea,.wm select,.wm button')].filter(e=>e.getClientRects().length&&!e.closest('dialog:not([open])')).filter(e=>e.getBoundingClientRect().left< -1||e.getBoundingClientRect().right>innerWidth+1).map(e=>e.id||e.textContent.slice(0,30))}})()`);
   assert.ok(state.scrollWidth<=width+1,`${scenario}/${width}: horizontal overflow ${state.scrollWidth}`);assert.deepEqual(state.overflow,[],`${scenario}/${width}: fields outside viewport`);assert.ok(state.mainCount<=1,'Nested main');assert.notEqual(state.actionPosition,'fixed');assert.equal(state.navigationOpen,width>=1100);
   if([390,1440].includes(width))await capture(`${width}-${scenario}`);results.push({scenario,...state});
  }
 }
 await cmd('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});await navigate('hero');
 await wait(`document.querySelector('iframe').contentDocument?.querySelector('#hero-heading')&&document.querySelector('iframe').contentWindow._websitePreviewReady!==false`);
 await evaluate(`(()=>{const field=document.querySelector('[name="payload[hero_title]"]');field.value='Vista previa inmediata';field.dispatchEvent(new Event('input',{bubbles:true}));})()`);
 await wait(`document.querySelector('iframe').contentDocument.querySelector('#hero-heading').textContent==='Vista previa inmediata'`);assert.equal(saves,0,'Live preview must not save');
 await evaluate(`document.querySelector('[data-editor-navigation]').click()`);await wait(`document.querySelector('[x-ref="leaveDialog"]').open`);assert.ok(await evaluate(`document.querySelector('[x-ref="leaveDialog"]').contains(document.activeElement)`));await capture('1440-cambios-sin-guardar');
 for(const type of ['keyDown','keyUp'])await cmd('Input.dispatchKeyEvent',{type,key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
 await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).primary()`);await wait(`s=document.querySelector('[data-wm-editor]');Alpine.$data(s).pendingSave&&!Alpine.$data(s).submitting`);
 assert.ok(await evaluate(`document.querySelector('#website-editor fieldset').disabled`),'Ambiguous write preserves frozen request');await capture('1440-recuperacion-guardado');
 await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).recoverSave()`);await wait(`!Alpine.$data(document.querySelector('[data-wm-editor]')).pendingSave&&!Alpine.$data(document.querySelector('[data-wm-editor]')).submitting`);
 assert.equal(saves,2);const requestId=body=>body.match(/name="request_id"\r\n\r\n([^\r]+)/)?.[1];assert.ok(requestId(requests[0]));assert.equal(requestId(requests[0]),requestId(requests[1]),'Recovery must use same idempotency key');assert.ok(requests.every(r=>r.includes('Vista previa inmediata')));
 await navigate('general');await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).moveValue(0,1)`);await wait(`document.querySelector('iframe').contentDocument.querySelector('[data-wm-values]')?.textContent.trim().startsWith('Creatividad')`);
 await navigate('hours-editor');await evaluate(`(()=>{const h=Alpine.$data(document.querySelector('[data-week-editor]'));h.week['1']={closed:false,opens:'08:30',closes:'17:45',opens_second:'',closes_second:''};h.targets=['2','3'];h.copySelected();})()`);assert.ok(await evaluate(`(()=>{const h=Alpine.$data(document.querySelector('[data-week-editor]'));return h.week['2'].opens==='08:30'&&h.week['3'].closes==='17:45'&&h.week['7'].closed})()`));
 await navigate('approved');assert.equal(await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).primaryLabel`),'Publicar');await evaluate(`(()=>{const f=document.querySelector('[name=title]');f.value+=' editado';f.dispatchEvent(new Event('input',{bubbles:true}));})()`);assert.equal(await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).primaryLabel`),'Guardar borrador');await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).dirty=false`);
 for(const width of [390,1440]){
  await cmd('Emulation.setDeviceMetricsOverride',{width,height:width===390?844:1000,deviceScaleFactor:1,mobile:false});await navigate('hero');
  await evaluate(`Alpine.$data(document.querySelector('[data-wm-editor]')).openMediaPicker()`);await wait(`document.querySelector('[data-wm-media-dialog]').open&&Alpine.$data(document.querySelector('[data-wm-media-dialog]')).items.length===1`);
  await capture(width+'-biblioteca-selector');await evaluate(`(()=>{const p=Alpine.$data(document.querySelector('[data-wm-media-dialog]'));p.details(p.items[0])})()`);await wait(`!!document.querySelector('[x-ref="videoPreview"]')&&!!Alpine.$data(document.querySelector('[data-wm-media-dialog]')).selected`);await capture(width+'-biblioteca-detalle');
  await evaluate(`Alpine.$data(document.querySelector('[data-wm-media-dialog]')).choose()`);await wait(`!!document.querySelector('[name=media_asset_id]').value`);assert.equal(await evaluate(`document.querySelector('[name=rights_confirmed]').checked`),false,'Selecting media must not confirm publication rights');
  await evaluate(`(()=>{const e=Alpine.$data(document.querySelector('[data-wm-editor]'));e.dirty=false;e.openMediaPicker();})()`);await wait(`document.querySelector('[data-wm-media-dialog]').open`);
  await evaluate(`(()=>{const p=Alpine.$data(document.querySelector('[data-wm-media-dialog]'));p.tab='upload';p.files=[new File(['synthetic image data'],'diagnostic.jpg',{type:'image/jpeg'})];p.uploadAlt='Synthetic accessible image';p.uploadEvidence='Synthetic rights';p.uploadRights=true;p.upload();})()`);await wait(`Alpine.$data(document.querySelector('[data-wm-media-dialog]')).queue[0]?.failed===true`);await capture(width+'-carga-reintento');
  await evaluate(`(()=>{const p=Alpine.$data(document.querySelector('[data-wm-media-dialog]'));p.uploadOne(p.queue[0]);})()`);await wait(`Alpine.$data(document.querySelector('[data-wm-media-dialog]')).queue[0]?.status==='Agregado a la biblioteca'`);
  const last=uploadRequests.slice(-2);const uploadId=b=>b.match(/name="upload_id"\r\n\r\n([^\r]+)/)?.[1];assert.ok(uploadId(last[0]));assert.equal(uploadId(last[0]),uploadId(last[1]));
  await evaluate(`Alpine.$data(document.querySelector('[data-wm-media-dialog]')).close()`);
 }
 assert.deepEqual(exceptions,[],'Uncaught runtime errors');
 await writeFile(join(output,'resultados.json'),JSON.stringify({browser:'Chrome headless',fixture:'Real Blade/Alpine and landing; isolated SQLite; synthetic media. Browser persistence responses simulated; database contracts tested in PHPUnit.',checks:results,interactions:['same-origin live preview without save','values reorder','weekly copy','dirty navigation modal + Escape/focus','same-key HTTP503 recovery','approved vs edited primary action','private library selection and explicit rights','individual upload error/retry with same key at 390/1440'],status:'passed'},null,2));
 console.log(JSON.stringify({status:'passed',viewports:6,scenarios:results.length,output}));
}finally{socket?.close();browser.kill();server.close();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
