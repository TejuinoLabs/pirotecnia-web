import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8798';
const output=resolve(process.argv[3]||'/private/tmp/psr-delivery-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-simple-tracking-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
const runtimeErrors=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data);if(m.method==='Runtime.exceptionThrown')runtimeErrors.push(m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text);const r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}
const model=`Alpine.$data(document.querySelector('.customer-conversation'))`;
try {
    let port;
    for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    assert.ok(port,'Chrome debe iniciar');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const page=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await page.command('Page.enable');await page.command('Runtime.enable');
    const records=await(await fetch(origin+'/__fixture/requests')).json();
    const evidenceBefore=await(await fetch(origin+'/__fixture/evidence')).json();
    await page.command('Page.navigate',{url:records[0].tracking});
    await page.wait(`window.Alpine&&document.querySelector('.customer-conversation')&&${model}.state?.delivery_tracking?.shipments.length`);
    assert.ok(['pending','preparing','ready'].includes(await page.evaluate(`${model}.state.delivery_tracking.shipments[0].status`)));
    assert.ok(!JSON.stringify(await page.evaluate(`${model}.state`)).includes('INTERNAL_FIXTURE_PRIVATE'));
    const results=[];
    const screenshot=async name=>{const shot=await page.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));};
    for(const [name,width,height,font] of [['escritorio',1440,1000,16],['ipad',820,1180,16],['iphone',390,844,16],['android',412,915,16],['texto-ampliado',390,844,24]]){
        await page.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await page.evaluate(`document.documentElement.style.fontSize='${font}px';window.scrollTo(0,0)`);await delay(120);
        assert.ok(await page.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),name+' sin desbordamiento');
        assert.ok(await page.evaluate(`document.querySelector('.tracking-header').getBoundingClientRect().bottom<=document.querySelector('main').getBoundingClientRect().top+2`),name+' encabezado no oculta contenido');
        await screenshot(name+'-resumen');
        await page.evaluate(`document.querySelector('.tracking-deliveries').scrollIntoView({block:'start'})`);await screenshot(name+'-entrega');
        results.push({viewport:name,no_overflow:true,header_does_not_cover_content:true});
    }
    await page.evaluate(`${model}.openDeliveryQuestion(${model}.state.delivery_tracking.shipments[0])`);
    await page.wait(`document.activeElement?.id==='request-collaboration-message'`);
    assert.equal(await page.evaluate(`${model}.deliveryContext.number`),1);
    await page.evaluate(`${model}.message='¿Cuál es el siguiente paso de mi entrega?';${model}.save('comment')`);
    await page.wait(`${model}.state.history[0]?.message==='¿Cuál es el siguiente paso de mi entrega?'`);
    assert.equal(await page.evaluate(`${model}.state.history[0].shipment.number`),1);
    await screenshot('consulta-con-contexto');
    const evidenceAfter=await(await fetch(origin+'/__fixture/evidence')).json();
    assert.deepEqual(evidenceAfter,evidenceBefore,'Consultar y conversar no cambia ventas ni inventario');
    await page.evaluate(`${model}.state.presentation={closed:true,title:'Solicitud cancelada',description:'La solicitud terminó.',tone:'neutral'};${model}.state.actions={can_edit:false,can_accept:false,can_comment:true};${model}.trackingTab='request'`);
    await delay(50);
    assert.equal(await page.evaluate(`getComputedStyle(document.querySelector('.tracking-proposal')).display`),'none');
    assert.equal(await page.evaluate(`getComputedStyle(document.querySelector('.tracking-actions')).display`),'none');
    await screenshot('solicitud-cancelada');
    await page.evaluate(`${model}.state.draft.items=Array.from({length:35},(_,i)=>({...${model}.state.draft.items[0],presentation_id:i+100,display_name:'Diseño de cumpleaños y celebración • '+i}));window.scrollTo(0,0)`);
    assert.ok(await page.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`));
    await screenshot('muchos-productos');
    await page.command('Page.navigate',{url:origin+'/cashier/solicitudes#solicitud-'+records[0].id});
    const admin=`Alpine.$data(document.querySelector('[x-data^="publicRequestWorkspace"]'))`;
    await page.wait(`window.Alpine&&document.querySelector('[x-data^="publicRequestWorkspace"]')&&${admin}.detail`);
    await page.wait(`document.querySelector('.rq-shipments')&&Alpine.$data(document.querySelector('.rq-shipments')).state?.shipments?.length`);
    const delivery=`Alpine.$data(document.querySelector('.rq-shipments'))`;
    await page.evaluate(`${delivery}.choose(${delivery}.state.shipments[0].uuid)`);
    await page.wait(`${delivery}.editing`);
    for(const [name,width,height] of [['panel-escritorio',1440,1000],['panel-movil',390,844]]){
        await page.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await page.evaluate(`document.querySelector('.rq-shipments').scrollIntoView({block:'start'})`);await delay(100);
        assert.ok(await page.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),name+' sin desbordamiento');
        await screenshot(name);
    }
    const nextStatus=await page.evaluate(`${delivery}.current().allowed_transitions[0]`);
    await page.evaluate(`${delivery}.form.status=${JSON.stringify(nextStatus)};${delivery}.save()`);
    await page.wait(`!${delivery}.saving`);
    assert.equal(await page.evaluate(`${delivery}.error`),'',JSON.stringify(await page.evaluate(`({error:${delivery}.error,pending:${delivery}.pending})`)));
    assert.equal(await page.evaluate(`${delivery}.state.shipments[0].status`),nextStatus);
    await page.evaluate(`document.querySelector('.rq-inline-conversation').open=true`);
    await page.wait(`Alpine.$data(document.querySelector('.rq-inline-conversation')).messageRows().some(m=>m.message==='¿Cuál es el siguiente paso de mi entrega?')`);
    await screenshot('panel-conversacion');
    assert.deepEqual(runtimeErrors, [], 'Sin errores de Alpine ni excepciones de JavaScript');
    results.push({customer_delivery_question_keeps_context:true,no_internal_notes_exposed:true,no_transaction_side_effects:true,closed_proposal_hidden:true,large_catalog_no_overflow:true,staff_updates_inline:true});
    await writeFile(join(output,'resultados.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
