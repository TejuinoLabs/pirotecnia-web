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
const output = '/private/tmp/psr-access-phase3-ui'; await mkdir(output, {recursive: true});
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

    await login(fixture.admin); await go('/workspace');
    await wait("!!document.querySelector('#access-context')");
    assert.equal(await evaluate("document.querySelector('#access-context').value"),'global');
    await evaluate("document.querySelector('#access-context').value='personal';document.querySelector('#access-context').form.requestSubmit()");
    await wait("document.querySelector('meta[name=access-context]')?.content==='personal'");
    assert.equal(await evaluate("fetch('/settings',{headers:{Accept:'application/json'}}).then(r=>r.status)"),403);
    assert.equal(await evaluate("document.querySelectorAll('[data-nav-link][href*=settings]').length"),0);
    await evaluate("document.querySelector('#access-context').value='global';document.querySelector('#access-context').form.requestSubmit()");
    await wait("document.querySelector('meta[name=access-context]')?.content==='global'");
    assert.equal(await evaluate("fetch('/settings',{headers:{Accept:'application/json'}}).then(r=>r.status)"),200);
    const csrf=await evaluate("document.querySelector('meta[name=csrf-token]').content");
    const grant=async(role)=>evaluate(`fetch('/inventory/operations/authorization/users/${fixture.users.brotherA.id}/assignments',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':${JSON.stringify(csrf)}},body:JSON.stringify({kind:'role',role_id:${role},scope_type:'global',reason:'Piloto de navegación ficticio',request_id:crypto.randomUUID()})}).then(async r=>({status:r.status,body:await r.json()}))`);
    const roles=await evaluate("fetch('/inventory/operations/authorization',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(j=>j.data.roles)");
    const warehouse=roles.find(r=>r.canonical_key==='warehouse_manager');
    const technician=roles.find(r=>r.canonical_key==='technician');
    const assignment=await grant(warehouse.id);assert.equal(assignment.status,200);
    assert.equal((await grant(technician.id)).status,200);
    assert.equal(await evaluate(`fetch('/inventory/operations/authorization/users/${fixture.users.brotherA.id}/activate-scoped',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':${JSON.stringify(csrf)}},body:JSON.stringify({reason:'Activación ficticia para navegación'})}).then(r=>r.status)`),200);
    await go('/logout');await login(fixture.users.brotherA);await go('/workspace');
    await wait("document.querySelector('meta[name=access-user]')?.content === "+JSON.stringify(String(fixture.users.brotherA.id)));
    const before=await evaluate("fetch('/workspace/access',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(j=>j.data)");
    assert.ok(before.modules.some(m=>m.id==='inventory'));
    assert.ok(before.modules.some(m=>m.id==='assigned'));
    for(const [name,width,height]of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await delay(100);
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+2'),'Overflow '+name);
      await writeFile(join(output,'contexto-'+name+'.png'),Buffer.from((await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false})).data,'base64'));
    }
    results.push({real_login:true,context_switch_without_second_password:true,personal_direct_route_denied:true,return_to_operation:true,multirole_union:true,responsive:true});
    // Independent real session for the administrator; the operator stays signed in.
    const cookies=new Map();
    const rootFetch=async(path,options={})=>{
      const response=await fetch(origin+path,{...options,redirect:'manual',headers:{...(options.headers||{}),Cookie:[...cookies].map(([key,value])=>key+'='+value).join('; ')}});
      for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],split=pair.indexOf('=');cookies.set(pair.slice(0,split),pair.slice(split+1));}
      return response;
    };
    const loginHtml=await(await rootFetch('/login')).text();
    const loginToken=loginHtml.match(/name="_token" value="([^"]+)"/)[1];
    assert.equal((await rootFetch('/login',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({_token:loginToken,email:fixture.admin.email,password:fixture.admin.password})})).status,302);
    const rootHtml=await(await rootFetch('/workspace')).text();
    const rootCsrf=rootHtml.match(/name="csrf-token" content="([^"]+)"/)[1];
    const revoked=await rootFetch('/inventory/operations/authorization/users/'+fixture.users.brotherA.id+'/assignments/role/'+assignment.body.data.id,{method:'DELETE',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':rootCsrf},body:JSON.stringify({reason:'Revocación ficticia de aceptación fase tres'})});
    assert.equal(revoked.status,200);
    await evaluate("window.dispatchEvent(new Event('access:revalidate'))");
    await wait("document.querySelector('meta[name=access-revision]')?.content!=="+JSON.stringify(before.revision));
    const after=await evaluate("fetch('/workspace/access',{headers:{Accept:'application/json'}}).then(r=>r.json()).then(j=>j.data)");
    assert.ok(!after.modules.some(m=>m.id==='inventory'));
    assert.ok(after.modules.some(m=>m.id==='assigned'));
    assert.equal(await evaluate("fetch('/inventory/operations/inventory',{headers:{Accept:'application/json'}}).then(r=>r.status)"),403);
    results.push({role_revocation_refreshes_menu:true,direct_inventory_denied:true,second_role_kept:true});
    assert.equal(errors.length,0,JSON.stringify(errors));
    await writeFile(join(output,'navegacion.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();chrome.kill('SIGTERM');await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
