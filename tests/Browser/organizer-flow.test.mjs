import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { readFile,writeFile,mkdir,mkdtemp,rm } from 'node:fs/promises';
import { join,resolve,extname } from 'node:path';
import { tmpdir } from 'node:os';
import { setTimeout as delay } from 'node:timers/promises';
const fixture='/private/tmp/psr-flow-after';
const metadata=JSON.parse(await readFile(join(fixture,'fixture.json'),'utf8'));
const geography=JSON.parse(await readFile('resources/data/mexico-geography.json','utf8'));
const output=resolve('docs/implementacion/organizador-visual/evidencia');await mkdir(output,{recursive:true});
let failNext=false,submitFail=false,emptyPackages=false;const apiCalls=[],submissions=[];
const server=createServer(async(req,res)=>{try{
 const u=new URL(req.url,'http://127.0.0.1:18478');let file;
 if(u.pathname==='/test/control'){failNext=u.searchParams.has('fail');submitFail=u.searchParams.has('submit');emptyPackages=u.searchParams.has('empty');res.end('ok');return;}
 if(req.method==='POST'||u.pathname.startsWith('/organiza-tu-evento/')){
  const chunks=[];for await(const chunk of req)chunks.push(chunk);const body=Buffer.concat(chunks).toString();apiCalls.push({path:u.pathname,method:req.method});res.setHeader('Content-Type','application/json');await delay(110);
  if(u.pathname.endsWith('/geografia')){res.end(JSON.stringify({items:geography.states.find(s=>s.id===u.searchParams.get('state'))?.municipalities||[]}));return;}
  if(u.pathname.endsWith('/opciones')){if(failNext){failNext=false;res.statusCode=503;res.end('{}');return;}const kind=u.searchParams.get('kind');const data=JSON.parse(await readFile(join(fixture,kind+'.json'),'utf8'));if(emptyPackages&&kind==='packages'){data.items=[];data.total=0;data.last_page=1;}if(u.searchParams.has('package_id'))data.items=data.items.filter(p=>p.package_id===Number(u.searchParams.get('package_id')));res.end(JSON.stringify(data));return;}
  if(u.pathname.endsWith('/estimacion')){if(failNext){failNext=false;res.statusCode=503;res.end('{}');return;}const p=JSON.parse(body);res.end(JSON.stringify({data:{known_total_cents:p.organizer.package_id?250000:0,complete:false,lines:[],subject_to_review:['Traslado por confirmar'],recommended_packages:[],notice:'Sujeto a revisión profesional'}}));return;}
  if(u.pathname.startsWith('/organiza-tu-evento/resultado/')){res.end(JSON.stringify({state:'registered',url:'/eventos/seguimiento/synthetic',confirmation:{folio:'EVT-000001',occasion:'Boda',municipality:'Cuauhtémoc',date:null,status:'Solicitud recibida',preferred_contact:'whatsapp'}}));return;}
  if(u.pathname==='/eventos/solicitar'){submissions.push(body.replace(/^-+[^\r\n]+/gm,'BOUNDARY'));if(submitFail){submitFail=false;res.statusCode=503;res.end('{}');return;}res.statusCode=201;res.end(JSON.stringify({url:'/eventos/seguimiento/synthetic',confirmation:{folio:'EVT-000001',occasion:'Boda',municipality:'Cuauhtémoc',date:null,status:'Solicitud recibida',preferred_contact:'whatsapp'}}));return;}
 }
 if(u.pathname==='/paquetes'&&req.headers.accept?.includes('application/json')){res.setHeader('Content-Type','application/json');res.end(await readFile(join(fixture,'comparison.json')));return;}
 if(u.pathname.startsWith('/legacy-fixture/'))file=join(resolve('tests/Browser/fixtures/organizer-before/static'),u.pathname.split('/').at(-1));
 else if(u.pathname.startsWith('/build/'))file=join(resolve('public'),u.pathname);
 else if(u.pathname.startsWith('/images/'))file=join(resolve('public'),u.pathname);
 else if(u.pathname.startsWith('/portafolio/medios/'))file=metadata.media[u.pathname.split('/').at(-1)];
 else file=join(fixture,u.pathname==='/'?'form.html':u.pathname.slice(1));
 if(!file)throw Error('No file');const data=await readFile(file);res.setHeader('Content-Type',({'.js':'application/javascript','.css':'text/css','.html':'text/html','.jpg':'image/jpeg','.png':'image/png','.webp':'image/webp'})[extname(file)]||'application/octet-stream');res.end(data);
 }catch(e){res.statusCode=404;res.end('Not found');}});
