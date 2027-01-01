import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797';
const output=resolve(process.argv[3]||'/private/tmp/psr-public-product-video-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-public-product-video-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}


try {
    let port;
    for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    assert.ok(port,'Chrome no inició');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const a=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await a.command('Page.enable');await a.command('Runtime.enable');await a.command('Network.enable');
    // These tests verify the player UI, without fetching third-party audiovisual material.
    await a.command('Network.setBlockedURLs',{urls:['*youtube*','*vimeo*','*ytimg*']});
    const before=await(await fetch(origin+'/__fixture/evidence')).json();
    await a.command('Page.navigate',{url:origin+'/catalogo'});
    await a.wait(`document.readyState==='complete'&&!!document.querySelector('.shop-product__video')`);
    await a.wait(`getComputedStyle(document.querySelector('.shop-product__video')).backgroundColor==='rgb(41, 55, 120)'`);
    await a.wait(`[...document.querySelectorAll('.shop-product__media img')].every(img=>img.complete&&img.naturalWidth>0)`);
    const detailUrl=await a.evaluate(`document.querySelector('.shop-product__detail').href`);
    assert.equal(await a.evaluate(`document.querySelectorAll('iframe').length`),0);
    // Wait for the existing durable cart to finish restoring before measuring its quantity.
    await a.wait(`document.querySelector('[data-cart-save-status]').textContent.includes('Carrito guardado automáticamente en tu cuenta.')`);
    await a.evaluate(`(()=>{const card=document.querySelector('.shop-product__video').closest('article');const more=card.querySelector('[data-public-more]');if(more.getClientRects().length)more.click();else card.querySelector('[data-public-add]').click();})()`);
    await a.wait(`document.querySelector('[data-cart-save-status]').textContent.includes('Carrito guardado automáticamente en tu cuenta.')&&Number(document.querySelector('[data-cart-count]').textContent)>0`);
    const cartCount=await a.evaluate(`document.querySelector('[data-cart-count]').textContent`);
    await a.evaluate(`document.querySelector('.shop-product__video').click()`);
    await a.wait(`document.querySelector('[data-product-view-dialog]').open`);
    assert.equal(await a.evaluate(`location.pathname`),'/catalogo');
    assert.equal(await a.evaluate(`document.querySelectorAll('[data-product-view-target] iframe').length`),1);
    assert.ok(await a.evaluate(`!document.querySelector('[data-product-view-target] iframe').src.includes('autoplay')`));
    assert.equal(await a.evaluate(`document.querySelector('[data-cart-count]').textContent`),cartCount);
    await a.command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
    await a.command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27});
    await a.wait(`!document.querySelector('[data-product-view-dialog]').open&&document.querySelector('[data-product-view-target]').childElementCount===0`);
    assert.ok(await a.evaluate(`document.activeElement.matches('.shop-product__video')`));
    // A filtered catalog replaces the cards through AJAX; its new video action must also work.
    await a.evaluate(`(()=>{const form=document.querySelector('[data-catalog-search]');form.elements.q.value='Artículo';form.requestSubmit();})()`);
    await a.wait(`location.search.includes('q=')&&document.querySelector('[data-catalog-browser]').getAttribute('aria-busy')!=='true'`);
    await a.wait(`!!document.querySelector('.shop-product__video')`);
    await a.evaluate(`document.querySelector('.shop-product__video').click()`);
    await a.wait(`document.querySelector('[data-product-view-dialog]').open`);
    await a.evaluate(`document.querySelector('[data-product-view-close]').click()`);
    await a.wait(`!document.querySelector('[data-product-view-dialog]').open&&document.querySelector('[data-product-view-target]').childElementCount===0`);
    assert.equal(await a.evaluate(`document.querySelector('[data-cart-count]').textContent`),cartCount);
    await a.wait(`document.querySelector('[data-cart-feedback]').hidden`);
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
        await a.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await a.evaluate(`document.activeElement?.blur();window.scrollTo(0,0)`);await delay(200);
        assert.ok(await a.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Catálogo '+name+' sin desbordamiento');
        const shot=await a.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,'catalogo-'+name+'.png'),Buffer.from(shot.data,'base64'));
    }
    await a.command('Page.navigate',{url:detailUrl});
    await a.wait(`document.readyState==='complete'&&!!document.querySelector('.pc-product-video-jump')`);
    assert.equal(await a.evaluate(`document.querySelectorAll('iframe').length`),0);
    await a.wait(`[...document.querySelectorAll('.pc-content-view img')].every(img=>img.complete&&img.naturalWidth>0)`);
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
        await a.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await a.evaluate(`window.scrollTo(0,0)`);await delay(150);
        assert.ok(await a.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Detalle '+name+' sin desbordamiento');
        const shot=await a.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,'detalle-'+name+'.png'),Buffer.from(shot.data,'base64'));
    }
    await a.evaluate(`document.querySelector('.pc-product-video-jump').click()`);
    await a.wait(`location.hash==='#product-videos'`);
    await a.evaluate(`document.querySelector('[data-product-video]').click()`);
    await a.wait(`document.querySelector('[data-product-view-dialog]').open`);
    await a.evaluate(`document.querySelector('[data-product-view-close]').click()`);
    await a.wait(`document.querySelector('[data-product-view-target]').childElementCount===0`);
    const after=await(await fetch(origin+'/__fixture/evidence')).json();assert.deepEqual(after,before,'Sin alteraciones de venta o inventario');
    const result={status:'passed',real_laravel_sqlite:true,product_detail_action:true,inline_video:true,no_autoplay:true,escape_and_focus:true,player_removed_on_close:true,cart_preserved:true,ajax_filters_rebind_video:true,viewports:[1440,768,390],no_operational_writes:true,external_video_playback:false};
    await writeFile(join(output,'resultado.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
