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
const output = '/private/tmp/psr-pos-cart-selection'; await mkdir(output, {recursive: true});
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
    await enter(fixture.admin);
    await wait(`${pos}.accountsEnabled && !${pos}.accountLoading && !${pos}.accountCreating && !${pos}.locked`);
    await evaluate(`${pos}.newAccount()`);
    await evaluate(`${pos}.changeLocation(${fixture.phase5.matriz})`);
    const products = [];
    for (const [query,id] of [['sintético',fixture.phase5.product],['HYBRID-TEST',fixture.hybrid.product]]) {
        const response = await api('/context?'+new URLSearchParams({q:query,location_id:fixture.phase5.matriz,client_type_id:await evaluate(`${pos}.form.client_type_id`)}));
        const product = response.data.products.data.find(product=>product.id===id);
        assert.ok(product, 'Missing synthetic product'); products.push(product);
        await evaluate(`${pos}.add(${JSON.stringify(product)})`);
        if (await evaluate(`!!${pos}.priceDraft`)) {
            await evaluate(`${pos}.priceInput='100.00';${pos}.confirmPrice(false)`);
            await wait(`!${pos}.priceDraft`);
        }
        assert.equal(await evaluate(`${pos}.form.items.length`), products.length, await evaluate(`${pos}.error`));
    }
    await wait(`${pos}.form.items.length===2 && !${pos}.locked`);
    const uuids = await evaluate(`${pos}.form.items.map(line=>line.line_uuid)`);
    const account = await evaluate(`${pos}.activeAccountUuid`);
    const tap = async (selector, mobile=false) => {
        const point=await evaluate(`(() => {const element=document.querySelector(${JSON.stringify(selector)});element.scrollIntoView({block:'nearest'});const box=element.getBoundingClientRect();return {x:box.x+box.width/2,y:box.y+box.height/2};})()`);
        if(mobile){await command('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[point]});await command('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});}
        else {await command('Input.dispatchMouseEvent',{type:'mousePressed',button:'left',clickCount:1,...point});await command('Input.dispatchMouseEvent',{type:'mouseReleased',button:'left',clickCount:1,...point});}
    };
    const selector = index => `[data-line-uuid="${uuids[index]}"] .line-select`;
    for (const [width,height,mobile] of [[1440,1100,false],[390,844,true],[320,568,true]]) {
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile});
        await command('Emulation.setTouchEmulationEnabled',{enabled:mobile});
        await evaluate(`${pos}.switchPosPane('cart')`);
        await delay(200);
        await tap(selector(0),mobile);
        await wait(`document.activeElement?.dataset.cartQuantity===${JSON.stringify(uuids[0])}`);
        assert.equal(await evaluate('document.activeElement.selectionStart'),0);
        await command('Input.insertText',{text:'1'});
        await command('Input.insertText',{text:'2'});
        await wait(`${pos}.form.items[0].count===12`);
        await tap(selector(1),mobile);
        await command('Input.insertText',{text:'3'});
        await wait(`${pos}.form.items[1].count===3`);
        assert.deepEqual(await evaluate(`${pos}.form.items.map(line=>line.count)`),[12,3]);
        assert.equal(await evaluate('document.querySelectorAll(".selected-cart-line").length'),1);
        assert.equal(await evaluate('document.querySelectorAll(".cart-lines input[type=checkbox]").length'),0);
        assert.equal(await evaluate('document.documentElement.scrollWidth<=innerWidth'),true);
        assert.equal(await evaluate('(() => {const root=document.querySelector(".summary");return root.scrollWidth<=root.clientWidth;})()'),true);
        await evaluate('document.activeElement.blur()');
        await writeFile(join(output,`selection-${width}.png`),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
        results.push(`${width}px: tap selects one row, native typing replaces quantity, other row preserved, no checkbox or overflow`);
    }
    await evaluate(`${pos}.flushDraft(true)`);
    const saved=await api('/accounts/'+account);
    const serverItems=saved.data.draft?.items || saved.data.items;
    assert.ok(serverItems,'Server did not return saved draft');
    assert.deepEqual(serverItems.map(line=>Number(line.quantity)),[12,3]);
    await go('/cashier');
    await wait(`${pos}?.draftReady && !${pos}.busy && !${pos}.accountLoading`);
    await evaluate(`${pos}.selectAccount(${JSON.stringify(account)})`);
    assert.deepEqual(await evaluate(`${pos}.form.items.map(line=>line.count)`),[12,3]);
    assert.equal(await evaluate(`${pos}.selectedCartLineUuid`),null);
    results.push('saved quantities confirmed by server and restored after reload; visual selection is not persisted');
    assert.deepEqual(errors,[]);
    await writeFile(join(output,'results.json'),JSON.stringify({passed:true,checks:results},null,2));
    console.log(JSON.stringify({passed:true,checks:results,screenshots:output},null,2));
} catch(error) {console.error(error.message); if(errors.length)console.error(JSON.stringify(errors));process.exitCode=1;}
finally {socket?.close();chrome.kill('SIGTERM');await delay(100);await rm(profile,{recursive:true,force:true});}
