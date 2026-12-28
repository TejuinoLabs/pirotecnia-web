import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { spawn } from 'node:child_process';
import { setTimeout as delay } from 'node:timers/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

test('payment UX shows one status, an opt-in split and responsive account administration', async () => {
    const view = await readFile('resources/views/panel/cashier/index.blade.php', 'utf8');
    const start = view.indexOf('        <dialog x-ref="paymentDialog"');
    const fragment = view.slice(start, view.indexOf('        </dialog>', start) + '        </dialog>'.length);
    assert.ok(start > 0);
    const setup = '<script>window.livewireScriptConfig={csrf:"fixture",uri:"/livewire/update",progressBar:"data-no-progress-bar"};</script>';
    const base = '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;font-family:system-ui;background:#101a34;color:white}#result{position:fixed;bottom:0;left:0;font-size:10px;z-index:99999;background:#101a34}</style>';
    const html = `${base}<link rel="stylesheet" href="/resources/css/cashier-pos.css">
    <div class="pos" x-data="fixture">${fragment}</div><pre id="result">RUNNING</pre>${setup}
    <script type="module">
    import { Alpine, Livewire } from '/vendor/livewire/livewire/dist/livewire.esm.js';
    import { posQrPayments } from '/resources/js/pos-qr-payments.js';
    const errors=[];window.addEventListener('error',e=>errors.push(e.message));
    Alpine.data('fixture',()=>({...posQrPayments(1),qrBusy:false,qrEnabled:true,paymentMethod:'point',form:{warehouse_location_id:3,sale_mode:'cash'},busy:false,pending:null,consignmentMode:false,cashShortage:0n,change:0n,total:100000n,dueNow:100000n,cashSuggestions:[],draftOnlinePayment:null,transferReceived:'0.00',cashReceived:'1000.00',transferReference:'',paymentError:'',error:'',money:v=>'$'+(Number(v)/100).toFixed(2),cents:v=>BigInt(Math.round(Number(v)*100)),closePayment(){}}));
    Livewire.start();
    const tick=async()=>{await Alpine.nextTick();await new Promise(r=>setTimeout(r,60));};
    try{
        await tick();document.querySelector('dialog').showModal();
        const state=Alpine.$data(document.querySelector('.pos'));
        const visible=el=>!!el&&!el.closest('[hidden]')&&getComputedStyle(el).display!=='none'&&el.getBoundingClientRect().height>0;
        const cases=[
            [{qrBusy:true},'sending',true],
            [{pointStateLoading:true,pointPaymentsEnabled:false},'loading',true],
            [{pointStateError:'Synthetic lookup failure',pointTerminal:null,pointPaymentsEnabled:false},'error',true],
            [{pointTerminal:null},'missing',true],
            [{pointTerminal:{location_id:3,busy:true}},'busy',true],
            [{pointTerminal:{location_id:4,busy:false}},'location',true],
            [{pointTerminal:{location_id:4,busy:true}},'location',true],
            [{pointPaymentsEnabled:false},'unavailable',false],
        ];
        for(const [changes,code,disabled] of cases){
            Object.assign(state,{qrBusy:false,pointStateLoading:false,pointStateError:'',pointPaymentsEnabled:true,decorationPaymentsEnabled:true,pointTerminal:{location_id:3,busy:false}},changes);
            await tick();
            const status=document.querySelector('#point-payment-status');
            if(status.dataset.state!==code)throw Error('Wrong status '+code);
            if(status.querySelectorAll('[data-point-state-title]').length!==1||!visible(status))throw Error('Status must be unique and visible');
            const button=document.querySelector('.payment-dialog>.actions .primary');
            if(button.disabled!==disabled)throw Error('Existing button condition changed '+code);
        }
        Object.assign(state,{pointPaymentsEnabled:true,pointTerminal:{location_id:3,busy:false}});await tick();
        if(visible(document.querySelector('.qr-plan')))throw Error('Split fields visible for full payment');
        state.setQrCombined(true);state.qrCashPlan='300.00';state.qrTransferPlan='200.00';await tick();
        if(!visible(document.querySelector('.qr-plan'))||!document.querySelector('.point-electronic-total').textContent.includes('500.00'))throw Error('Split preview');
        state.setQrCombined(false);await tick();
        if(!document.querySelector('.payment-dialog>.actions .primary').textContent.includes('1000.00'))throw Error('Full amount label');
        if(document.querySelectorAll('.payment-method input[type=radio]').length!==6)throw Error('Missing existing payment methods');
        if(document.documentElement.scrollWidth>innerWidth+1)throw Error('Horizontal overflow');
        if(errors.length)throw Error(errors.join(';'));
        document.querySelector('#result').textContent='PASS: POS states, methods and split';
    }catch(e){document.querySelector('#result').textContent='FAIL: '+e.message;}
    </script></html>`;
    const adminHtml = await readFile('/private/tmp/psr-mp-ux-render.html', 'utf8');
    const admin = `${base}<link rel="stylesheet" href="/resources/css/payment-integration.css">${adminHtml}<pre id="result">RUNNING</pre>${setup}
    <script type="module">
    import { Alpine,Livewire } from '/vendor/livewire/livewire/dist/livewire.esm.js';
    import '/resources/js/payment-integration-ui.js';
    const errors=[];window.addEventListener('error',e=>errors.push(e.message));
    Livewire.start();await Alpine.nextTick();await new Promise(r=>setTimeout(r,80));
    try{
        if(document.documentElement.scrollWidth>innerWidth+1)throw Error('Horizontal overflow');
        if(location.pathname==='/admin-error'){
            const alert=document.querySelector('[role=alert]');
            if(!alert?.textContent.includes('403')||!alert.textContent.includes('operation_denied')||!alert.textContent.includes('mp-request-fixture'))throw Error('Missing provider error details');
        }
        const root=document.querySelector('.mp-workspace');
        const state=Alpine.$data(root);
        const input=document.querySelector('.mp-account-grid .mp-details input');
        input.closest('details').open=true;input.value='Cuenta mostrador';input.dispatchEvent(new Event('change',{bubbles:true}));
        await Alpine.nextTick();
        if(!document.querySelector('.mp-account-grid h3').textContent.includes('Cuenta mostrador'))throw Error('Alias did not update');
        const activate=document.querySelector('form[action$="/activate"]');
        if(!activate)throw Error('No inactive account action');
        activate.closest('details').open=true;activate.requestSubmit();await Alpine.nextTick();
        if(!state.$refs.confirmation.open)throw Error('Missing confirmation');
        state.cancelConfirmation();
        if(state.$refs.confirmation.open)throw Error('Cannot cancel');
        activate.closest('details').open=false;input.closest('details').open=false;
        const removalForms=[...document.querySelectorAll('form')].filter(form=>form.querySelector('input[name=_method]')?.value==='DELETE');
        if(removalForms.length!==3)throw Error('Missing account or terminal removal actions');
        for(const form of removalForms){
            form.closest('details').open=true;form.requestSubmit();await Alpine.nextTick();
            if(!state.$refs.confirmation.open||!state.confirmation.title.includes('Quitar'))throw Error('Missing removal confirmation');
            state.cancelConfirmation();form.closest('details').open=false;
        }
        state.accountFilter='2';await Alpine.nextTick();
        if(!document.querySelector('.mp-terminal-grid article').hidden)throw Error('Account filter');
        state.accountFilter='';await Alpine.nextTick();
        if(errors.length)throw Error(errors.join(';'));
        document.querySelector('#result').textContent='PASS: admin aliases, filter and confirmation';
    }catch(e){document.querySelector('#result').textContent='FAIL: '+e.message;}
    </script></html>`;
    const adminError = admin.replace(adminHtml, await readFile('/private/tmp/psr-mp-error-render.html', 'utf8'));
    const server=createServer(async(req,res)=>{
        try{
            if(['/fixture','/admin','/admin-error'].includes(req.url)){res.setHeader('Content-Type','text/html');res.end(req.url==='/admin-error'?adminError:req.url==='/admin'?admin:html);return;}
            if(!/^\/(resources\/(js|css)\/|vendor\/livewire\/livewire\/dist\/)/.test(req.url)){res.writeHead(404).end();return;}
            const path=resolve('.'+req.url);
            if(!path.startsWith(process.cwd()+'/')){res.writeHead(404).end();return;}
            res.setHeader('Content-Type',path.endsWith('.css')?'text/css':'text/javascript');res.end(await readFile(path));
        }catch{res.writeHead(404).end();}
    });
    await new Promise(ok=>server.listen(0,'127.0.0.1',ok));
    const profile=await mkdtemp(join(tmpdir(),'point-ux-'));
    const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',[
        '--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain',`--user-data-dir=${profile}`,'--remote-debugging-port=0','about:blank',
    ],{stdio:'ignore'});
    let socket;
    try{
        let port;
        for(let i=0;i<100;i++){
            try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(60);}
        }
        assert.ok(port,'Chrome did not start');
        const tabs=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
        socket=new WebSocket(tabs.find(t=>t.type==='page').webSocketDebuggerUrl);
        await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
        let serial=0;const pending=new Map();
        socket.addEventListener('message',event=>{const m=JSON.parse(event.data),entry=pending.get(m.id);if(!entry)return;clearTimeout(entry.timer);pending.delete(m.id);m.error?entry.fail(Error(m.error.message)):entry.ok(m.result);});
        const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout')),15000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
        const evaluate=async expression=>{const result=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!result.exceptionDetails,JSON.stringify(result.exceptionDetails));return result.result.value;};
        await command('Page.enable');
        for(const [label,width,height] of [['desktop',1440,1000],['ipad',820,1180],['mobile',390,844]]){
            await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
            for(const page of ['fixture','admin','admin-error']){
                await command('Page.navigate',{url:`http://127.0.0.1:${server.address().port}/${page}`});
                let result;
                for(let i=0;i<100;i++){
                    result=await evaluate("document.querySelector('#result')?.textContent");
                    if(result&&result!=='RUNNING')break;
                    await delay(60);
                }
                assert.ok(result?.startsWith('PASS:'),`${page} ${label}: ${result}`);
                assert.equal(await evaluate('innerWidth'),width,'Use actual responsive viewport');
                if(page==='fixture')assert.ok(await evaluate("document.querySelector('.payment-dialog').scrollWidth<=document.querySelector('.payment-dialog').clientWidth+1"),'No horizontal overflow inside modal '+label);
                const screenshot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});
                await writeFile(`/private/tmp/psr-mp-${page}-${label}.png`,Buffer.from(screenshot.data,'base64'));
                await writeFile(`/private/tmp/psr-mp-${page}-${label}.html`,await evaluate('document.documentElement.outerHTML'));
            }
        }
    }finally{
        socket?.close();browser.kill('SIGTERM');
        server.closeAllConnections();await new Promise(ok=>server.close(ok));await delay(150);await rm(profile,{recursive:true,force:true,maxRetries:3});
    }
});