await new Promise(r=>server.listen(18478,'127.0.0.1',r));
const profile=await mkdtemp(join(tmpdir(),'psr-flow-chrome-'));
const chrome=spawn(process.env.CHROME_BIN||'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--no-first-run','--no-default-browser-check','--disable-extensions','--disable-background-networking','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;const checks=[],exceptions=[];
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{if(chrome.exitCode!==null)throw Error('Chrome exited');await delay(100);}}
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map;
 const cmd=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},15000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 socket.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.method==='Page.javascriptDialogOpening')void cmd('Page.handleJavaScriptDialog',{accept:true});if(m.method==='Runtime.exceptionThrown')exceptions.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);if(m.method==='Fetch.requestPaused')void cmd('Fetch.fulfillRequest',{requestId:m.params.requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:'text/html'}],body:Buffer.from('<!doctype html><title>Synthetic video frame</title><p>Video player fixture; no audio or external media loaded.</p>').toString('base64')});const p=pending.get(m.id);if(p){clearTimeout(p.timer);pending.delete(m.id);m.error?p.fail(Error(m.error.message)):p.ok(m.result);}});
 const evaluate=async expression=>{const r=await cmd('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async condition=>{for(let i=0;i<100;i++){if(await evaluate(condition))return;await delay(50);}throw Error('Timed out '+condition);};
 await cmd('Page.enable');await cmd('Runtime.enable');await cmd('Fetch.enable',{patterns:[{urlPattern:'https://www.youtube-nocookie.com/*',requestStage:'Request'}]});
 const navigate=async path=>{await cmd('Page.navigate',{url:'http://127.0.0.1:18478/'+path+'.html'});await wait(`document.readyState==='complete'&&!!document.querySelector('[data-flow-step-label]')&&document.querySelector('[data-flow-next]').textContent.includes('Continuar')`);await delay(100);};
 const capture=async name=>{const s=await cmd('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(s.data,'base64'));};
 const key=async(name,code,n)=>{for(const type of ['keyDown','keyUp'])await cmd('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:n});};
 const input=async(name,value)=>evaluate(`(()=>{const e=document.querySelector('[name="${name}"]');e.value=${JSON.stringify(value)};e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));})()`);
 const click=selector=>evaluate(`document.querySelector(${JSON.stringify(selector)}).click()`);
 const celebration=async()=>{await click('[name="organizer[event_type_id]"][data-type-name="Bodas"]');await click('[name="organizer[date_pending]"]');await evaluate(`document.querySelector('#flow-state').value='Colima';document.querySelector('#flow-state').dispatchEvent(new Event('focus'))`);await click('#geo-state-06');await wait(`!document.querySelector('#flow-municipality').disabled`);await evaluate(`document.querySelector('#flow-municipality').dispatchEvent(new Event('focus'))`);await click('#geo-municipality-06005');};
 const nextStep=async n=>{await click('[data-flow-next]');await wait(`!document.querySelector('[data-flow-step="${n}"]').hidden`);};
 for(const width of [360,390,768,1024,1440,1920]){
  await cmd('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:false});
  await navigate('form');await evaluate(`sessionStorage.clear()`);
  assert.ok(await evaluate(`document.querySelector('[data-flow-estimate-total]').textContent==='Por determinar'`));
  await celebration();await nextStep('experience');await click('[name="organizer[experience]"][value="custom"]');await nextStep('preferences');
  await wait(`!!document.querySelector('[data-flow-reference-items] article')`);
  await click('[data-flow-reference-items] article button');await click('[name="flow_budget_choice"][value="unknown"]');await nextStep('contact');
  await input('name','Persona de prueba');await input('phone','3125550011');await click('[name="consent"]');await nextStep('review');
  for(const stage of ['celebration','experience','preferences','contact','review']){
   await evaluate(`document.querySelector('.flow-stepper [data-flow-go="${['celebration','experience','preferences','contact','review'].indexOf(stage)}"]').click()`);
   const state=await evaluate(`({scrollWidth:document.documentElement.scrollWidth,width:innerWidth,stage:document.querySelector('[data-flow-step]:not([hidden])').dataset.flowStep,smallInputs:[...document.querySelectorAll('main input:not([type=hidden]):not([type=radio]):not([type=checkbox]),main select,main textarea')].filter(e=>e.getClientRects().length).filter(e=>parseFloat(getComputedStyle(e).fontSize)<16).map(e=>e.name)})`);
   assert.ok(state.scrollWidth<=width+1,JSON.stringify(state));assert.deepEqual(state.smallInputs,[]);checks.push({width,...state});if([390,1440].includes(width))await capture(width+'-'+stage);
  }
  assert.ok(await evaluate(`!JSON.stringify(sessionStorage).includes('3125550011')&&!JSON.stringify(sessionStorage).includes('Persona de prueba')`));
  if(width===390){await click('[data-flow-submit]');await wait(`!document.querySelector('[data-flow-confirmation]').hidden`);assert.ok(await evaluate(`document.querySelector('[data-flow-confirmation]').textContent.includes('EVT-000001')`));await capture('390-confirmation');}
  else await evaluate(`window.dispatchEvent(new Event('beforeunload'))`);
  // Clear dirty state by accepting Chrome's unload confirmation on navigation.
  await cmd('Page.handleJavaScriptDialog',{accept:true}).catch(()=>{});
 }
 const interactions=[];
 await cmd('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false});
 await navigate('form');await evaluate(`sessionStorage.clear()`);await click('[name="organizer[event_type_id]"][data-type-name="Aniversarios"]');assert.ok(await evaluate(`document.querySelector('[data-flow-summary-items]').textContent.includes('Aniversarios')`));await click('[data-flow-more-types]');assert.ok(await evaluate(`[...document.querySelectorAll('[data-extra-type]')].every(e=>!e.hidden)`));interactions.push('Alternative celebration and complete catalog');await celebration();await nextStep('experience');await click('[name="organizer[experience]"][value="packages"]');await wait(`document.querySelectorAll('[data-flow-package-items] article').length>0`);interactions.push('Published packages loaded in place');
 await evaluate(`document.querySelector('[data-flow-package-items] article .experience-text-button').click()`);await wait(`document.querySelector('[data-flow-dialog]').open`);assert.ok(await evaluate(`document.querySelector('[data-flow-dialog]').contains(document.activeElement)`));await capture('390-package-detail');await key('Escape','Escape',27);await wait(`!document.querySelector('[data-flow-dialog]').open`);interactions.push('Package details, Escape and keyboard focus');
 await click('[data-flow-package-items] [data-experience-video]');await wait(`document.querySelector('[data-experience-player]').open`);await key('Escape','Escape',27);await wait(`!document.querySelector('[data-experience-player]').open&&!document.querySelector('[data-experience-player] iframe')`);interactions.push('On-demand video, silent network interception, stop on close');
 await evaluate(`(()=>{const c=document.querySelectorAll('[data-flow-package-items] input[type=checkbox]');c[0].click();document.querySelectorAll('[data-flow-package-items] input[type=checkbox]')[1].click();document.querySelector('[data-flow-compare]').click()})()`);await wait(`document.querySelectorAll('[data-flow-dialog] .experience-comparison-card').length===2`);await capture('390-package-comparison');await key('Escape','Escape',27);interactions.push('Compare packages without leaving proposal');
 await click('[data-flow-package-items] article .web-button');await wait(`document.querySelector('[name="organizer[package_id]"]').value!==''`);await wait(`document.querySelector('[data-flow-estimate-total]').textContent.includes('2,500')`);await capture('390-available-estimate');interactions.push('Package selection and available estimate');
 await evaluate(`fetch('/test/control?fail=1')`);await input('notes','Comentario de prueba');await wait(`!document.querySelector('[data-flow-estimate-retry]').hidden`);assert.ok(await evaluate(`document.querySelector('[data-flow-estimate-total]').textContent.includes('2,500')`));await capture('390-estimate-error');await click('[data-flow-estimate-retry]');await wait(`document.querySelector('[data-flow-estimate-retry]').hidden`);interactions.push('Estimate failure preserves last valid amount and can retry');
 await nextStep('preferences');await click('[name="flow_budget_choice"][value="custom"]');await evaluate(`(()=>{const e=document.querySelector('[data-flow-budget-amount]');e.value='12345.67';e.dispatchEvent(new Event('input',{bubbles:true}));})()`);assert.equal(await evaluate(`document.querySelector('[name=budget]').value`),'12345.67');interactions.push('Custom decimal budget');
 await nextStep('contact');await input('name','Persona reintento');await input('phone','3125550099');await click('[name=consent]');await nextStep('review');await evaluate(`fetch('/test/control?submit=1')`);await click('[data-flow-submit]');await wait(`!document.querySelector('[data-flow-retry]').hidden`);assert.ok(await evaluate(`document.querySelector('[data-flow-confirmation]').hidden`));await capture('390-submit-error');await click('[data-flow-retry]');await wait(`!document.querySelector('[data-flow-confirmation]').hidden`);assert.equal(submissions.at(-1),submissions.at(-2),'Retry preserves exact UUID and submitted fields');interactions.push('Connection failure does not claim success; exact-body retry');
 await navigate('prefill');assert.ok(await evaluate(`document.querySelector('[name="organizer[package_id]"]').value!==''&&document.querySelector('[name="organizer[experience]"]:checked').value==='packages'`));interactions.push('Context from published package');
 await navigate('similar');assert.ok(await evaluate(`document.querySelector('[name="organizer[portfolio_id]"]').value!==''&&document.querySelector('[name="organizer[experience]"]:checked').value==='custom'`));interactions.push('Context from published portfolio');
 await navigate('form');await evaluate(`sessionStorage.clear();fetch('/test/control?empty=1')`);await celebration();await nextStep('experience');await click('[name="organizer[experience]"][value="packages"]');await wait(`document.querySelector('[data-flow-package-items]').textContent.includes('Diseñemos una experiencia')`);await capture('390-empty-packages');interactions.push('No packages published, custom proposal remains available');
 await click('[name="organizer[experience]"][value="budget"]');await nextStep('preferences');await click('[name="flow_budget_choice"][value="unknown"]');await capture('390-professional-recommendation');interactions.push('Professional recommendation without known budget');
 // Reload only stores a signed recovery reference, no contact or budget.
 await evaluate(`sessionStorage.setItem('psr-organizer-pending-v2',JSON.stringify({uuid:'synthetic',url:'/organiza-tu-evento/resultado/synthetic',expires:Date.now()+60000}))`);await navigate('form');await click('[data-flow-check-result]');await wait(`!document.querySelector('[data-flow-confirmation]').hidden`);interactions.push('Recovery after reload displays real response confirmation');
 for(const width of [390,1440]){await cmd('Emulation.setDeviceMetricsOverride',{width,height:1000,deviceScaleFactor:1,mobile:false});await cmd('Page.navigate',{url:'http://127.0.0.1:18478/before.html'});await wait(`!!document.querySelector('[data-org-step-label]')`);await delay(150);await capture(width+'-before');}
 assert.deepEqual(exceptions,[]);await writeFile(join(output,'resultados.json'),JSON.stringify({status:'passed',checks,interactions,apiCalls,submissions:submissions.length,scope:'Real Blade and compiled assets. Isolated synthetic records; JSON fixtures from controllers, synthetic estimate/submit responses. No production writes or external audiovisual material.'},null,2));console.log(JSON.stringify({status:'passed',viewports:6,checks:checks.length,output}));
}finally{socket?.close();chrome.kill();server.close();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
