import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run the isolated POS fixture, then seed-public-request-workspace.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve('docs/implementacion/M01-solicitudes-ux/evidencia');
const profile = await mkdtemp(join(tmpdir(), 'psr-pos-improvements-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn(process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
    '--headless', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--password-store=basic', '--use-mock-keychain', '--allow-file-access-from-files', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank',
], { stdio: 'ignore' });
let socket;
const results = [];
try {
    let port;
    for (let i = 0; i < 100; i++) {
        try { port = (await readFile(join(profile, 'DevToolsActivePort'), 'utf8')).split('\n')[0]; break; }
        catch { if (browser.exitCode !== null) throw Error('Chrome terminó antes de iniciar'); await delay(100); }
    }
    assert.ok(port, 'Chrome no inició');
    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket = new WebSocket(targets.find(t => t.type === 'page').webSocketDebuggerUrl);
    await new Promise((ok, fail) => { socket.addEventListener('open', ok, { once: true }); socket.addEventListener('error', fail, { once: true }); });
    let serial = 0;
    const pending = new Map();
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data), request = pending.get(message.id);
        if (!request) return;
        clearTimeout(request.timer); pending.delete(message.id);
        message.error ? request.fail(Error(message.error.message)) : request.ok(message.result);
    });
    const command = (method, params = {}) => new Promise((ok, fail) => {
        const id = ++serial, timer = setTimeout(() => { pending.delete(id); fail(Error(method + ' timeout')); }, 20000);
        pending.set(id, { ok, fail, timer }); socket.send(JSON.stringify({ id, method, params }));
    });
    const evaluate = async expression => {
        const result = await command('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
        assert.ok(!result.exceptionDetails, JSON.stringify(result.exceptionDetails));
        return result.result.value;
    };
    await command('Page.enable');
    const root='http://127.0.0.1:8797';
    const wait=async expr=>{for(let i=0;i<100;i++){if(await evaluate(expr))return;await delay(100);}throw Error('No se cumplió: '+expr);};
    const shot=async name=>{const r=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(r.data,'base64'));};
    const errors=[];
    socket.addEventListener('message',event=>{const m=JSON.parse(event.data);if(m.method==='Runtime.exceptionThrown')errors.push(m.params.exceptionDetails.text);});
    await command('Runtime.enable');
    await command('Page.navigate',{url:root+'/cashier/solicitudes'});
    await wait(`document.querySelector('.request-workspace')&&window.Alpine&&Alpine.$data(document.querySelector('.request-workspace')).inbox`);
    const state=`Alpine.$data(document.querySelector('.request-workspace'))`;
    const value=expr=>evaluate('(function(){with('+state+'){return ('+expr+');}})()');
    const api=async(path,method='GET',body)=>evaluate(`${state}.api(${JSON.stringify(path)},${JSON.stringify(method)},${JSON.stringify(body)})`);
    const before=await evaluate(`fetch('/__fixture/evidence').then(r=>r.json())`);
    assert.equal(await value('inbox.requests.total'),2);
    assert.ok(await value("inbox.requests.data.some(r=>r.customer_name==='María González')"));
    await evaluate(`${state}.filters.q='nadie';${state}.load(1)`);await wait(`${state}.inbox.requests.total===0&&!${state}.busy`);
    assert.ok(await evaluate(`document.body.textContent.includes('No hay solicitudes en esta bandeja')`));
    await evaluate(`${state}.clearFilters()`);await wait(`${state}.inbox.requests.total===3&&!${state}.busy`);
    await evaluate(`${state}.filters.q='Jose';${state}.load(1)`);await wait(`${state}.inbox.requests.total===1&&!${state}.busy`);
    assert.equal(await value('inbox.requests.data[0].customer_name'),'José Muñoz');
    await evaluate(`${state}.clearFilters()`);await wait(`${state}.inbox.requests.total===3&&!${state}.busy`);
    for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' bandeja sin desbordamiento');await shot(name+'-bandeja');
      await evaluate(`location.hash='solicitud-1'`);await wait(`${state}.detail?.id===1&&!${state}.busy`);
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' detalle sin desbordamiento');
      assert.ok(await evaluate(`(()=>{const b=document.querySelector('.rq-primary-actions button.pc-primary'),r=b.getBoundingClientRect();b.focus();return document.activeElement===b&&r.height>=44&&r.bottom<=innerHeight&&r.top>=0;})()`),name+' acción primaria visible, táctil y enfocable');await shot(name+'-detalle');
      assert.ok(await value(`detail.items[0].subtotal==='20.00'&&detail.items[1].subtotal===null`));
      assert.ok(await value(`checks.regulatory===false`));
      await evaluate(`${state}.toggleAccessibility()`);await shot(name+'-accesible');
      assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' accesible sin desbordamiento');
      await evaluate(`${state}.toggleAccessibility();location.hash=${state}.listHash()`);await wait(`!${state}.detail&&!${state}.busy`);
      results.push({viewport:name,width,height,no_overflow:true,inbox:true,detail:true,accessible:true});
    }
    await evaluate(`location.hash='solicitud-1'`);await wait(`${state}.detail?.id===1&&!${state}.busy`);
    await evaluate(`${state}.review(${state}.primaryActions()[0])`);await wait(`${state}.detail.status==='under_review'&&!${state}.busy`);
    assert.ok(await value(`blockReason(primaryActions().find(a=>a.status==='confirmed')).includes('Confirma')`));
    // A competing assignment increments the revision; stale UI cannot confirm it.
    await api('/public-requests/1/assign','POST',{revision:1,user_id:1});
    await evaluate(`${state}.checks.regulatory=true;${state}.review(${state}.primaryActions().find(a=>a.status==='confirmed'))`);
    await wait(`!${state}.busy&&!!${state}.error`);
    assert.ok(await value(`error.includes('actualizó')`));assert.ok(await value('checks.regulatory'));
    await evaluate(`${state}.reload()`);await wait(`!${state}.busy&&${state}.detail.revision===2`);
    assert.equal(await value('checks.regulatory'),false);
    // Searchable employees, permission-filtered names/roles, initial assignment vs reassignment.
    await evaluate(`${state}.employeeQuery='Responsable';${state}.searchEmployees()`);await wait(`!${state}.employeeLoading&&${state}.employees.length===1`);
    assert.equal(await value('employees[0].name'),'Responsable de prueba');
    await evaluate(`${state}.employeeId=2;${state}.assignmentReason='Cambio de turno de prueba';${state}.assign()`);await wait(`!${state}.busy&&${state}.detail.assigned_to===2`);
    assert.ok(await value(`primaryActions().every(a=>!!a.reason)`));
    await evaluate(`${state}.employeeId=1;${state}.assignmentReason='Retomar atención de prueba';${state}.assign()`);await wait(`!${state}.busy&&${state}.detail.assigned_to===1`);
    await evaluate(`${state}.checks.regulatory=true;${state}.review(${state}.primaryActions().find(a=>a.status==='confirmed'))`);await wait(`!${state}.busy&&${state}.detail.status==='confirmed'`);
    assert.equal(await value('detail.checklist[0].state'),'completed');
    await evaluate(`(async()=>{await ${state}.api('/public-requests/1/prepare','POST',{location_id:1});await ${state}.reload();})()`);await wait(`!${state}.busy&&${state}.detail.draft_id>0`);
    assert.equal(await value('detail.status'),'preparing');
    await evaluate(`${state}.review(${state}.primaryActions().find(a=>a.status==='ready'))`);await wait(`!${state}.busy&&${state}.detail.status==='ready'`);
    assert.ok(await value(`primaryActions().find(a=>a.status==='authorized_delivery').reason.includes('tarifa')`));
    await evaluate(`${state}.delivery={latitude:19.24,longitude:-103.72,distance_km:'',fee_override:'',reason:'Coordenadas ficticias verificadas en prueba'};${state}.saveDelivery()`);await wait(`!${state}.busy&&${state}.detail.delivery_quote.status==='quoted'`);
    assert.equal(await value('detail.delivery_quote.authorized'),false);
    await evaluate(`${state}.checks={regulatory:true,transport:true,products:true,destination:true};${state}.review(${state}.primaryActions().find(a=>a.status==='authorized_delivery'))`);await wait(`!${state}.busy&&${state}.detail.status==='authorized_delivery'`);
    assert.equal(await value('detail.delivery_quote.authorized'),true);
    const rejected=await evaluate(`fetch('/inventory/operations/cashier/public-requests/1/review',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('.request-workspace').dataset.workflowCsrf},body:JSON.stringify({revision:${state}.detail.revision,status:'completed'})}).then(r=>r.status)`);assert.equal(rejected,422,'Completar requiere confirmar la venta en POS');await shot('solicitud-entrega-autorizada');
    const after=await evaluate(`fetch('/__fixture/evidence').then(r=>r.json())`);assert.equal(after.sales,before.sales);assert.equal(after.movements,before.movements);
    results.push({scenario:'Búsqueda en español, conflicto de revisión, asignación, checklist, tarifa, preparación suspendida y cierre sin venta ni movimientos',before,after});
    assert.deepEqual(errors,[],'Sin excepciones JavaScript');
    await writeFile(join(output,'resultados.json'),JSON.stringify({browser:'Chrome HTTP real, sesión/CSRF y SQLite aislado',results,errors},null,2));
    console.log(JSON.stringify({status:'passed',viewports:4,screenshots:13,output}));
} finally {socket?.close();browser.kill();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
