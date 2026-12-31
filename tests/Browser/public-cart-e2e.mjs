import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8799';
const output=resolve(process.argv[3]||'/private/tmp/psr-public-cart-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-public-cart-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
const quantity=`Number(document.querySelector('[data-public-quantity]').textContent)`;
try {
    let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();const a=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);await a.command('Page.enable');await a.command('Network.enable');
    const baseline=await(await fetch(origin+'/__fixture/evidence')).json();
    await a.command('Page.navigate',{url:origin+'/catalogo'});await a.wait(`document.querySelector('[data-public-add]')&&document.readyState==='complete'`);
    assert.equal(await a.evaluate(`document.querySelector('[data-keep-public-cart]')`),null);
    await a.evaluate(`document.querySelector('[data-public-add]').click()`);await a.wait(`${quantity}===1`);
    assert.equal(await a.evaluate(`document.querySelector('[data-product-quantity]').hidden`),false);
    await a.evaluate(`document.querySelector('[data-public-more]').click()`);assert.equal(await a.evaluate(quantity),2);
    await a.evaluate(`document.querySelector('[data-public-less]').click()`);assert.equal(await a.evaluate(quantity),1);
    await a.command('Page.reload');await a.wait(`document.readyState==='complete'&&document.querySelector('[data-public-quantity]')&&${quantity}===1`);
    await a.evaluate(`(() => {const key='psr.public.cart.guest',cached=JSON.parse(localStorage.getItem(key));cached.items[0][1].name='Nombre anterior guardado';localStorage.setItem(key,JSON.stringify(cached));})()`);
    await a.command('Page.reload');await a.wait(`document.readyState==='complete'&&document.querySelector('[data-public-quantity]')&&${quantity}===1`);
    assert.equal(await a.evaluate(`document.querySelector('[data-request-cart] h2').textContent`),await a.evaluate(`document.querySelector('.public-presentation option').dataset.name`));
    await a.command('Page.navigate',{url:origin+'/__fixture/login/1'});await a.wait(`document.readyState==='complete'&&document.querySelector('[data-cart-save-status]')?.textContent.includes('automáticamente en tu cuenta')&&${quantity}===1`);
    const browserControl=await connect((await(await fetch(`http://127.0.0.1:${port}/json/version`)).json()).webSocketDebuggerUrl);
    const context=(await browserControl.command('Target.createBrowserContext')).browserContextId;
    const id=(await browserControl.command('Target.createTarget',{url:'about:blank',browserContextId:context})).targetId;
    const all=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();const b=await connect(all.find(t=>t.id===id).webSocketDebuggerUrl);await b.command('Page.enable');
    await b.command('Page.navigate',{url:origin+'/__fixture/login/1'});await b.wait(`document.querySelector('[data-public-quantity]')&&${quantity}===1`);
    await b.evaluate(`document.querySelector('[data-public-more]').click()`);await b.wait(`document.querySelector('[data-cart-save-status]')?.textContent.includes('automáticamente en tu cuenta')&&${quantity}===2`);
    await a.evaluate(`window.dispatchEvent(new Event('focus'))`);await a.wait(`${quantity}===2`);
    await a.command('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0});
    await a.evaluate(`document.querySelector('[data-public-more]').click()`);await a.wait(`${quantity}===3&&document.querySelector('[data-cart-save-status]').textContent.includes('pendiente')`);
    await a.command('Network.emulateNetworkConditions',{offline:false,latency:0,downloadThroughput:-1,uploadThroughput:-1});await a.evaluate(`window.dispatchEvent(new Event('online'))`);await a.wait(`document.querySelector('[data-cart-save-status]').textContent.includes('automáticamente en tu cuenta')&&${quantity}===3`);
    await b.command('Page.navigate',{url:origin+'/__fixture/login/2'});await b.wait(`document.querySelector('[data-cart-save-status]')?.textContent.includes('automáticamente en tu cuenta')`);assert.equal(await b.evaluate(quantity),0);
    await b.command('Page.navigate',{url:origin+'/__fixture/login/1'});await b.wait(`document.querySelector('[data-public-quantity]')&&${quantity}===3`);
    for(const [name,width,height] of [['escritorio',1280,900],['ipad',768,1024],['telefono',390,844]]){
        await a.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await a.evaluate(`document.querySelector('.shop-product').scrollIntoView({block:'center'})`);await delay(150);
        assert.ok(await a.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
        const shot=await a.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));
    }
    await a.evaluate(`document.querySelector('[data-public-less]').click();document.querySelector('[data-public-less]').click();document.querySelector('[data-public-less]').click()`);await a.wait(`${quantity}===0&&!document.querySelector('[data-public-add]').hidden`);
    const after=await(await fetch(origin+'/__fixture/evidence')).json();for(const field of ['movements','sales','requests','checkouts','balances_hash'])assert.equal(after[field],baseline[field]);
    const results={stepper:true,zero_removes:true,guest_reload:true,renamed_cached_cart:true,automatic_login_import:true,independent_browser_contexts:true,account_recovery:true,cross_account_isolation:true,offline_retry:true,viewports:3,no_transaction_effects:true};
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
