import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8798';
const output=resolve(process.argv[3]||'/private/tmp/psr-simple-tracking-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-simple-tracking-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
const model=`Alpine.$data(document.querySelector('.customer-conversation'))`;
try{
 let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
 const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json(),page=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await page.command('Page.enable');await page.command('Network.enable');
 const records=await(await fetch(origin+'/__fixture/requests')).json();
 await page.command('Page.navigate',{url:records[0].tracking});await page.wait(`window.Alpine&&document.querySelector('.customer-conversation')&&${model}.state`);
 assert.equal(await page.evaluate(`${model}.emailVerified`),false);assert.ok(await page.evaluate(`${model}.unlocked`));assert.equal((await(await fetch(origin+'/__fixture/code')).json()).code,null);
 assert.equal(await page.evaluate(`document.querySelector('.shop-success')`),null);
 const results=[];
 for(const [name,width,height,font]of[['escritorio',1280,900,16],['ipad',768,1024,16],['telefono',390,844,16],['texto-ampliado',390,844,24]]){
  await page.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await page.evaluate(`document.documentElement.style.fontSize='${font}px';window.scrollTo(0,0)`);await delay(100);
  assert.ok(await page.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),name+' overflow');
  assert.ok(await page.evaluate(`(()=>{const a=document.querySelector('.tracking-actions a').getBoundingClientRect();return a.height>=48&&a.width>0&&a.left>=0&&a.right<=innerWidth&&a.top>=0&&a.bottom<=innerHeight;})()`),name+' edit visible');
  assert.equal(await page.evaluate(`document.querySelector('.tracking-verification').open`),false);
  const shot=await page.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport:name,edit_visible_without_code:true,no_overflow:true,verification_collapsed:true});
 }
 await page.command('Emulation.setDeviceMetricsOverride',{width:1280,height:900,deviceScaleFactor:1,mobile:false});await page.evaluate(`document.documentElement.style.fontSize='16px';document.querySelector('.tracking-actions a').click()`);await page.wait(`location.pathname==='/catalogo'&&document.querySelector('[data-draft-save-status]')?.textContent.includes('Borrador guardado')`);
 assert.equal(await page.evaluate(`document.querySelector('.shop-quantity input').value`),'2');await page.evaluate(`window.confirm=()=>true;document.querySelector('[data-cancel-request-draft]').click()`);await page.wait(`location.pathname.startsWith('/pedido/')&&window.Alpine&&document.querySelector('.customer-conversation')&&${model}.state`);
 assert.equal(await page.evaluate(`${model}.emailVerified`),false);
 await page.command('Page.navigate',{url:records[1].tracking});await page.wait(`window.Alpine&&document.querySelector('.customer-conversation')&&${model}.state`);
 await page.evaluate(`document.querySelector('.tracking-verification summary').click();document.querySelector('.tracking-verification button').click()`);await page.wait(`${model}.challengeId!==''`);
 const code=(await(await fetch(origin+'/__fixture/code')).json()).code;assert.match(code,/^[0-9]{6}$/);
 await page.evaluate(`${model}.verificationCode='000000';${model}.verify()`);await page.wait(`${model}.verificationError!==''`);assert.equal(await page.evaluate(`${model}.unlocked`),true);assert.equal(await page.evaluate(`${model}.error`),'');
 await page.evaluate(`${model}.verificationCode=${JSON.stringify(code)};${model}.verify()`);await page.wait(`${model}.emailVerified`);
 await page.evaluate(`document.querySelector('.tracking-verification').scrollIntoView({block:'center'})`);const optional=await page.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'verificacion-opcional.png'),Buffer.from(optional.data,'base64'));
 await page.command('Network.setBlockedURLs',{urls:['*/build/assets/*.js']});await page.command('Page.navigate',{url:records[0].tracking});await page.wait(`document.readyState==='complete'&&document.querySelector('.tracking-heading h1')`);
 assert.ok(await page.evaluate(`document.querySelector('.tracking-heading').getBoundingClientRect().height>0&&document.querySelector('.tracking-actions a').getBoundingClientRect().height>=48`));
 const fallback=await page.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'sin-javascript.png'),Buffer.from(fallback.data,'base64'));
 results.push({no_automatic_code:true,edit_and_cancel_without_email_verification:true,optional_code_works:true,invalid_code_does_not_block:true,server_rendered_content_without_javascript:true});await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results));
}finally{connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
