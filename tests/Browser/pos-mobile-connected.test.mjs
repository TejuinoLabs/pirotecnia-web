import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp, mkdir, readFile, writeFile, rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const manifest = process.argv[2];
assert.ok(manifest?.startsWith('/private/tmp/psr-access-phase2-'));
const fixture = JSON.parse(await readFile(manifest, 'utf8'));
const origin = 'http://127.0.0.1:8804';
const output = '/private/tmp/psr-pos-mobile-after'; await mkdir(output, {recursive: true});
const profile = await mkdtemp(join(tmpdir(), 'psr-access-browser-'));
const chrome = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless', '--disable-renderer-backgrounding', '--disable-background-timer-throttling', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--password-store=basic', '--use-mock-keychain', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], {stdio: 'ignore'});
let socket; const results = [], errors = [];
try {
    let port;
    for (let attempt = 0; attempt < 100; attempt++) {try {port = (await readFile(join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]; break;} catch {await delay(70);}}
    assert.ok(port, 'Chrome did not start');
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket = new WebSocket(targets.find(target => target.type === 'page').webSocketDebuggerUrl);
    await new Promise((resolve, reject) => {socket.addEventListener('open', resolve, {once: true}); socket.addEventListener('error', reject, {once: true});});
    let next = 0; const pending = new Map();
    socket.addEventListener('message', event => {const message = JSON.parse(event.data); if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text); const item = pending.get(message.id); if (!item) return; clearTimeout(item.timer); pending.delete(message.id); message.error ? item.reject(Error(message.error.message)) : item.resolve(message.result);});
    const command = (method, params = {}) => new Promise((resolve, reject) => {const id = ++next, timer = setTimeout(() => {pending.delete(id); reject(Error(method + ' timeout'));}, 20000); pending.set(id, {resolve, reject, timer}); socket.send(JSON.stringify({id, method, params}));});
    const evaluate = async expression => {const value = await command('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true}); assert.ok(!value.exceptionDetails, value.exceptionDetails?.exception?.description || 'Browser evaluation failed'); return value.result.value;};
    const wait = async expression => {for (let i = 0; i < 150; i++) {if (await evaluate(expression)) return; await delay(80);} throw Error('Browser state timed out: '+expression+' '+JSON.stringify(errors)+' '+(await evaluate('JSON.stringify({width:innerWidth,height:innerHeight,vv:visualViewport.height,scale:visualViewport.scale,compact:window.Alpine?.$data(document.querySelector(".pos"))?.compactUi,visible:document.querySelector(".pos")?.style.getPropertyValue("--pos-visible-height"),path:location.pathname,alpine:typeof window.Alpine,pos:typeof window.cashierPOS,state:window.Alpine?.$data(document.querySelector(".pos"))?.draftError,scripts:[...document.scripts].map(s=>s.src)})')));};
    const go = async path => {await command('Page.navigate', {url: path.startsWith('http') ? path : origin + path}); await wait('document.readyState === "complete"');};
    const fill = async (selector, value) => evaluate(`(() => {const field=document.querySelector(${JSON.stringify(selector)}); if(!field) throw Error('Missing form field'); field.value=${JSON.stringify(value)}; field.dispatchEvent(new Event('input',{bubbles:true})); field.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    const app = 'window.Alpine?.$data(document.querySelector(".access-panel"))';
    const login = async identity => {await go('/login'); await wait('!!document.querySelector("input[name=email]")'); await fill('input[name=email]', identity.email); await fill('input[name=password]', identity.password); await evaluate('document.querySelector("input[name=email]").form.requestSubmit()'); await wait('location.pathname !== "/login" && document.readyState === "complete"');};
    await command('Page.enable'); await command('Page.bringToFront');await command('Emulation.setFocusEmulationEnabled',{enabled:true}); await command('Runtime.enable');
    await command('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1100, deviceScaleFactor: 1, mobile: false});



    const pos = '(window.Alpine?.$data(document.querySelector(".pos")))';
    const api = async (path, method='GET', body) => evaluate(`${pos}.api(${JSON.stringify(path)},${JSON.stringify(method)},${body===undefined?'undefined':JSON.stringify(body)})`);
    const enter = async who => { await login(who); await go('/cashier'); await wait(`${pos}?.draftReady===true && !${pos}.busy && !${pos}.catalogLoading`); };
    const logout = async () => { await go('/logout'); await wait('!!document.querySelector("input[name=email]")'); };
    await enter(fixture.users.brotherA);
    await evaluate(`${pos}.changeLocation(${fixture.phase5.matriz})`);
    const product = (await api('/context?q=HYBRID-TEST&location_id='+fixture.phase5.matriz)).data.products.data.find(p=>p.id===fixture.hybrid.product);
    await evaluate(`${pos}.keepCart=false;${pos}.form.items=[];${pos}.add(${JSON.stringify(product)})`);
    await evaluate(`${pos}.mobilePane='cart'`);
    await wait(`${pos}.compactUi !== undefined`);
    const initial = await evaluate(`JSON.stringify(${pos}.form.items[0])`);
    const resize = async (width,height) => {await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await wait(`innerWidth===${width} && innerHeight===${height} && ${pos}.compactUi===${width<960||height>=width} && document.querySelector('.pos').style.getPropertyValue('--pos-visible-height')==='${height}px'`);await evaluate('new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))');};
    const click = selector => evaluate(`document.querySelector(${JSON.stringify(selector)}).focus();document.querySelector(${JSON.stringify(selector)}).click()`);
    const close = name => evaluate(`${pos}.closeDialog('${name}')`);
    await resize(390,844);
    await wait(`${pos}.compactUi`);
    await evaluate(`${pos}.openQuantity(${pos}.form.items[0])`);
    await wait(`${pos}.$refs.quantityDialog.open`);
    await evaluate(`${pos}.quantityInput='123';${pos}.saveLineQuantity()`);
    assert.equal(await evaluate(`${pos}.form.items[0].count`),123,'Manual quantity uses current cart line');
    assert.equal(await evaluate(`${pos}.$refs.quantityDialog.open`),false);
    await evaluate(`${pos}.openQuantity(${pos}.form.items[0])`);
    await wait(`${pos}.$refs.quantityDialog.open`);
    await evaluate(`${pos}.quantityInput='1.5';${pos}.saveLineQuantity()`);
    assert.equal(await evaluate(`${pos}.form.items[0].count`),123);
    assert.ok(await evaluate(`${pos}.quantityError`));await close('quantityDialog');
    await evaluate(`${pos}.error='';${pos}.form.items=[JSON.parse(${JSON.stringify(initial)})]`);
    // Hold references to the original controls to prove that resizing never clones them.
    await evaluate(`window.posControls=[...document.querySelectorAll('[data-ui-group]')];window.posCode=document.querySelector('#pos-promotion-code')`);
    await click('.context-summary');await wait(`${pos}.$refs.contextDialog.open`);
    assert.equal(await evaluate(`document.querySelector('[data-ui-slot=context] select').value`),String(fixture.phase5.matriz));
    await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27,nativeVirtualKeyCode:27});
    await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27,nativeVirtualKeyCode:27});
    await wait(`!${pos}.$refs.contextDialog.open`);
    assert.equal(await evaluate('document.activeElement.matches(".context-summary")'),true,'Escape restores focus');
    for (const name of ['saleOptionsDialog','promotionDialog','totalsDialog','operationDialog']) {
      await evaluate(`${pos}.showDialog('${name}')`);await wait(`${pos}.$refs.${name}.open`);
      assert.equal(await evaluate('document.querySelectorAll("dialog[open]").length'),1);await close(name);
    }
    await evaluate(`${pos}.showDialog('operationDialog')`);await wait(`${pos}.$refs.operationDialog.open`);
    await evaluate(`${pos}.showDialog('contextDialog')`);await wait(`${pos}.$refs.contextDialog.open`);
    assert.equal(await evaluate('document.querySelectorAll("dialog[open]").length'),1);await close('contextDialog');
    for(const [width,height] of [[320,568],[375,667],[360,800],[390,844],[430,932],[412,915],[768,1024],[1024,768],[1366,768],[1920,1080]]) {
      await resize(width,height);
      for(const count of [0,1,2,5,20,50]) {
        await evaluate(`(() => {const p=${pos};const base=JSON.parse(${JSON.stringify(initial)});p.form.items=Array.from({length:${count}},(_,i)=>({...base,line_uuid:'ui-'+i,product_id:base.product_id+i,id:base.product_id+i,name:'Producto '+(i+1)+' con un nombre largo para comprobar el ajuste del texto sin truncarlo',presentation_label:'Caja con presentación larga de prueba',count:123,unit_price:'12345.67'}));})()`);
        await delay(60);
        const metric = await evaluate(`(() => {const r=document.querySelector('.pos'),s=r.querySelector('.cart-scroll'),head=r.querySelector('.cart-head'),checkout=r.querySelector('.checkout');s.scrollTop=s.scrollHeight;const last=r.querySelector('.line:last-child')?.getBoundingClientRect();return {width:innerWidth,height:innerHeight,count:${count},compact:${pos}.compactUi,listHeight:s.clientHeight,overflow:document.documentElement.scrollWidth>innerWidth+2,lastReachable:!last||last.bottom<=s.getBoundingClientRect().bottom+2,checkoutBelow:checkout.getBoundingClientRect().top>=s.getBoundingClientRect().bottom-2};})()`);
        assert.ok(metric.listHeight>0,JSON.stringify(metric));assert.equal(metric.overflow,false,JSON.stringify(metric));assert.ok(metric.lastReachable,JSON.stringify(metric));assert.ok(metric.checkoutBelow,JSON.stringify(metric));results.push(metric);
        if(count===1) await evaluate('document.querySelector(".cart-scroll").scrollTop=0');
        if(count===1) await writeFile(join(output,`one-${width}x${height}.png`),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
      }
      await writeFile(join(output,`${width}x${height}.png`),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
      assert.equal(await evaluate('window.posControls.every(node=>node.isConnected) && window.posCode===document.querySelector("#pos-promotion-code")'),true,'Original controls survive layout changes');
    }
    await resize(390,844);
    await evaluate(`${pos}.q='búsqueda conservada';${pos}.group='toy';${pos}.category='123';${pos}.form.promotion_code='UI-SIN-APLICAR';${pos}.form.client_name='Cliente sintético conservado'`);
    const navigationSnapshot=await evaluate(`JSON.stringify({q:${pos}.q,group:${pos}.group,category:${pos}.category,form:${pos}.form})`);
    const scroll = await evaluate('document.querySelector(".cart-scroll").scrollTop');
    await evaluate(`${pos}.switchPosPane('catalog')`);await delay(70);await evaluate(`${pos}.switchPosPane('cart')`);await delay(70);
    assert.equal(await evaluate('document.querySelector(".cart-scroll").scrollTop'),scroll,'Cart scroll preserved');
    assert.equal(await evaluate(`JSON.stringify({q:${pos}.q,group:${pos}.group,category:${pos}.category,form:${pos}.form})`),navigationSnapshot,'Search, filters, customer, code and cart preserved');
    for(const mode of ['cash','credit','consignment','mixed']) {
      await evaluate(`${pos}.form.sale_mode='${mode}'`);await delay(40);
      assert.ok(await evaluate('document.querySelector(".charge").textContent.trim().length>0'));
    }
    await evaluate(`${pos}.form.sale_mode='cash';${pos}.pending={request_id:'ui-only'};`);await delay(40);
    assert.equal(await evaluate('document.querySelector(".charge").textContent'),'Recuperar operación');
    await evaluate(`${pos}.pending=null;${pos}.prefs.enabled=true;${pos}.prefs.text=2;${pos}.prefs.contrast=true`);
    for(const [width,height] of [[320,568],[667,375],[768,1024]]) {
      await resize(width,height);
      await writeFile(join(output,`debug-text-${width}x${height}.png`),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
      assert.ok(await evaluate('[...document.querySelectorAll(".checkout-summary strong,.charge")].every(el=>el.scrollWidth<=el.clientWidth+2)'),'Large monetary amounts must reflow');
      assert.ok(await evaluate('document.querySelector(".cart-scroll").clientHeight>100'),await evaluate('JSON.stringify({width:innerWidth,height:innerHeight,classes:document.querySelector(".pos").className,compact:document.querySelector(".pos").getAttribute("data-compact"),matches:document.querySelector(".cart-scroll").matches(".pos[data-compact=true].accessibility-enabled .cart-scroll"),style:getComputedStyle(document.querySelector(".cart-scroll")).minHeight,list:document.querySelector(".cart-scroll").clientHeight,css:[...document.querySelectorAll("link[rel=stylesheet]")].map(l=>l.href)})'));
      await evaluate('document.querySelector(".line:last-child .quantity-value").scrollIntoView({block:"center"})');
      assert.ok(await evaluate('document.querySelector(".line:last-child .quantity-value").getBoundingClientRect().top>=0'));
      await evaluate('document.querySelector(".charge").scrollIntoView({block:"center"})');
      assert.ok(await evaluate('document.querySelector(".charge").getBoundingClientRect().bottom<=document.querySelector(".mobile-switch").getBoundingClientRect().top+2'));
      await writeFile(join(output,`text200-${width}x${height}.png`),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
    }
    await evaluate(`${pos}.prefs.size=2`);await evaluate('new Promise(resolve=>requestAnimationFrame(resolve))');
    assert.ok(await evaluate('parseFloat(getComputedStyle(document.querySelector(".quantity-value")).minHeight)>=72'),'XL touch size preserved');
    await evaluate(`${pos}.prefs.size=1`);
    // View-only fixtures exercise the same computed state and button guards; no checkout.
    await evaluate(`${pos}.form.items=[{...JSON.parse(${JSON.stringify(initial)}),price_pending:true,unit_price:null}];${pos}.form.sale_mode='cash'`);
    await evaluate('new Promise(resolve=>requestAnimationFrame(resolve))');
    assert.equal(await evaluate('document.querySelector(".charge").disabled'),true);
    assert.ok(await evaluate('document.querySelector(".line-price").textContent.includes("Asignar precio")'));
    await evaluate(`${pos}.form.sale_mode='consignment'`);await evaluate('new Promise(resolve=>requestAnimationFrame(resolve))');
    assert.equal(await evaluate('document.querySelector(".charge").textContent'),'Confirmar consignación');
    await evaluate(`${pos}.form.items=[JSON.parse(${JSON.stringify(initial)})];${pos}.form.sale_mode='cash';${pos}.form.discounts={total:[{type:'percent',value:'10'}]}`);
    await evaluate('new Promise(resolve=>requestAnimationFrame(resolve))');
    assert.ok(await evaluate('getComputedStyle(document.querySelector(".line-discount")).display!=="none"'));
    // A frozen quote sample tests visibility, not promotion calculation or authorization.
    await evaluate(`(()=>{const p=${pos};p.form.discounts={};p.draftSavedJson=JSON.stringify(p.draftSnapshot());p.draftPromotion={discount_cents:1000,benefits:[{name:'Promoción sintética de interfaz',discount_type:'amount',discount_cents:1000}]};p.draftPromotionSummary={lines:{[p.form.items[0].line_uuid]:1000},total_cents:9000};})()`);
    await evaluate('new Promise(resolve=>requestAnimationFrame(resolve))');
    assert.ok(await evaluate('getComputedStyle(document.querySelector(".promotion-chip")).display!=="none"'));
    await evaluate(`${pos}.showDialog('promotionDialog')`);await wait(`${pos}.$refs.promotionDialog.open`);
    assert.ok(await evaluate('document.querySelector(".pos-applied-promotions").textContent.includes("Promoción sintética")'));await close('promotionDialog');
    await evaluate(`${pos}.draftPromotion=null;${pos}.draftPromotionSummary=null`);
    await evaluate(`${pos}.prefs.enabled=false;${pos}.prefs.contrast=false;${pos}.prefs.text=1`);await resize(390,400);
    await evaluate(`${pos}.showDialog('promotionDialog')`);await wait(`${pos}.$refs.promotionDialog.open`);
    await evaluate('document.querySelector("#pos-promotion-code").focus()');
    assert.ok(await evaluate('document.activeElement===window.posCode'));
    await close('promotionDialog');
    await command('Network.enable');await command('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0});await delay(100);
    assert.equal(await evaluate(`${pos}.online`),false);
    await command('Network.emulateNetworkConditions',{offline:false,latency:0,downloadThroughput:-1,uploadThroughput:-1});
    await delay(100);assert.equal(await evaluate(`${pos}.online`),true);
    assert.deepEqual(errors,[]);
    await writeFile(join(output,'results.json'),JSON.stringify({matrix:results,interactions:['manual quantity and rejection','context / Escape / focus','all sheets','no stacked dialogs','original control identity','pane scroll preservation','four sale modes','pending recovery','200% text and reachable quantity / checkout','missing price guards','discount signal','frozen promotion visibility','short viewport and focused input','offline / online'],errors},null,2));
    console.log(JSON.stringify({cases:results.length,viewports:10,errors,output}));
}finally{socket?.close();chrome.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
