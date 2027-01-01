import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin='http://127.0.0.1:8797',fixture=JSON.parse(await readFile(process.argv[2],'utf8')),s=fixture.scenario;
const output=resolve('docs/implementacion/preparacion-real-eventos/evidencia');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-real-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}assert.ok(port,'Chrome must start');
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
 let serial=0;const pending=new Map();socket.addEventListener('message',event=>{const m=JSON.parse(event.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});
 const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
 const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
 const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('State not reached: '+expression);};
 await command('Page.enable');await command('Runtime.enable');await command('Network.enable');await command('Network.setBlockedURLs',{urls:['*youtube*','*vimeo*','*google-analytics*']});
 const before=await(await fetch(origin+'/__fixture/evidence')).json();
 await command('Page.navigate',{url:origin+`/events/${s.event}/preparation`});await wait(`document.querySelector('.erp-heading')?.textContent.includes('Preparación real · datos sintéticos')`);
 const click=text=>evaluate(`[...document.querySelectorAll('.erp-workspace button')].find(b=>b.textContent===${JSON.stringify(text)}).click()`);
 await click('Escanear / buscar producto');
 await evaluate(`(()=>{const f=document.querySelector('.erp-editor form');f.querySelector('input').value='REAL-QA-1';f.requestSubmit();})()`);
 await wait(`document.querySelector('.erp-results')?.textContent.includes('Producto físico alternativo')`);
 await evaluate(`document.querySelector('.erp-results button').click()`);
 await wait(`!!document.querySelector('form.erp-editor')`);
 await evaluate(`(()=>{const f=document.querySelector('form.erp-editor'),selects=f.querySelectorAll('select'),inputs=f.querySelectorAll('input');selects[1].value='${s.requirement}';inputs[0].value='3.000';inputs[1].value='2.000';inputs[2].value='Sustitución manual autorizada · QA';f.requestSubmit();})()`);
 await wait(`document.querySelector('.erp-list')?.textContent.includes('Sustitución manual · Producto físico alternativo')`);
 assert.ok(await evaluate(`document.querySelector('.erp-list').textContent.includes('Original contratado')`));
 const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const field of ['movements','pickings','balances_hash'])assert.equal(after[field],before[field]);assert.equal(after.allocations,before.allocations+1);
 const results=[];
 for(const [name,width,height]of [['telefono',390,844],['ipad',820,1180],['escritorio',1440,1000]]){
  await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:width<500});await evaluate('window.scrollTo(0,0)');await delay(300);const overflow=await evaluate('document.documentElement.scrollWidth>innerWidth+1');assert.equal(overflow,false,name+' horizontal overflow');const image=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(image.data,'base64'));results.push({name,width,height,no_horizontal_overflow:true});
 }
 await writeFile(join(output,'web.json'),JSON.stringify({scenario:'disposable',manual_substitution:true,original_preserved:true,stock_unchanged_before_delivery:true,reservation_created_once:true,viewports:results},null,2));console.log(JSON.stringify(results));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);await rm(profile,{recursive:true,force:true});}
