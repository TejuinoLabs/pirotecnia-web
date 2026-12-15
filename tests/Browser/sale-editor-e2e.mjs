import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

// Run the isolated POS fixture, then seed-public-request-workspace.php.
// Actual Blade/Alpine shell, isolated SQLite fixture and diagnostic media, no business server.
const output = resolve(process.env.SALE_EDITOR_EVIDENCE || 'docs/implementacion/M01-edicion-ventas/evidencia');
const profile = await mkdtemp(join(tmpdir(), 'psr-pos-improvements-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn(process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
    '--headless', '--disable-background-networking', '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--password-store=basic', '--use-mock-keychain', '--allow-file-access-from-files', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank',
], { stdio: 'ignore' });
let socket;
const results = [];
try {
    let port;
    for (let i = 0; i < 300; i++) {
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
    await command('Runtime.enable');
    await command('Page.navigate',{url:root+'/panel/sales/1/edit'});
    const model=`Alpine.$data(document.querySelector('.sale-editor'))`;
    await wait(`document.querySelector('.sale-editor')&&window.Alpine&&${model}.data`);
    const assertSelected = async () => {
        await delay(150);
        const rows = await evaluate(`Array.from(document.querySelectorAll('.sale-editor tbody tr')).map((row,index)=>{const line=${model}.form.items[index];const selects=row.querySelectorAll('select');return {product:selects[0]?.value,presentation:selects[1]?.value,expectedProduct:String(line.product_id),expectedPresentation:String(line.presentation_id??''),label:selects[0]?.selectedOptions[0]?.textContent};})`);
        assert.ok(rows.length>0);
        for(const row of rows){assert.equal(row.product,row.expectedProduct);assert.equal(row.presentation,row.expectedPresentation);assert.notEqual(row.label,'Selecciona un producto');}
        assert.equal(await evaluate(`${model}.dirty()`),false);
    };
    await assertSelected();
    await command('Page.reload');
    await wait(`document.querySelector('.sale-editor')&&window.Alpine&&${model}.data`);
    await assertSelected();
    await evaluate(`${model}.form.client_name='José Cliente Editado';${model}.form.client_phone='3125557890';${model}.form.client_address='Dirección de entrega sintética, Colima';${model}.form.client_permit='Permiso de prueba';const l=${model}.form.items[0];l.product_id='2';${model}.chooseProduct(l);l.quantity='3';l.unit_price='12.50';${model}.form.reason='Ajuste de pedido antes de enviar'`);
    for(const [name,width,height] of [['escritorio',1280,800],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['telefono',390,844]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await delay(200);assert.ok(await evaluate('document.documentElement.scrollWidth<=innerWidth+1'),name+' sin overflow');await evaluate('document.fonts.ready.then(()=>true)');await shot(name+'-editar-venta');results.push({viewport:name,width,height,no_overflow:true});
    }
    assert.equal(await evaluate(`${model}.total().toString()`),'3750');
    await evaluate(`${model}.save()`);await wait(`!${model}.busy&&${model}.data.sale.edit_revision===1`);
    assert.equal(await evaluate(`Number(${model}.data.sale.total)`),37.5);assert.equal(await evaluate(`${model}.data.sale.client_name`),'José Cliente Editado');assert.equal(await evaluate(`${model}.data.items.length`),1);assert.equal(await evaluate(`${model}.data.items[0].product_id`),2);assert.equal(await evaluate(`${model}.dirty()`),false);
    await assertSelected();
    await shot('telefono-venta-actualizada');
    const getPdf=async(path,name)=>{const encoded=await evaluate(`fetch(${JSON.stringify(path)}).then(async r=>{if(!r.ok)throw Error('PDF '+r.status);return btoa(Array.from(new Uint8Array(await r.arrayBuffer())).map(b=>String.fromCharCode(b)).join(''));})`);await writeFile(join(output,name),Buffer.from(encoded,'base64'));};
    await getPdf('/inventory/operations/sales/1/receipt.pdf?inline=1','nota-corregida.pdf');await getPdf('/inventory/operations/sales/1/receipt.pdf?revision=0','nota-anterior.pdf');
    const current=await evaluate(`JSON.parse(JSON.stringify(${model}.data))`);assert.equal(current.history.length,1);assert.equal(current.registered_payment_cents,2000);
    const stale=await evaluate(`fetch('/inventory/operations/sales/1/correction',{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('.sale-editor').dataset.csrf},body:JSON.stringify({...${model}.payload(),expected_revision:0})}).then(r=>r.status)`);assert.equal(stale,422);
    await command('Page.navigate',{url:root+'/panel/sales'});await wait(`document.querySelector('#inventory-content')&&document.body.textContent.includes('José Cliente Editado')`);
    assert.ok(await evaluate(`Array.from(document.querySelectorAll('a')).some(a=>a.textContent==='Imprimir nota PDF'&&a.href.includes('sales/1/receipt.pdf?inline=1'))`));
    await command('Emulation.setDeviceMetricsOverride',{width:1280,height:800,deviceScaleFactor:1,mobile:false});await shot('escritorio-listado-pdf');
    results.push({scenario:'Cambiar producto, cantidad, precio y cliente; total 37.50; PDF actual y anterior, revisión obsoleta rechazada, enlace de impresión en listado',passed:true});
    await writeFile(join(output,'resultados.json'),JSON.stringify({browser:'Chrome, HTTP/CSRF y SQLite desechable',results},null,2));console.log(JSON.stringify({status:'passed',screenshots:6,pdfs:2,output}));
} finally {socket?.close();browser.kill();await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});}
