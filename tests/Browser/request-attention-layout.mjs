import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8798';
const output=resolve(process.argv[3]||'/private/tmp/psr-attention-layout-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-attention-layout-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
try {
    let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();const page=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await page.command('Page.enable');
    const requests=await(await fetch(origin+'/__fixture/requests')).json();const results=[];
    for(const [name,width,height,fontSize] of [['escritorio',1440,1000,16],['ipad',768,1024,16],['telefono',390,844,16],['baja-vision',390,844,24]]){
        await page.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await page.command('Page.navigate',{url:origin+'/cashier/solicitudes/'+requests[0].id+'/colaborar'});
        await page.wait(`window.Alpine&&document.querySelector('.request-attention')&&Alpine.$data(document.querySelector('.request-attention')).data&&document.querySelector('#request-collaboration-message')`);
        await page.evaluate(`document.documentElement.style.fontSize='${fontSize}px';document.querySelector('#request-collaboration-message').scrollIntoView({block:'center'})`);await delay(100);
        assert.ok(await page.evaluate(`(()=>{const a=document.querySelector('.request-attention'),s=a.querySelector('summary').getBoundingClientRect(),h=a.closest('.shell-header').getBoundingClientRect();return getComputedStyle(a).position==='static'&&s.left>=0&&s.right<=innerWidth&&s.top>=h.top&&s.bottom<=h.bottom+1;})()`),name+' control inside header');
        assert.ok(await page.evaluate(`(()=>{const s=document.querySelector('.request-attention summary').getBoundingClientRect(),h=document.querySelector('.shell-header').getBoundingClientRect();return [...document.querySelectorAll('.shell-main button')].filter(e=>{const r=e.getBoundingClientRect();return r.height&&r.top>=h.bottom&&r.bottom<=innerHeight;}).every(e=>{const r=e.getBoundingClientRect();return !(r.left<s.right&&r.right>s.left&&r.top<s.bottom&&r.bottom>s.top);});})()`),name+' actions remain accessible');
        await page.evaluate(`document.querySelector('.request-attention summary').click()`);await delay(100);
        assert.ok(await page.evaluate(`(()=>{const r=document.querySelector('.request-attention-panel').getBoundingClientRect();return document.querySelector('.request-attention details').open&&r.left>=0&&r.right<=innerWidth+1&&r.top>=0&&r.bottom<=innerHeight+1;})()`),name+' popup fits viewport');
        await page.evaluate(`document.querySelector('.request-attention-panel a').focus()`);await page.command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
        await page.wait(`!document.querySelector('.request-attention details').open`);
        assert.ok(await page.evaluate(`document.activeElement===document.querySelector('.request-attention summary')`));
        await page.evaluate(`document.querySelector('.request-attention summary').click();document.querySelector('.request-collab h2').click()`);await page.wait(`!document.querySelector('.request-attention details').open`);
        const shot=await page.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));
        results.push({viewport:name,control_in_header:true,no_action_overlap:true,popup_fits:true,escape_restores_focus:true,outside_closes:true});
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
