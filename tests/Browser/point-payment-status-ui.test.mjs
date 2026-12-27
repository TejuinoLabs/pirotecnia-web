import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, mkdtemp, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const run = promisify(execFile);
test('every disabled Point button has a visible explanation in the actual Blade markup', async () => {
    const view = await readFile('resources/views/panel/cashier/index.blade.php', 'utf8');
    const start = view.indexOf('            <section :hidden="!(paymentMethod===\'point\')"');
    const fragment = view.slice(start, view.indexOf('        </dialog>', start));
    assert.ok(start > 0);
    const html = `<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/resources/css/cashier-pos.css">
    <div class="pos" x-data="fixture"><dialog open>${fragment}</dialog></div><pre id="result">RUNNING</pre>
    <script>window.livewireScriptConfig={csrf:"fixture",uri:"/livewire/update",progressBar:"data-no-progress-bar"};</script><script type="module">
    import { Alpine, Livewire } from '/vendor/livewire/livewire/dist/livewire.esm.js';
    import { posQrPayments } from '/resources/js/pos-qr-payments.js';
    const errors=[]; window.addEventListener('error', e=>errors.push(e.message));
    Alpine.data('fixture',()=>({...posQrPayments(1),paymentMethod:'point',form:{warehouse_location_id:3},busy:false,pending:null,consignmentMode:false,cashShortage:0n}));
    Livewire.start();
    try {
        await Alpine.nextTick(); await new Promise(resolve=>setTimeout(resolve,60));
        const state=Alpine.$data(document.querySelector('.pos'));
        const visible=el=>getComputedStyle(el).display!=='none' && el.getBoundingClientRect().height>0;
        const cases=[
            [{qrBusy:true},'Preparando el cobro'],
            [{pointStateLoading:true},'Consultando terminal'],
            [{pointTerminal:null},'No hay una terminal disponible'],
            [{pointTerminal:{location_id:3,busy:true}},'Terminal ocupada'],
            [{pointTerminal:{location_id:4,busy:false}},'La ubicación no coincide'],
            [{pointTerminal:{location_id:4,busy:true}},'Terminal ocupada'],
        ];
        for(const [changes,title] of cases){
            Object.assign(state,{qrBusy:false,pointStateLoading:false,pointTerminal:{location_id:3,busy:false}},changes);
            await Alpine.nextTick(); await new Promise(resolve=>setTimeout(resolve,60));
            const button=[...document.querySelectorAll('.actions button')].find(b=>b.textContent.includes('terminal')||b.textContent.includes('Preparando'));
            if(!button?.disabled)throw Error('Expected disabled: '+title);
            const notice=[...document.querySelectorAll('.point-payment-notice')].find(n=>n.textContent.includes(title));
            if(!visible(notice)||!visible(document.querySelector('#point-payment-status')))throw Error('Invisible reason: '+title+' style='+notice.getAttribute('style')+' height='+notice.getBoundingClientRect().height+' status='+document.querySelector('#point-payment-status').getAttribute('style')+' errors='+errors.join(';'));
        }
        Object.assign(state,{qrBusy:false,pointStateLoading:false,pointTerminal:{location_id:3,busy:false}});
        await Alpine.nextTick(); await new Promise(resolve=>setTimeout(resolve,60));
        if(!visible(document.querySelector('.point-payment-ready')))throw Error('Missing ready state');
        if(errors.length)throw Error(errors.join(';'));
        document.querySelector('#result').textContent='PASS: 6 blocked scenarios and ready state';
    }catch(e){document.querySelector('#result').textContent='FAIL: '+e.message;}
    </script>`;
    const server = createServer(async (req, res) => {
        try {
            if (req.url === '/fixture') { res.setHeader('Content-Type', 'text/html'); res.end(html); return; }
            if (!/^\/(resources\/(js|css)\/|vendor\/livewire\/livewire\/dist\/)/.test(req.url)) { res.writeHead(404).end(); return; }
            const path = resolve('.' + req.url);
            if (!path.startsWith(process.cwd() + '/')) { res.writeHead(404).end(); return; }
            res.setHeader('Content-Type', path.endsWith('.css') ? 'text/css' : 'text/javascript');
            res.end(await readFile(path));
        } catch { res.writeHead(404).end(); }
    });
    await new Promise(ok => server.listen(0, '127.0.0.1', ok));
    const profile = await mkdtemp(join(tmpdir(), 'point-status-ui-'));
    try {
        const { stdout } = await run('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
            '--headless', '--disable-background-networking', '--no-first-run', '--no-default-browser-check',
            '--disable-extensions', '--password-store=basic', '--use-mock-keychain', `--user-data-dir=${profile}`,
            '--dump-dom', '--virtual-time-budget=5000', `http://127.0.0.1:${server.address().port}/fixture`,
        ], { timeout: 20000, maxBuffer: 1024 * 1024 });
        assert.equal(stdout.match(/<pre id="result">([^<]*)<\/pre>/)?.[1], 'PASS: 6 blocked scenarios and ready state');
    } finally {
        server.closeAllConnections();
        await new Promise(ok => server.close(ok));
        await rm(profile, { recursive: true, force: true, maxRetries: 3 });
    }
});
