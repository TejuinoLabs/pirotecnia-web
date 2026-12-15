import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8798';
const output=resolve(process.argv[3]||'/private/tmp/psr-collaboration-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-collaboration-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
const model=`Alpine.$data(document.querySelector('.request-collab'))`;
try{
    let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();const staff=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await staff.command('Page.enable');
    const customerId=(await staff.command('Target.createTarget',{url:'about:blank'})).targetId;const all=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();const customer=await connect(all.find(t=>t.id===customerId).webSocketDebuggerUrl);await customer.command('Page.enable');
    const metadata=await(await fetch(origin+'/__fixture/requests')).json();const baseline=await(await fetch(origin+'/__fixture/evidence')).json();assert.equal(metadata.length,2);
    await staff.command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await staff.command('Page.navigate',{url:origin+'/cashier/solicitudes/'+metadata[0].id+'/colaborar'});
    await staff.wait(`window.Alpine&&document.querySelector('.request-collab')&&${model}.state`);
    await customer.command('Page.navigate',{url:metadata[0].tracking});await customer.wait(`window.Alpine&&document.querySelector('.request-collab')`);
    await customer.wait(`${model}.state&&${model}.unlocked`);
    await customer.evaluate(`${model}.sendCode()`);await customer.wait(`${model}.challengeId!==''`);
    const code=(await(await fetch(origin+'/__fixture/code')).json()).code;assert.match(code,/^[0-9]{6}$/);
    await customer.evaluate(`${model}.verificationCode=${JSON.stringify(code)};${model}.verify()`);await customer.wait(`${model}.state&&${model}.connected`);
    const denied=await customer.evaluate(`fetch(${JSON.stringify(metadata[1].tracking+'x/collaboration')},{headers:{Accept:'application/json'}}).then(r=>r.status)`);assert.equal(denied,404);
    await staff.evaluate(`${model}.beginEdit();${model}.items[0].quantity=4;${model}.message='Proponemos cuatro paquetes para completar la decoración.';${model}.save('propose')`);
    await customer.wait(`${model}.state.revision===1`);assert.equal(await customer.evaluate(`${model}.state.original.items[0].quantity`),'2');assert.equal(await customer.evaluate(`${model}.state.draft.items[0].quantity`),'4');
    await customer.evaluate(`${model}.save('accept')`);await staff.wait(`${model}.state.accepted_revision===1`);
    await staff.evaluate(`${model}.beginEdit();${model}.items[0].quantity=6;${model}.message='Conservo seis paquetes en mi captura'`);await staff.evaluate(`Alpine.nextTick()`);await staff.evaluate(`document.querySelector('#request-collaboration-message').focus();document.querySelector('#request-collaboration-message').setSelectionRange(4,4)`);
    await customer.evaluate(`${model}.message='Necesito confirmar otra fecha';${model}.save('comment')`);
    await staff.wait(`${model}.remote?.revision===3`);
    assert.equal(await staff.evaluate(`${model}.items[0].quantity`),6);assert.equal(await staff.evaluate(`document.activeElement.id`),'request-collaboration-message');assert.equal(await staff.evaluate(`document.activeElement.selectionStart`),4);
    await staff.evaluate(`${model}.useRemote(true);${model}.save('propose')`);await customer.wait(`${model}.state.proposal_revision===4`);assert.equal(await customer.evaluate(`${model}.state.accepted_revision`),null);
    const stale=await customer.evaluate(`(async()=>{try{await ${model}.api(${model}.endpoint,'POST',{action:'accept',operation_id:crypto.randomUUID(),revision:4,proposal_revision:1});return 200;}catch(e){return e.status;}})()`);assert.equal(stale,409);
    const results=[{guest_email_verification:true,tampered_private_link_denied:true,live_staff_customer_updates:true,exact_revision_acceptance:true,acceptance_invalidated:true,conflict_preserves_capture:true,focus_and_caret_preserved:true}];
    for(const [name,width,height]of[['desktop',1440,1000],['ipad',768,1024],['phone',390,844]]){
        await customer.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(150);await customer.evaluate(`Promise.race([document.fonts.ready,new Promise(done=>setTimeout(done,3000))])`);
        assert.ok(await customer.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),name+' overflow');await customer.evaluate(`document.querySelector('.request-collab').scrollIntoView({block:'start'})`);
        const shot=await customer.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport:name,no_horizontal_overflow:true});
    }
    await staff.wait(`Alpine.$data(document.querySelector('.request-attention')).data`);const widget=`Alpine.$data(document.querySelector('.request-attention'))`;
    const pending=await staff.evaluate(`${widget}.data.pending`);await staff.evaluate(`${widget}.read(${widget}.data.notifications[0])`);assert.equal(await staff.evaluate(`${widget}.data.pending`),pending);assert.equal(await staff.evaluate(`document.querySelectorAll('dialog[open]').length`),0);
    const screenshot=await staff.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'administracion.png'),Buffer.from(screenshot.data,'base64'));
    const after=await(await fetch(origin+'/__fixture/evidence')).json();assert.equal(after.sales,baseline.sales);assert.equal(after.movements,baseline.movements);assert.equal(after.checkouts,baseline.checkouts);assert.equal(after.balances_hash,baseline.balances_hash);
    results.push({notification_read_does_not_resolve:true,no_unexpected_modal:true,no_sales_or_inventory_effects:true});
    await writeFile(join(output,'results.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
