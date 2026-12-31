import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797';
const output=resolve(process.argv[3]||'/private/tmp/psr-pos-receivable-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-pos-receivable-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
const model = `Alpine.$data(document.querySelector('.pos'))`;
try {
    let port;
    for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    assert.ok(port,'Chrome no inició');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const a=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await a.command('Page.enable');await a.command('Runtime.enable');
    await a.command('Page.navigate',{url:origin+'/cashier'});
    await a.wait(`window.Alpine&&document.querySelector('.pos')&&${model}.draftReady&&${model}.context`);
    await a.wait(`!${model}.busy&&!${model}.accountLoading&&!${model}.catalogLoading&&!${model}.accountCreating`);
    await a.evaluate(`(async()=>{const m=${model};m.form.warehouse_location_id=m.context.locations[0].id;await m.catalog();})()`);
    await a.evaluate(`(async()=>{const m=${model};if(m.accountsEnabled)await m.newAccount();})()`);
    await a.wait(`(!${model}.accountsEnabled||!!${model}.activeAccountUuid)&&!${model}.busy&&!${model}.accountLoading&&!${model}.accountCreating&&!${model}.catalogLoading`);
    await a.wait(`${model}.visibleProducts.some(p=>p.price_options?.some(o=>Number(o.unit_price)>0))`);
    await a.evaluate(`(async()=>{const m=${model},p=m.visibleProducts.find(p=>p.price_options?.some(o=>Number(o.unit_price)>0));m.add(p,2);Object.assign(m.form,{client_name:'Cliente sintético de entrega',client_phone:'3125550199',client_address:'Domicilio de prueba 123',shipping_cost:'2.00'});m.printReceiptOnConfirm=false;await m.flushDraft(true);m.openPayment();})()`);
    await a.wait(`${model}.$refs.clientDialog.open`);
    await a.evaluate(`${model}.submitClient()`);
    await a.wait(`${model}.$refs.paymentDialog.open`);
    await a.evaluate(`document.querySelector('input[name="pos-payment-method"][value="pending"]').click()`);
    await a.wait(`${model}.paymentMethod==='pending'`);
    assert.equal(await a.evaluate(`${model}.cashReceived`),'0.00');
    await a.wait(`getComputedStyle(${model}.$refs.cashInput.closest('label')).display==='none'`);
    for(const [name,width,height] of [['escritorio',1280,900],['telefono',390,844]]){
        await a.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        const shot=await a.command('Page.captureScreenshot',{format:'png'});
        await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));
    }
    await a.evaluate(`${model}.physicalConfirmed=true;[...${model}.$refs.paymentDialog.querySelectorAll('button')].find(b=>b.textContent.includes('Registrar venta pendiente')).click()`);
    await a.wait(`${model}.selected?.receipt.payment_status==='pending'&&!${model}.pending`);
    const sale=await a.evaluate(`JSON.parse(JSON.stringify(${model}.selected))`);
    assert.equal(sale.receipt.amount_cents,0);assert.ok(sale.receipt.balance_due_cents>0);
    const before=await(await fetch(origin+'/__fixture/evidence')).json();
    await a.evaluate(`${model}.openReceivables()`);
    await a.wait(`${model}.$refs.receivablesDialog.open&&${model}.receivableRows.length>0`);
    await a.evaluate(`${model}.$refs.receivablesDialog.querySelector('.receipt button').click()`);
    await a.wait(`${model}.$refs.receivablePaymentDialog.open`);
    await a.evaluate(`${model}.$refs.receivablePaymentDialog.querySelector('button[type=submit]').click()`);
    await a.wait(`${model}.selected?.receipt.payment_status==='paid'`);
    const after=await(await fetch(origin+'/__fixture/evidence')).json();
    assert.equal(after.sales,before.sales);assert.equal(after.movements,before.movements);assert.equal(after.balances_hash,before.balances_hash);
    const result={real_laravel_sqlite:true,pending_option:true,no_cash_input:true,definitive_sale:true,pending_balance:true,settlement:true,no_duplicate_sale_or_inventory:true,viewports:2};
    await writeFile(join(output,'resultado.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
