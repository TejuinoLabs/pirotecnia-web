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
const output = '/private/tmp/psr-hybrid-completion-ui'; await mkdir(output, {recursive: true});
const profile = await mkdtemp(join(tmpdir(), 'psr-access-browser-'));
const chrome = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--password-store=basic', '--use-mock-keychain', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], {stdio: 'ignore'});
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
    const wait = async expression => {for (let i = 0; i < 150; i++) {if (await evaluate(expression)) return; await delay(80);} throw Error('Browser state timed out: ' + (await evaluate('document.querySelector(".access-alert")?.textContent || document.querySelector("h1")?.textContent')));};
    const go = async path => {await command('Page.navigate', {url: path.startsWith('http') ? path : origin + path}); await wait(`location.pathname===${JSON.stringify(path==='/logout'?'/login':new URL(path,origin).pathname)} && document.readyState === 'complete'`);};
    const fill = async (selector, value) => evaluate(`(() => {const field=document.querySelector(${JSON.stringify(selector)}); if(!field) throw Error('Missing form field'); field.value=${JSON.stringify(value)}; field.dispatchEvent(new Event('input',{bubbles:true})); field.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    const app = 'window.Alpine?.$data(document.querySelector(".access-panel"))';
    const login = async identity => {await go('/login'); await wait('!!document.querySelector("input[name=email]")'); await fill('input[name=email]', identity.email); await fill('input[name=password]', identity.password); await evaluate('document.querySelector("input[name=email]").form.requestSubmit()'); await wait('location.pathname !== "/login" && document.readyState === "complete"');};
    await command('Page.enable');await command('Page.bringToFront');await command('Emulation.setFocusEmulationEnabled',{enabled:true}); await command('Runtime.enable');
    await command('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1100, deviceScaleFactor: 1, mobile: false});



    const pos = '(window.Alpine?.$data(document.querySelector(".pos")))';
    const api = async (path, method='GET', body) => evaluate(`${pos}.api(${JSON.stringify(path)},${JSON.stringify(method)},${body===undefined?'undefined':JSON.stringify(body)})`);
    const enter = async who => { await login(who); await go('/cashier'); await wait(`${pos}?.draftReady===true && !${pos}.busy && !${pos}.catalogLoading`); };
    const logout = async () => { await go('/logout'); await wait('!!document.querySelector("input[name=email]")'); };
    await enter(fixture.users.brotherA);
    await evaluate(`${pos}.changeLocation(${fixture.phase5.matriz})`);
    await evaluate(`${pos}.chooseCustomer(${fixture.hybrid.client})`);
    await evaluate(`${pos}.refreshConsignments()`);
    await wait(`${pos}.consignmentRows.length===1`);
    const catalog=(await api('/context?q=HYBRID-TEST&location_id='+fixture.phase5.matriz)).data.products.data;
    const product=catalog.find(p=>p.id===fixture.hybrid.product);
    assert.ok(product,'Synthetic catalog product must be present');
    await evaluate(`${pos}.add(${JSON.stringify(product)})`);
    assert.equal(await evaluate(`${pos}.form.items.length`),1,await evaluate(`${pos}.error`));
    await evaluate(`${pos}.openConsignment()`);
    await wait(`${pos}.$refs.consignmentDialog.open`);
    await evaluate(`${pos}.setConsignmentIntent(true)`);
    assert.equal(await evaluate(`${pos}.consignmentMode`),true,await evaluate(`${pos}.error`));
    await evaluate(`${pos}.openConsignment()`);
    for(const [width,height,name] of [[1440,1000,'escritorio'],[768,1024,'ipad'],[390,1000,'movil']]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(200);
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Horizontal overflow '+name);
      await writeFile(join(output,'consignacion-'+name+'.png'),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
    }
    const originalClient=await evaluate(`${pos}.form.customer_id`);
    await evaluate(`${pos}.deliverConsignment()`);
    assert.equal(await evaluate(`${pos}.error`),'','Delivery must succeed');
    assert.equal(await evaluate(`${pos}.form.items.length`),0);
    assert.equal(await evaluate(`${pos}.form.customer_id`),originalClient);
    assert.equal(await evaluate(`${pos}.form.sale_mode`),'cash');
    const account=(await api('/consignment-accounts/'+fixture.hybrid.season)).data;
    assert.equal(account.summary.delivered_cents,10000);
    assert.equal(account.summary.paid_cents,0);
    await api('/shifts','POST',{uuid:crypto.randomUUID(),register_id:fixture.phase5.register,opening_cents:0});
    const payment=(await api('/consignment-accounts/'+fixture.hybrid.season+'/payment','POST',{request_id:crypto.randomUUID(),date:new Date().toLocaleDateString('en-CA'),amount:'100.00',method:'cash'})).data;
    await logout();await enter(fixture.users.brotherB);
    await api('/consignment-accounts/'+fixture.hybrid.season+'/approve','POST',{request_id:crypto.randomUUID(),date:new Date().toLocaleDateString('en-CA'),operation_id:payment.operation_id,reason:'Aceptación sintética independiente'});
    await logout();await enter(fixture.users.brotherA);
    const line=(await api('/consignment-accounts/'+fixture.hybrid.season)).data.goods[0];
    const cut=(await api('/consignment-accounts/'+fixture.hybrid.season+'/final_cut','POST',{request_id:crypto.randomUUID(),date:new Date().toLocaleDateString('en-CA'),items:[{line_id:line.id,sold:'1',kept:'0'}]})).data;
    assert.equal(cut.account.summary.state,'settled');
    await logout();await enter(fixture.users.brotherB);
    await go('/commercial/consignments');
    await wait("!!window.Alpine?.$data(document.querySelector('[data-consignment-admin]'))?.rows?.length");
    assert.ok((await evaluate('document.body.innerText')).includes('Puesto híbrido sintético'));
    const admin='window.Alpine.$data(document.querySelector("[data-consignment-admin]"))';
    await evaluate(`${admin}.detail(${fixture.hybrid.season})`);
    await wait(`${admin}.consignment?.summary.state==='settled' && !${admin}.busy`);
    // A closed account must expose the reason required by the server, not a hidden form.
    const reasonSelector='input[x-model="consignmentReason"]';
    assert.equal(await evaluate(`getComputedStyle(document.querySelector(${JSON.stringify(reasonSelector)}).closest('label')).display!=='none'`),true);
    await fill(reasonSelector,'Reapertura sintética revisada por otra identidad');
    await evaluate(`[...document.querySelectorAll('button')].find(button=>button.textContent.trim()==='Reabrir con autorización y motivo').click()`);
    await wait(`${admin}.consignment?.summary.state==='open' && !${admin}.busy`);
    assert.equal(await evaluate(`${admin}.error`),'');
    assert.equal(await evaluate(`${admin}.totals.active`),1,'The dashboard refreshes after reopening');
    assert.equal(await evaluate(`${admin}.consignment.summary.balance_cents`),0);
    for(const [width,height] of [[390,844],[768,1024],[1366,768]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'));
      await writeFile(join(output,'reapertura-'+width+'.png'),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
    }
    results.push({settled_account_reopened_in_ui:true,reason_visible_when_settled:true,independent_identity:true,balance_preserved:true});
    results.push({real_session_and_csrf:true,customer_context:true,existing_cart_delivery:true,durable_consignment_intent:true,ordinary_sale_preserves_customer:true,admin_listing:true,widths:[1440,768,390]});
    assert.equal(errors.length,0,JSON.stringify(errors));
    await writeFile(join(output,'resultado.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();chrome.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
