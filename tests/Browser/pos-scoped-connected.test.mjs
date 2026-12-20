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
const output = '/private/tmp/psr-phase5-ui'; await mkdir(output, {recursive: true});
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
    const go = async path => {await command('Page.navigate', {url: path.startsWith('http') ? path : origin + path}); await wait('document.readyState === "complete"');};
    const fill = async (selector, value) => evaluate(`(() => {const field=document.querySelector(${JSON.stringify(selector)}); if(!field) throw Error('Missing form field'); field.value=${JSON.stringify(value)}; field.dispatchEvent(new Event('input',{bubbles:true})); field.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    const app = 'window.Alpine?.$data(document.querySelector(".access-panel"))';
    const login = async identity => {await go('/login'); await wait('!!document.querySelector("input[name=email]")'); await fill('input[name=email]', identity.email); await fill('input[name=password]', identity.password); await evaluate('document.querySelector("input[name=email]").form.requestSubmit()'); await wait('location.pathname !== "/login" && document.readyState === "complete"');};
    await command('Page.enable'); await command('Runtime.enable');
    await command('Emulation.setDeviceMetricsOverride', {width: 1440, height: 1100, deviceScaleFactor: 1, mobile: false});



    const pos = '(window.Alpine?.$data(document.querySelector(".pos")))';
    const api = async (path, method='GET', body) => evaluate(`${pos}.api(${JSON.stringify(path)},${JSON.stringify(method)},${body===undefined?'undefined':JSON.stringify(body)})`);
    const enter = async who => { await login(who); await go('/cashier'); await wait(`${pos}?.draftReady===true && !${pos}.busy && !${pos}.catalogLoading`); };
    const logout = async () => { await go('/logout'); await wait('!!document.querySelector("input[name=email]")'); };
    await enter(fixture.users.brotherA);
    assert.equal(await evaluate(`${pos}.canRecord`),true);
    await evaluate(`${pos}.openOperations()`);
    assert.equal(await evaluate(`${pos}.error`),'','Opening operations failed');
    await wait(`${pos}.$refs.operationsDialog.open`);
    await evaluate(`${pos}.operationRegister=${fixture.phase5.register};${pos}.operationOpening='50.00'`);
    await evaluate(`${pos}.operationCommand('/shifts',{uuid:crypto.randomUUID(),register_id:Number(${pos}.operationRegister),opening_cents:5000})`);
    await wait(`!!${pos}.operationsState?.shift`);
    const shift=(await api('/operations')).data.shift;
    assert.equal(shift.owner_id,fixture.phase5.cashier);
    for(const [width,height,name] of [[1440,1000,'escritorio'],[768,1024,'ipad'],[390,1000,'movil']]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(200);
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Horizontal overflow '+name);
      await writeFile(join(output,'caja-'+name+'.png'),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
    }
    await evaluate(`${pos}.closeDialog('operationsDialog')`);
    const d=(await api('/drafts','POST',{uuid:crypto.randomUUID(),location_id:fixture.phase5.matriz})).data;
    const saved=(await api('/drafts/'+d.uuid,'PUT',{request_id:crypto.randomUUID(),revision:d.revision,date:'2026-12-19',location_id:fixture.phase5.matriz,client_name:'Cliente sintético',discounts:{total:{type:'percent',value:'21'}},items:[{line_uuid:crypto.randomUUID(),product_id:fixture.phase5.product,price_tier:'unit',captured_name:'Artículo sintético',quantity:'1',unit_price:'100.00',reference_price:'100.00',price_state:'registered'}]})).data;
    assert.equal(saved.can_confirm,false);assert.equal(saved.required_authorizations[0].permission,'sales.discounts.authorize');
    const auth=(await api('/drafts/'+d.uuid+'/authorizations','POST',{uuid:crypto.randomUUID(),permission:'sales.discounts.authorize',reason:'Descuento sintético por revisar'})).data;
    const self=await evaluate(`fetch('/inventory/operations/cashier/authorizations/${auth.id}',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify({decision:'approve',reason:'Intento propio ficticio'})}).then(r=>r.status)`);
    assert.equal(self,403);
    await logout();await enter(fixture.users.brotherB);
    const pendingApprovals=(await api('/authorizations')).data.requests;assert.ok(pendingApprovals.some(r=>r.id===auth.id));
    await api('/authorizations/'+auth.id,'POST',{decision:'approve',reason:'Revisión independiente ficticia'});
    await logout();await enter(fixture.users.brotherA);
    const current=(await api('/drafts/'+d.uuid)).data;assert.equal(current.can_confirm,true);
    const payment={revision:current.revision,date:'2026-12-19',cash_received_cents:10000,expected_total_cents:7900,physical_stock_confirmed:true};
    const paid=(await api('/drafts/'+d.uuid+'/confirm','POST',payment)).data;
    const repeat=(await api('/drafts/'+d.uuid+'/confirm','POST',payment)).data;
    assert.equal(paid.receipt.discount_authorized_by,fixture.phase5.reviewer);assert.equal(paid.receipt.folio,repeat.receipt.folio);assert.equal(paid.receipt.change_cents,2100);
    const cut=(await api('/shifts/'+shift.id+'/close','POST',{counted_cents:12900})).data;
    assert.equal(cut.expected_cents,12900);assert.equal(cut.difference_cents,0);
    const exported=await evaluate(`fetch('/inventory/operations/cashier/shifts/export?location_id=${fixture.phase5.matriz}',{headers:{Accept:'application/json'}}).then(r=>r.status)`);assert.equal(exported,403);
    results.push({actual_login_and_csrf:true,scoped_two_role_cashier:true,open_shift_from_pos:true,independent_approval:true,self_approval_denied:true,same_payment_retried_without_duplicate:true,change_cents:2100,cut_expected_cents:12900,unauthorized_export_denied:true,responsive_widths:[1440,768,390]});
    assert.equal(errors.length,0,JSON.stringify(errors));
    await writeFile(join(output,'resultado.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();chrome.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
