import { spawn } from 'node:child_process';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const profile = await mkdtemp(join(tmpdir(), 'pirotecnia-rules-'));
const chrome = process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const browser = spawn(chrome, ['--headless', '--disable-gpu', '--disable-background-networking', '--allow-file-access-from-files', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank']);
let socket;
try {
    const endpoint = await new Promise((resolve, reject) => {
        let log = '';
        const timer = setTimeout(() => reject(new Error('Chrome no inició en 10 segundos.')), 10000);
        browser.stderr.on('data', chunk => { log += chunk; const match = log.match(/DevTools listening on (ws:\/\/[^\s]+)/); if (match) { clearTimeout(timer); resolve(match[1]); } });
        browser.on('error', reject);
        browser.on('exit', code => { clearTimeout(timer); reject(new Error(`Chrome terminó antes de iniciar (${code}).`)); });
    });
    socket = new WebSocket(endpoint);
    await new Promise((resolve, reject) => { socket.addEventListener('open', resolve); socket.addEventListener('error', reject); });
    let sequence = 0;
    const pending = new Map();
    socket.addEventListener('message', event => {
        const message = JSON.parse(event.data);
        if (pending.has(message.id)) { const { resolve, reject } = pending.get(message.id); pending.delete(message.id); message.error ? reject(new Error(message.error.message)) : resolve(message.result); }
    });
    const command = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
        const id = ++sequence;
        const timeout = setTimeout(() => { pending.delete(id); reject(new Error(`Chrome no respondió a ${method}.`)); }, 15000);
        pending.set(id, {
            resolve: value => { clearTimeout(timeout); resolve(value); },
            reject: error => { clearTimeout(timeout); reject(error); },
        });
        socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
    });
    const { targetId } = await command('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await command('Target.attachToTarget', { targetId, flatten: true });
    const viewport = /^(\d+)x(\d+)$/.exec(process.argv[3] || '');
    if (viewport) await command('Emulation.setDeviceMetricsOverride', {width: Number(viewport[1]), height: Number(viewport[2]), deviceScaleFactor: 1, mobile: false}, sessionId);
    if (process.argv[3] === 'mobile') await command('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true }, sessionId);
    await command('Page.navigate', {url: new URL(process.argv[2] || './inventory-constraints.html', import.meta.url).href}, sessionId);
    const deadline = Date.now() + 45000;
    let result = '';
    while (Date.now() < deadline) {
        const response = await command('Runtime.evaluate', { expression: 'document.getElementById("result")?.textContent', returnByValue: true }, sessionId);
        result = response.result.value || '';
        if (result.startsWith('FAIL') || result.startsWith('PASS')) break;
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    if (!result.startsWith('PASS')) throw new Error(result || 'La prueba de navegador no terminó.');
    if (process.argv[5] === 'inventory-workspace') {
        const evaluate=async expression=>(await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId)).result.value;
        const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r'}:{})},sessionId);};
        await evaluate(`document.querySelector('.iw-stock-toolbar input[type=search]').focus()`);
        await key('Tab','Tab',9);
        if(!await evaluate(`document.activeElement.getAttribute('aria-label') === 'Área de inventario' || document.activeElement.closest('label')?.textContent.includes('Área de inventario')`))throw Error('Tab did not reach inventory area');
        await evaluate(`document.querySelector('.iw-stock-table .iw-row-menu summary').focus()`);
        await key('Enter','Enter',13);await evaluate(`new Promise(r=>setTimeout(r,100))`);
        if(!await evaluate(`document.querySelector('.iw-row-menu').open`))throw Error('Enter did not open row actions');
        await key('Escape','Escape',27);
        if(!await evaluate(`!document.querySelector('.iw-row-menu').open && document.activeElement.matches('.iw-row-menu summary')`))throw Error('Escape did not restore context focus');
        await evaluate(`document.querySelector('.iw-stock-table button').focus()`);await key('Enter','Enter',13);await evaluate(`new Promise(r=>setTimeout(r,100))`);
        if(!await evaluate(`document.querySelector('#inventory-dialog').open`))throw Error('Keyboard could not open stock detail');
        await key('Escape','Escape',27);await evaluate(`new Promise(r=>setTimeout(r,100))`);
        if(!await evaluate(`!document.querySelector('#inventory-dialog').open && document.activeElement.matches('.iw-stock-table button')`))throw Error('Native dialog Escape lost row focus');
        const snapshot=await evaluate(`JSON.stringify({q:document.querySelector('.iw-stock-toolbar input').value,rows:[...document.querySelectorAll('.iw-stock-table tbody tr')].map(r=>r.dataset.productId)})`);
        await command('Emulation.setDeviceMetricsOverride',{width:Number(viewport[2]),height:Number(viewport[1]),deviceScaleFactor:1,mobile:false},sessionId);await evaluate(`new Promise(r=>setTimeout(r,200))`);
        if(snapshot!==await evaluate(`JSON.stringify({q:document.querySelector('.iw-stock-toolbar input').value,rows:[...document.querySelectorAll('.iw-stock-table tbody tr')].map(r=>r.dataset.productId)})`))throw Error('Resize lost stock/filter state');
        if(!await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`))throw Error('Inventory orientation overflow');
        await command('Emulation.setDeviceMetricsOverride',{width:Number(viewport[1]),height:Number(viewport[2]),deviceScaleFactor:1,mobile:false},sessionId);await evaluate(`new Promise(r=>setTimeout(r,200))`);
        result+='; native Tab/Enter/Escape/focus and orientation PASS';
    }
    if (process.argv[5] === 'purchases-workspace') {
        const evaluate=async expression=>(await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId)).result.value;
        const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r'}:{})},sessionId);};
        if(await evaluate(`Alpine.$data(document.querySelector('[data-purchase-workspace]')).mode==='list'`)) {
            await evaluate(`document.querySelector('.admin-toolbar input[type=search]').focus()`);await key('Tab','Tab',9);
            if(!await evaluate(`document.activeElement.tagName==='SELECT'`))throw Error('Tab no llegó al filtro de estado');
            await evaluate(`document.querySelector('[data-row-menu] summary').focus()`);await key('Enter','Enter',13);await evaluate(`new Promise(r=>setTimeout(r,80))`);
            if(!await evaluate(`document.querySelector('[data-row-menu]').open`))throw Error('Enter no abrió acciones');
            await key('Escape','Escape',27);
            if(!await evaluate(`!document.querySelector('[data-row-menu]').open&&document.activeElement.matches('[data-row-menu] summary')`))throw Error('Escape perdió foco');
        } else if(await evaluate(`window.purchaseReceiptReady===true`)) {
            await evaluate(`Array.from(document.querySelectorAll('.admin-header-actions button')).find(b=>b.textContent.includes('recepción')).focus()`);await key('Enter','Enter',13);await evaluate(`new Promise(r=>setTimeout(r,120))`);
            if(!await evaluate(`document.querySelector('dialog').open&&document.querySelector('dialog').contains(document.activeElement)`))throw Error('Recepción no abrió con foco modal');
            await evaluate(`Alpine.$data(document.querySelector('[data-purchase-workspace]')).receipt.items[0].quantity='1'`);
            await command('Emulation.setDeviceMetricsOverride',{width:390,height:844,deviceScaleFactor:1,mobile:false},sessionId);await evaluate(`new Promise(r=>setTimeout(r,120))`);
            if(!await evaluate(`Alpine.$data(document.querySelector('[data-purchase-workspace]')).receipt.items[0].quantity==='1'`))throw Error('Orientación perdió cantidades');
            await key('Escape','Escape',27);await evaluate(`new Promise(r=>setTimeout(r,100))`);
            if(!await evaluate(`!document.querySelector('dialog').open&&document.activeElement.textContent.includes('recepción')`))throw Error('Escape no devolvió foco de recepción');
        }
        const snapshot=await evaluate(`JSON.stringify(Alpine.$data(document.querySelector('[data-purchase-workspace]')).form)`);
        await command('Emulation.setDeviceMetricsOverride',{width:Number(viewport[2]),height:Number(viewport[1]),deviceScaleFactor:1,mobile:false},sessionId);await evaluate(`new Promise(r=>setTimeout(r,120))`);
        if(snapshot!==await evaluate(`JSON.stringify(Alpine.$data(document.querySelector('[data-purchase-workspace]')).form)`))throw Error('Rotación perdió datos');
        if(!await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`))throw Error('Rotación con desbordamiento');
        await command('Emulation.setDeviceMetricsOverride',{width:Number(viewport[1]),height:Number(viewport[2]),deviceScaleFactor:1,mobile:false},sessionId);
        if(process.argv[6]==='accessible')await evaluate(`Alpine.$data(document.body).accessible=true;document.documentElement.style.fontSize='200%';new Promise(r=>setTimeout(r,200))`);
        if(!await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`)) {
            const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true},sessionId);await writeFile('/private/tmp/psr-purchases-overflow.png',Buffer.from(shot.data,'base64'));
            throw Error('Modo accesible con desbordamiento: '+await evaluate(`JSON.stringify({width:innerWidth,scroll:document.documentElement.scrollWidth,elements:[...document.querySelectorAll('body *')].filter(e=>e.getBoundingClientRect().right>innerWidth+2||e.scrollWidth>e.clientWidth+2).slice(0,18).map(e=>[e.tagName,e.className,getComputedStyle(e).position,e.clientWidth,e.scrollWidth,e.getBoundingClientRect().right])})`));
        }
        result+='; teclado nativo, foco y rotación PASS'+(process.argv[6]==='accessible'?'; accesibilidad y texto 200% PASS':'');
    }
    if (process.argv[5] === 'panel-navigation') {
        const evaluate = async expression => (await command('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true}, sessionId)).result.value;
        const key = async (key, code, number, modifiers = 0) => { for (const type of ['keyDown', 'keyUp']) await command('Input.dispatchKeyEvent', {type, key, code, windowsVirtualKeyCode: number, modifiers}, sessionId); };
        if (Number(viewport?.[1]) < 1024) {
            await evaluate(`document.querySelector('#app-sidebar a[aria-label="Cerrar sesión"]').focus()`);
            await key('Tab', 'Tab', 9);
            if (!await evaluate(`document.activeElement.id === 'sidebar-close'`)) throw Error('Mobile Tab did not wrap focus');
            await key('Tab', 'Tab', 9, 8);
            if (!await evaluate(`document.activeElement.getAttribute('aria-label') === 'Cerrar sesión'`)) throw Error('Mobile Shift Tab did not wrap');
            await key('Escape', 'Escape', 27);
            await evaluate(`new Promise(r=>setTimeout(r,200))`);
            if (!await evaluate(`document.activeElement.id === 'sidebar-open' && document.getElementById('app-sidebar').inert`)) throw Error('Native Escape failed to close/restore focus');
            await evaluate(`document.getElementById('sidebar-open').click(); new Promise(r=>setTimeout(r,250))`);
        } else {
            await evaluate(`document.querySelector('[data-nav-toggle="general"]').focus()`);
            await key('ArrowRight', 'ArrowRight', 39);
            await evaluate(`new Promise(r=>setTimeout(r,100))`);
            if (!await evaluate(`document.querySelector('[data-nav-toggle="general"]').getAttribute('aria-expanded') === 'true'`)) throw Error('ArrowRight failed to expand');
            await key('ArrowDown', 'ArrowDown', 40);
            if (!await evaluate(`document.activeElement.tagName === 'A'`)) throw Error('ArrowDown failed to navigate');
            await command('Page.reload', {}, sessionId);
            await new Promise(r=>setTimeout(r,1200));
            if (!await evaluate(`Alpine.$data(document.body).mode === 'compact' && Alpine.$data(document.body).groups.administration`)) throw Error('Reload lost mode or active group');
            await command('Emulation.setDeviceMetricsOverride', {width:390,height:844,deviceScaleFactor:1,mobile:false}, sessionId);
            await evaluate(`new Promise(r=>setTimeout(r,200))`);
            if (!await evaluate(`document.getElementById('app-sidebar').inert && document.documentElement.scrollWidth<=innerWidth+1`)) throw Error('Resizing to mobile failed');
            await command('Emulation.setDeviceMetricsOverride', {width:Number(viewport[1]),height:Number(viewport[2]),deviceScaleFactor:1,mobile:false}, sessionId);
            await evaluate(`new Promise(r=>setTimeout(r,200))`);
            await evaluate(`Alpine.$data(document.body).mode='expanded'; new Promise(r=>setTimeout(r,250))`);
        }
        result += '; native keyboard, resize and persistence PASS';
    }
    if (process.argv[5] === 'keyboard') {
        const evaluate = async expression => (await command('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true}, sessionId)).result.value;
        await evaluate(`document.querySelector('[x-ref=searchInput]').focus()`);
        await command('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9}, sessionId);
        await command('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9}, sessionId);
        if (!await evaluate(`document.activeElement?.getAttribute('aria-label') === 'Limpiar búsqueda'`)) throw new Error('Tab no llega al control de limpieza.');
        await evaluate(`new Promise(resolve => { const model = Alpine.$data(document.querySelector('.pos')); model.openSettings(); setTimeout(resolve, 100); })`);
        if (!await evaluate(`document.querySelector('[x-ref=settingsDialog]').contains(document.activeElement)`)) throw new Error('El modal no recibe el enfoque.');
        await command('Input.dispatchKeyEvent', {type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27}, sessionId);
        await command('Input.dispatchKeyEvent', {type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27}, sessionId);
        await evaluate(`new Promise(resolve => setTimeout(resolve, 100))`);
        if (!await evaluate(`!document.querySelector('[x-ref=settingsDialog]').open && document.activeElement?.getAttribute('aria-label') === 'Limpiar búsqueda'`)) throw new Error('Escape no cierra el modal y restaura el enfoque.');
        result += '; keyboard Tab/Escape/focus PASS';
    }
    if (process.argv[5] === 'pos-orientation') {
        const evaluate = async expression => (await command('Runtime.evaluate', {expression, returnByValue:true, awaitPromise:true}, sessionId)).result.value;
        const before = await evaluate(`JSON.stringify({items:Alpine.$data(document.querySelector('.pos')).form.items,type:Alpine.$data(document.querySelector('.pos')).form.client_type_id,point:Alpine.$data(document.querySelector('.pos')).form.warehouse_location_id})`);
        await command('Emulation.setDeviceMetricsOverride', {width:Number(viewport[2]),height:Number(viewport[1]),deviceScaleFactor:1,mobile:false},sessionId);
        await evaluate(`new Promise(r=>setTimeout(r,250))`);
        const after = await evaluate(`JSON.stringify({items:Alpine.$data(document.querySelector('.pos')).form.items,type:Alpine.$data(document.querySelector('.pos')).form.client_type_id,point:Alpine.$data(document.querySelector('.pos')).form.warehouse_location_id})`);
        if (before !== after) throw new Error('Orientation changed cart or operation context.');
        if (!await evaluate(`document.querySelector('.pos').scrollWidth<=innerWidth+1`)) throw new Error('Orientation introduced horizontal overflow.');
        await command('Emulation.setDeviceMetricsOverride', {width:Number(viewport[1]),height:Number(viewport[2]),deviceScaleFactor:1,mobile:false},sessionId);
        await evaluate(`new Promise(r=>setTimeout(r,250))`);
        result += '; orientation preserves cart/context PASS';
    }
    if (process.argv[5] === 'price-grid-orientation') {
        const evaluate = async expression => (await command('Runtime.evaluate', {expression, returnByValue:true, awaitPromise:true}, sessionId)).result.value;
        await evaluate(`document.querySelector(innerWidth<640?'.pm-phone input':'.pm-desktop input').focus()`);
        await command('Input.dispatchKeyEvent', {type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9},sessionId);
        await command('Input.dispatchKeyEvent', {type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9},sessionId);
        if (!await evaluate(`document.activeElement?.dataset[innerWidth<640?'priceRow':'priceCol']==='1'`)) throw new Error('Native Tab did not reach the next price cell.');
        const expression = `JSON.stringify(Alpine.$data(document.querySelector('.price-matrix-page')).data.rows.data)`;
        const before = await evaluate(expression);
        await command('Emulation.setDeviceMetricsOverride', {width:Number(viewport[2]),height:Number(viewport[1]),deviceScaleFactor:1,mobile:false},sessionId);
        await evaluate(`new Promise(r=>setTimeout(r,250))`);
        if (before !== await evaluate(expression)) throw new Error('Orientation changed canonical prices.');
        if (!await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`)) throw new Error('Orientation introduced page overflow.');
        await command('Emulation.setDeviceMetricsOverride', {width:Number(viewport[1]),height:Number(viewport[2]),deviceScaleFactor:1,mobile:false},sessionId);
        await evaluate(`new Promise(r=>setTimeout(r,250))`);
        result += '; orientation preserves prices and native Tab PASS';
    }
    if (process.argv[5] === 'catalog-admin-keyboard') {
        const evaluate=async expression=>(await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId)).result.value;
        if(!await evaluate(`document.querySelector('.ca-dialog form').contains(document.activeElement)`))throw new Error('Compact dialog did not receive focus.');
        await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Tab',code:'Tab',windowsVirtualKeyCode:9},sessionId);
        await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Tab',code:'Tab',windowsVirtualKeyCode:9},sessionId);
        if(!await evaluate(`document.querySelector('.ca-dialog').contains(document.activeElement)`))throw new Error('Tab left the modal.');
        await command('Input.dispatchKeyEvent',{type:'keyDown',key:'Escape',code:'Escape',windowsVirtualKeyCode:27},sessionId);
        await command('Input.dispatchKeyEvent',{type:'keyUp',key:'Escape',code:'Escape',windowsVirtualKeyCode:27},sessionId);
        await evaluate(`new Promise(r=>setTimeout(r,100))`);
        if(!await evaluate(`!document.querySelector('.ca-dialog')&&document.activeElement.getAttribute('aria-label')?.startsWith('Editar familia')`))throw new Error('Escape did not close and restore focus.');
        await evaluate(`document.activeElement.click();new Promise(r=>setTimeout(r,100))`);
        result+='; native Tab/Escape/focus PASS';
    }
    if (process.argv[5] === 'catalog-bulk-keyboard') {
        const evaluate=async expression=>(await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId)).result.value;
        const key=async(key,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key,code,windowsVirtualKeyCode:number,...(type==='keyDown'&&key==='Enter'?{text:'\r',unmodifiedText:'\r'}:{})},sessionId);await evaluate('new Promise(r=>setTimeout(r,100))');};
        await evaluate(`document.querySelector('[data-bulk-menu=classification] summary').focus()`);await key('Enter','Enter',13);
        if(!await evaluate(`document.querySelector('[data-bulk-menu=classification]').open`))throw Error('Enter no abrió Clasificar');
        await key('Tab','Tab',9);
        if(!await evaluate(`document.activeElement.dataset.bulkAction==='family'`))throw Error('Tab no alcanzó la primera acción');
        await key('Enter','Enter',13);
        if(!await evaluate(`document.querySelector('dialog').open`))throw Error('La acción no abrió la confirmación');
        await key('Escape','Escape',27);
        if(!await evaluate(`!document.querySelector('dialog').open&&document.activeElement===document.querySelector('[data-bulk-menu=classification] summary')`))throw Error('Cerrar confirmación no devolvió el foco');
        await evaluate(`document.querySelector('[data-bulk-menu=publication] summary').focus()`);await key('Enter','Enter',13);
        await key('Escape','Escape',27);
        if(!await evaluate(`!document.querySelector('[data-bulk-menu=publication]').open&&document.activeElement===document.querySelector('[data-bulk-menu=publication] summary')`))throw Error('Escape no cerró el grupo público');
        await key('Enter','Enter',13);
        if(!await evaluate(`document.documentElement.scrollWidth<=innerWidth+1`))throw Error('Las acciones masivas causan desbordamiento de página');
        result+='; native Enter/Tab/Escape and focus PASS';
    }
    if (process.argv[5] === 'catalog-workspace-keyboard') {
        const evaluate=async expression=>(await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true},sessionId)).result.value;
        await evaluate(`document.querySelector('.pc-toolbar input[type=search]').focus()`);
        for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:'Tab',code:'Tab',windowsVirtualKeyCode:9},sessionId);
        if(!await evaluate(`document.activeElement===document.querySelector('.pc-filters>summary')`))throw new Error('Tab did not reach filters from search.');
        for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:'Enter',code:'Enter',windowsVirtualKeyCode:13,...(type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})},sessionId);
        await evaluate(`new Promise(r=>setTimeout(r,100))`);
        if(!await evaluate(`document.querySelector('.pc-filters').open`))throw new Error('Enter did not open filters.');
        for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:'Escape',code:'Escape',windowsVirtualKeyCode:27},sessionId);
        if(!await evaluate(`!document.querySelector('.pc-filters').open&&document.activeElement===document.querySelector('.pc-filters>summary')`))throw new Error('Escape did not close filters and restore focus.');
        result+='; native Tab/Enter/Escape PASS';
    }
    if(process.argv[5]==='purchases-workspace'&&process.argv[6]==='review') {
        const response=await command('Runtime.evaluate',{expression:`(async()=>{const vm=Alpine.$data(document.querySelector('[data-purchase-workspace]'));vm.mode='import';vm.purchase=null;vm.status='';vm.chooseFile(new File(['%PDF-fixture'],'ejemplo.pdf',{type:'application/pdf'}));await vm.upload();vm.form.supplier_name='Proveedor revisado';await vm.nextStep();return vm.step===2;})()`,awaitPromise:true,returnByValue:true},sessionId);
        if(!response.result.value)throw Error('No se mostró revisión PDF');
    }
    await command('Runtime.evaluate',{expression:'window.scrollTo(0,0); new Promise(r=>setTimeout(r,350))',awaitPromise:true},sessionId);
    if (process.argv[4]) {
        const screenshot = await command('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true }, sessionId);
        await writeFile(process.argv[4], Buffer.from(screenshot.data, 'base64'));
    }
    console.log(result);
} finally {
    socket?.close(); browser.kill('SIGTERM');
    await new Promise(resolve => { if (browser.exitCode !== null) resolve(); else { browser.once('exit', resolve); setTimeout(resolve, 3000); } });
    await rm(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
