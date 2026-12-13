import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || '/private/tmp/psr-technician-payments-evidence');
const profile = await mkdtemp(join(tmpdir(), 'psr-platform-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless','--allow-file-access-from-files','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'], { stdio:'ignore' });
let socket;
const results = [];
try {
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
    const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}throw Error('Estado no alcanzado: '+expression);};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};


    const fixture=view=>'file:///private/tmp/psr-technician-'+view+'.html';
    for (const [name,width,height] of [['desktop',1440,1000],['ipad',768,1024],['mobile',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      for (const view of ['technicians','events','unreviewed','payment','configure','reconcile','history']) {
        await command('Page.navigate',{url:fixture(view)});
        await wait(`document.querySelector('[data-technician-workspace]')?.dataset.initialized`);await delay(150);
        assert.equal(await evaluate(`document.querySelectorAll('.tw-tabs a').length`),5);
        assert.ok(await evaluate(`document.querySelector('main.technician-payments').scrollWidth<=document.querySelector('main.technician-payments').clientWidth+1`),name+'/'+view+': workspace must fit viewport');
        if(view==='technicians') {
          assert.ok(await evaluate(`document.querySelector('.tw-table tbody tr').textContent.includes('Ana Martínez')`));
          assert.equal(await evaluate(`document.querySelectorAll('[data-operation-row]').length`),0);
        }
        if(view==='unreviewed') {
          assert.equal(await evaluate(`document.querySelectorAll('[data-event-choice]').length`),15);
          assert.ok(await evaluate(`!!document.querySelector('a[rel=next]')`));
          assert.ok(await evaluate(`document.querySelector('main').textContent.includes('Por determinar')`));
        }
        if(view==='payment') {
          assert.equal(await evaluate(`document.querySelector('[data-operation-submit]').disabled`),true);
          await evaluate(`document.querySelector('[data-check-all]').click()`);await delay(100);
          assert.equal(await evaluate(`document.querySelector('[data-operation-submit]').disabled`),false);
          assert.ok(await evaluate(`document.querySelector('[data-operation-total]').textContent.includes('$2,800.65 MXN')`));
          await evaluate(`document.querySelector('[data-batch-amount]').value='1000.05';document.querySelector('[data-distribute]').click()`);await delay(100);
          assert.ok(await evaluate(`document.querySelector('[data-operation-total]').textContent.includes('$1,000.05 MXN')`));
          await evaluate(`document.querySelector('[data-operation-submit]').click()`);await delay(100);
          assert.equal(await evaluate(`document.querySelector('[data-financial-confirm]').open`),true);
          assert.ok(await evaluate(`document.querySelector('[data-confirm-preview]').textContent.includes('1,000.05')`));
          await evaluate(`document.querySelector('[data-financial-confirm] button[value=confirm]').click()`);await delay(100);
          assert.ok(await evaluate(`window.financialSubmission?.fields.some(([k,v])=>k==='kind'&&v==='settlement')`));
          assert.equal(await evaluate(`window.financialSubmission.fields.filter(([k])=>k.endsWith('[amount]')).length`),1);
        }
        if(view==='configure') {
          await evaluate(`document.querySelector('form[data-operation=configure] [data-check-all]').click();document.querySelector('[data-common-base]').value='650.25';document.querySelector('[data-apply-base]').click()`);await delay(80);
          await evaluate(`document.querySelector('[data-operation-submit]').click()`);await delay(80);
          assert.equal(await evaluate(`document.querySelector('[data-financial-confirm]').open`),true);
          assert.ok(await evaluate(`document.querySelector('[data-confirm-preview]').textContent.includes('650.25')`));
          await evaluate(`document.querySelector('[data-financial-confirm]').close('cancel')`);
        }
        if(view==='reconcile') {
          await evaluate(`document.querySelector('[data-check-all]').click();document.querySelector('[data-operation-submit]').click()`);await delay(80);
          assert.equal(await evaluate(`document.querySelector('[data-financial-confirm]').open`),true);
          assert.ok(await evaluate(`document.querySelector('[data-confirm-explanation]').textContent.includes('desconocida')`));
          await evaluate(`document.querySelector('[data-financial-confirm]').close('cancel')`);
        }
        await evaluate(`window.scrollTo(0,0);Promise.race([document.fonts.ready,new Promise(r=>setTimeout(r,2500))])`);await delay(150);
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'-'+view+'.png'),Buffer.from(shot.data,'base64'));
        results.push({name,view,compact:true,overflow:false});
      }
    }
    await command('Page.navigate',{url:fixture('technicians')});await wait(`document.querySelector('[data-technician-workspace]')?.dataset.initialized`);
    await evaluate(`document.documentElement.classList.remove('dark')`);await delay(100);
    await evaluate(`Promise.race([document.fonts.ready,new Promise(r=>setTimeout(r,2500))])`);
    const light=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'mobile-light.png'),Buffer.from(light.data,'base64'));
    await writeFile(join(output,'results.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
