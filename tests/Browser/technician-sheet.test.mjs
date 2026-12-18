import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797',output=resolve(process.argv[3]||'/private/tmp/psr-event-connected-ui');
const phase='sheet';
assert.match(origin,/^http:\/\/127\.0\.0\.1:\d+$/,'Only the isolated loopback server is allowed.');
const profile=await mkdtemp(join(tmpdir(),'psr-event-connected-chrome-'));await mkdir(output,{recursive:true});
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});let socket;
const results=[];
try{
    let port;
    for(let i=0;i<100;i++) { try {port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch {await delay(100);} }
    assert.ok(port,'Chrome no inició');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
    let serial=0;const pending=new Map();
    socket.addEventListener('message',event=>{const message=JSON.parse(event.data),r=pending.get(message.id);if(!r)return;clearTimeout(r.timer);pending.delete(message.id);message.error?r.fail(Error(message.error.message)):r.ok(message.result);});
    const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
    const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
    await command('Page.enable');
    const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}throw Error('Estado no alcanzado: '+expression+' · '+await evaluate(`document.querySelector('dialog[open]')?.textContent||document.querySelector('#inventory-content')?.textContent`));};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};

    const fixture=await(await fetch(origin+'/__fixture/connected')).json(),event=fixture.scenario.events[0];
    await command('Page.navigate',{url:origin+'/events/'+event+'/technician-sheet'});await wait(`document.querySelector('#inventory-content h2')?.textContent.includes('HT-')`);
    assert.ok(await evaluate(`document.querySelector('#inventory-content h2').textContent.includes('Validada')`));
    assert.equal(await evaluate(`!![...document.querySelectorAll('button')].find(b=>b.textContent==='Revisar lo que recibí')`),false,'Almacén no confirma por el técnico');
    await evaluate(`[...document.querySelectorAll('button')].find(b=>b.textContent==='Consultar historial').click()`);await wait(`document.querySelector('#inventory-content').textContent.includes('Historial de revisiones')`);
    for(const [name,width,height]of [['escritorio',1440,900],['ipad',768,1024],['movil',390,844]]){await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(100);assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Overflow '+name);const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,'hoja-'+name+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport:name,no_horizontal_overflow:true});}
    results.push({same_authoritative_sheet:true,validated_state:true,warehouse_cannot_sign_for_technician:true,history_loaded:true});await writeFile(join(output,'sheet-browser.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();browser.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
