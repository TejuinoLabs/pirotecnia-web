import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8798';
const output = resolve(process.argv[3] || 'docs/implementacion/plataforma-publica/navegacion-unificada/evidencia');
const profile = await mkdtemp(join(tmpdir(), 'psr-platform-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'], { stdio:'ignore' });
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
    const catalogOrigin=process.env.PSR_CATALOG_ORIGIN||'http://127.0.0.1:8799';
    let baseline;
    for(const [viewport,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      for(const [page,path] of [['inicio','/'],['solicitud','/eventos/solicitar'],['disponibilidad','/disponibilidad'],['seguimiento','/consultar-evento'],['cuenta','/mi-cuenta?fixture_role=customer'],['catalogo',catalogOrigin+'/catalogo']]) {
        await command('Page.navigate',{url:path.startsWith('http')?path:origin+path});
        await wait(`document.readyState==='complete'&&!!document.querySelector('[data-public-header]')`);
        await evaluate('document.fonts.ready');await delay(150);
        const state=await evaluate(`({headers:document.querySelectorAll('[data-public-header]').length,navs:document.querySelectorAll('[data-public-header] nav').length,links:[...document.querySelectorAll('[data-public-nav] a')].map(a=>[a.textContent.trim(),a.getAttribute('href')==='#catalogo'?'/catalogo':a.getAttribute('href')]),width:innerWidth,scrollWidth:document.documentElement.scrollWidth,menuHidden:document.querySelector('[data-public-nav]').hidden,toggleHidden:document.querySelector('[data-public-nav-toggle]').hidden})`);
        assert.equal(state.headers,1);assert.equal(state.navs,1);baseline??=state.links;assert.deepEqual(state.links,baseline,viewport+'/'+page+' shares links');
        assert.ok(state.scrollWidth<=width+1,viewport+'/'+page+' overflow '+state.scrollWidth);
        assert.equal(state.menuHidden,width<=1130);assert.equal(state.toggleHidden,width>1130);
        if(page==='catalogo') {
          await evaluate(`window.__navigationFixture=true;document.querySelector('[data-public-add]').click()`);
          if(width<=1130)await evaluate(`document.querySelector('[data-public-nav-toggle]').click()`);
          await evaluate(`document.querySelector('[data-open-cart]').click()`);
          if(width<=1130)assert.ok(await evaluate(`document.querySelector('[data-public-nav]').hidden`),'Cart closes mobile navigation');
          await wait(`!document.querySelector('[data-shop-panel=carrito]').hidden`);
          if(width<=1130)await evaluate(`document.querySelector('[data-public-nav-toggle]').click()`);
          await evaluate(`document.querySelector('[data-public-nav] a[href="#catalogo"]').click()`);
          await wait(`!document.querySelector('[data-shop-panel=catalogo]').hidden`);
          assert.ok(await evaluate(`window.__navigationFixture===true&&document.querySelector('[data-cart-count]').textContent==='1'`),'Header preserves in-memory cart');
        }
        if(width<=1130){
          await evaluate(`document.querySelector('[data-public-nav-toggle]').focus()`);await key('Enter','Enter',13);
          assert.ok(await evaluate(`!document.querySelector('[data-public-nav]').hidden&&document.querySelector('[data-public-nav-toggle]').getAttribute('aria-expanded')==='true'`));
          await key('Tab','Tab',9);assert.ok(await evaluate(`document.querySelector('[data-public-nav]').contains(document.activeElement)`),viewport+'/'+page+' Tab reaches navigation');
          await key('Escape','Escape',27);assert.ok(await evaluate(`document.querySelector('[data-public-nav]').hidden&&document.activeElement===document.querySelector('[data-public-nav-toggle]')`));
          await key('Enter','Enter',13);
          assert.ok(await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Expanded menu stays within viewport');
        }
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,viewport+'-'+page+'.png'),Buffer.from(shot.data,'base64'));
        results.push({viewport,page,width,height,shared_navigation:true,overflow:false,keyboard:width<=1130,cart_preserved:page==='catalogo'});
      }
    }
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(results.length+' escenarios de navegación compartida aprobados.');
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
