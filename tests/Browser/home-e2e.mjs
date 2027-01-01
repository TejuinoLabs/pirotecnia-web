import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797',fixture=JSON.parse(await readFile(process.argv[2],'utf8'));
const output=resolve('docs/implementacion/home-publico/evidencia');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-home-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}assert.ok(port);
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map();socket.addEventListener('message',event=>{const m=JSON.parse(event.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});
 const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),30000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true,userGesture:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async expression=>{for(let i=0;i<200;i++){if(await evaluate(expression))return;await delay(100);}throw Error('State not reached: '+expression+' · '+await evaluate(`document.body.textContent.slice(-1400)`));};
 const navigate=async path=>{await command('Page.navigate',{url:origin+path});await wait(`document.readyState==='complete'&&location.pathname===${JSON.stringify(path.split(/[?#]/)[0])}`);await delay(150);};
 const shot=async name=>{await delay(100);const r=await command('Page.captureScreenshot',{format:'png'});await writeFile(join(output,name+'.png'),Buffer.from(r.data,'base64'));};
 await command('Page.enable');await command('Runtime.enable');await command('Network.enable');await command('Page.bringToFront');await command('Emulation.setFocusEmulationEnabled',{enabled:true});
 const errors=[],requests=[];socket.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.text+' '+(m.params.exceptionDetails.exception?.description||''));if(m.method==='Network.requestWillBeSent')requests.push(m.params.request.url);});
 const before=await(await fetch(origin+'/__fixture/evidence')).json();assert.ok(before.database.startsWith('/private/tmp/psr-event-operations-'));
 await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1050,deviceScaleFactor:1,mobile:false});await navigate('/');
 await wait(`document.querySelector('[data-public-header][data-enhanced]')`);
 assert.equal(await evaluate(`document.querySelectorAll('h1').length`),1);assert.equal(await evaluate(`document.querySelector('h1').textContent`),'Detonando Emociones');
 assert.equal(await evaluate(`document.querySelectorAll('[data-public-header] [aria-current]').length`),1);
 assert.equal(await evaluate(`document.querySelector('[data-home-section][aria-current]').dataset.homeSection`),'inicio');
 assert.equal(await evaluate(`document.querySelectorAll('[data-promotion-placement]').length`),1);
 assert.equal(await evaluate(`document.body.textContent.split('Beneficio vigente QA').length-1`),1);
 assert.equal(await evaluate(`document.querySelectorAll('iframe,video').length`),0);assert.equal(requests.some(url=>url.includes('/galeria/video/')),false);
 await shot('1440-inicio');
 for(const id of ['nosotros','servicios','contacto','inicio']){
  await evaluate(`document.querySelector('[data-home-section="${id}"]').click()`);await wait(`document.querySelector('[data-home-section][aria-current]')?.dataset.homeSection===${JSON.stringify(id)}`);await delay(1300);
  assert.equal(await evaluate(`document.querySelectorAll('[data-public-header] [aria-current]').length`),1);
  assert.ok(await evaluate(`document.getElementById(${JSON.stringify(id)}).getBoundingClientRect().top>=document.querySelector('[data-public-header]').getBoundingClientRect().bottom-2`));
 }
 await evaluate(`document.getElementById('nosotros').scrollIntoView({behavior:'instant'})`);await wait(`document.querySelector('[data-home-section][aria-current]')?.dataset.homeSection==='nosotros'`);
 await shot('1440-nosotros');
 await evaluate(`document.getElementById('galeria').scrollIntoView({behavior:'instant'})`);await wait(`document.querySelectorAll('[data-public-header] [aria-current]').length===0`);await shot('1440-galeria');
 // Both portfolio and existing CMS items open the same native dialog.
 await evaluate(`document.querySelector('[data-portfolio-open="${fixture.scenario.cms_gallery}"]').click()`);await wait(`document.querySelector('dialog').open&&!document.querySelector('dialog').hasAttribute('aria-busy')`);
 assert.equal(await evaluate(`document.querySelector('#gallery-viewer-title').textContent`),'Publicación CMS QA');await shot('1440-visor-cms');
 await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});await wait(`!document.querySelector('dialog').open`);
 assert.equal(await evaluate(`document.activeElement.dataset.portfolioOpen`),fixture.scenario.cms_gallery);
 const portfolioPath=await evaluate(`new URL(JSON.parse(document.querySelector('[data-portfolio-data]').textContent).items.find(i=>!String(i.id).startsWith('contenido-')).url).pathname`);
 // The date selector reads the existing calendar; it never creates a request.
 await evaluate(`document.getElementById('planea').scrollIntoView({behavior:'instant'});document.querySelector('[name=date]').value=${JSON.stringify(fixture.scenario.date)};document.querySelector('[data-home-availability]').requestSubmit()`);
 await wait(`!document.querySelector('[data-home-date-request]').hidden`);assert.ok(await evaluate(`document.querySelector('[data-home-date-result]').textContent.includes('no confirma ni reserva')`));await shot('1440-disponibilidad');
 await command('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:-1,uploadThroughput:-1});
 await evaluate(`document.querySelector('[data-home-availability]').requestSubmit()`);await wait(`document.querySelector('[data-home-date-result]').textContent.includes('No pudimos consultar')`);await shot('1440-error-fecha');
 assert.equal(await evaluate(`document.querySelector('[name=date]').value`),fixture.scenario.date);
 await command('Network.emulateNetworkConditions',{offline:false,latency:0,downloadThroughput:-1,uploadThroughput:-1});await evaluate(`document.querySelector('[data-home-availability]').requestSubmit()`);await wait(`!document.querySelector('[data-home-date-request]').hidden`);
 await navigate('/#nosotros');await wait(`document.querySelector('[data-home-section][aria-current]')?.dataset.homeSection==='nosotros'`);await delay(1300);
 await navigate('/paquetes');assert.equal(await evaluate(`document.querySelector('[data-public-nav] a[aria-current]')?.textContent`),'Experiencias');
 await navigate('/galeria');assert.equal(await evaluate(`document.querySelector('[data-public-nav] a[aria-current]')?.textContent`),'Galería');
 await navigate(portfolioPath);assert.equal(await evaluate(`document.querySelector('[data-public-nav] a[aria-current]')?.textContent`),'Galería');
 const viewports=[];
 for(const [width,height,mobile] of [[768,1024,false],[390,844,true],[320,760,true]]){
  await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile});await navigate('/');
  assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
  assert.ok(await evaluate(`getComputedStyle(document.querySelector('.web-public-header-action')).display!=='none'`));await shot(`${width}-inicio`);
  await evaluate(`document.querySelector('[data-public-nav-toggle]').click()`);assert.equal(await evaluate(`document.querySelector('[data-public-nav-toggle]').getAttribute('aria-expanded')`),'true');await shot(`${width}-menu`);
  await evaluate(`document.querySelector('[data-home-section="servicios"]').click()`);await wait(`document.querySelector('[data-public-nav-toggle]').getAttribute('aria-expanded')==='false'&&document.querySelector('[data-home-section][aria-current]')?.dataset.homeSection==='servicios'`);await delay(1300);
  await shot(`${width}-servicios`);
  assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
  await evaluate(`document.getElementById('planea').scrollIntoView({behavior:'instant'})`);await shot(`${width}-planeacion`);
  viewports.push({width,height,no_overflow:true,mobile_menu_closes:true});
 }
 await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1050,deviceScaleFactor:1,mobile:false});await navigate('/');
 await evaluate(`window.__fonts=[...document.querySelectorAll('main *')].filter(el=>[...el.childNodes].some(n=>n.nodeType===Node.TEXT_NODE&&n.textContent.trim())).map(el=>[el,getComputedStyle(el).fontSize]);window.__fonts.forEach(([el,size])=>el.style.fontSize=(parseFloat(size)*2)+'px')`);
 assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));await shot('1440-texto-ampliado');
 await evaluate(`window.__fonts.forEach(([el])=>el.style.fontSize='')`);
 await command('Emulation.setEmulatedMedia',{features:[{name:'prefers-reduced-motion',value:'reduce'}]});await evaluate(`document.querySelector('[data-home-section="contacto"]').click()`);await wait(`document.querySelector('[data-home-section][aria-current]')?.dataset.homeSection==='contacto'`);
 const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const key of ['movements','allocations','balances_hash','pickings','physical_items'])assert.deepEqual(after[key],before[key]);assert.deepEqual(errors,[]);
 const result={synthetic_database:true,one_h1:true,official_slogan:true,initial_section:true,section_clicks:true,manual_scrollspy:true,no_false_preview_route_active:true,anchor_offset:true,direct_anchor:true,independent_route_and_detail_active:true,shared_cms_viewer:true,escape_focus:true,single_benefits_block:true,no_eager_video_requests:true,real_calendar_projection:true,calendar_error_retry:true,reduced_motion:true,text_200_percent_no_overflow:true,viewports,inventory_unchanged:true,console_errors:errors};await writeFile(join(output,'resultado.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
