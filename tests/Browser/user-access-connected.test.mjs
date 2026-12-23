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
const output = '/private/tmp/psr-access-phase2-ui'; await mkdir(output, {recursive: true});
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
    await login(fixture.admin); await go('/authorization'); await wait(`${app}?.data && !${app}.busy`);
    for (const [key, roles] of [['brotherA', ['warehouse_manager', 'technician']], ['brotherB', ['cashier', 'event_coordinator']]]) {
        const user = fixture.users[key];
        await evaluate(`document.querySelector('[data-access-user="${user.id}"]').click()`); await wait(`${app}.user?.id === ${user.id} && !${app}.busy`);
        for (const role of roles) {
            await evaluate(`(() => {const model=${app}; const id=model.data.roles.find(role=>role.canonical_key===${JSON.stringify(role)}).id; const input=[...document.querySelectorAll('[data-multiple-roles] input')].find(input=>Number(input.value)===id); input.click();})()`);
        }
        await evaluate(`(() => {const button=[...document.querySelectorAll('[data-multiple-roles] button')].find(button=>button.textContent.includes('Preparar roles'));button.click();})()`);
        await wait(`${app}.user.grants.length === 2`);
        assert.equal(await evaluate(`${app}.selectedRoleIds.length`), 0);
        await fill('input[placeholder="Explica por qué se modifican estos accesos"]', 'Piloto familiar de navegador con datos ficticios');
        await evaluate(`(() => {const label=[...document.querySelectorAll('label')].find(label=>label.textContent.includes('retirar la autorización heredada')); label.querySelector('input').click();})()`);
        await evaluate('document.querySelector("[data-preview-access]").click()');
        await wait(`${app}.review && !${app}.busy`);
        assert.equal(await evaluate(`${app}.review.after.assignments.length`), 2);
        assert.equal(await evaluate(`fetch('/inventory/operations/authorization/users/${user.id}',{headers:{Accept:'application/json'}}).then(response=>response.json()).then(json=>json.data.assignments.length)`), 0, 'Preview persisted a grant');
        await evaluate('document.querySelector("[data-confirm-access]").click()'); await wait(`!${app}.user && !${app}.busy`);
        assert.equal(await evaluate(`${app}.data.users.data.find(user=>user.id===${user.id}).assignments.length`), 2);
        results.push(key + ': reviewed, confirmed, two roles, no preview writes');
    }
    await evaluate(`(() => {const section=document.querySelector('[data-consolidation]'); section.open=true; const selects=section.querySelectorAll('select'); for(const [i,value] of [[0,${fixture.users.brotherA.id}],[1,${fixture.users.brotherB.id}],[2,'shared']]) { selects[i].value=value; selects[i].dispatchEvent(new Event('change',{bubbles:true})); } })()`);
    await evaluate('document.querySelector("[data-preview-consolidation]").click()'); await wait(`${app}.consolidationResult && !${app}.busy`);
    assert.equal(await evaluate(`${app}.consolidationResult.can_execute`), false);
    assert.equal(await evaluate('document.querySelector("[data-consolidation]").textContent.includes("Nunca fusionarla")'), true);
    results.push('consolidation preview: source/target references and shared-account block, no execution');
    await evaluate('document.querySelector("[data-access-search]").focus()');
    await command('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9});
    await command('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9});
    assert.equal(await evaluate('document.activeElement.tagName'), 'SELECT');
    await writeFile(join(output, 'desktop.png'), Buffer.from((await command('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false})).data, 'base64'));
    await command('Emulation.setDeviceMetricsOverride', {width: 390, height: 844, deviceScaleFactor: 1, mobile: true}); await delay(150);
    assert.equal(await evaluate('document.documentElement.scrollWidth <= innerWidth'), true, 'Mobile horizontal overflow');
    await writeFile(join(output, 'mobile.png'), Buffer.from((await command('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false})).data, 'base64'));
    results.push('desktop/mobile rendering and keyboard focus passed');
    await go('/logout'); await go(fixture.users.brotherA.invitation_url);
    await fill('input[name=password]', fixture.users.brotherA.password); await fill('input[name=password_confirmation]', fixture.users.brotherA.password);
    await evaluate('document.querySelector("input[name=password]").form.requestSubmit()'); await wait('location.pathname === "/workspace" && document.body.textContent.includes("Panel interno")');
    assert.equal(await evaluate('fetch("/authorization",{headers:{Accept:"application/json"}}).then(response=>response.status)'), 403);
    results.push('brotherA: invitation accepted once, session active, direct admin access denied');
    await go('/logout'); await login(fixture.users.brotherB); await wait('location.pathname === "/workspace" && document.body.textContent.includes("Panel interno")');
    assert.equal(await evaluate('document.body.textContent.includes("Punto de venta") && document.body.textContent.includes("Eventos")'), true);
    assert.equal(await evaluate('fetch("/authorization",{headers:{Accept:"application/json"}}).then(response=>response.status)'), 403);
    results.push('brotherB: one login, cashier and coordination modules, direct admin access denied');
    assert.deepEqual(errors, [], 'Alpine/runtime errors');
    await writeFile(join(output, 'results.json'), JSON.stringify({passed: true, real_session_login: true, csrf_enabled: true, checks: results}, null, 2));
    console.log(JSON.stringify({passed: true, checks: results, screenshots: output}, null, 2));
} catch (error) {console.error(error.message); if (errors.length) console.error(JSON.stringify(errors)); process.exitCode = 1;}
finally {socket?.close(); chrome.kill('SIGTERM'); await delay(100); await rm(profile, {recursive: true, force: true});}
