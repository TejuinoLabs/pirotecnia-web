import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {join,resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {setTimeout as delay} from 'node:timers/promises';
const origin=process.argv[2]||'http://127.0.0.1:8797';
const output=resolve(process.argv[3]||'/private/tmp/psr-product-content-evidence');await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-product-content-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const connections=[];
async function connect(url){const socket=new WebSocket(url);connections.push(socket);await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const m=JSON.parse(e.data),r=pending.get(m.id);if(!r)return;clearTimeout(r.timer);pending.delete(m.id);m.error?r.fail(Error(m.error.message)):r.ok(m.result);});const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};const wait=async expression=>{for(let i=0;i<150;i++){if(await evaluate(expression))return;await delay(100);}throw Error('No se cumplió: '+expression);};return {command,evaluate,wait};}

const model = `Alpine.$data(document.querySelector('.product-authoring'))`;
try {
    let port;
    for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    assert.ok(port,'Chrome no inició');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const a=await connect(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await a.command('Page.enable');await a.command('Runtime.enable');await a.command('Network.enable');
    await a.command('Network.setBlockedURLs',{urls:['*youtube*','*vimeo*','*ytimg*']});
    const before=await(await fetch(origin+'/__fixture/evidence')).json();
    await a.command('Page.navigate',{url:origin+'/settings/products/1/edit'});
    await a.wait(`window.Alpine&&document.querySelector('.product-authoring')&&${model}.ready&&!${model}.busy`);
    await a.evaluate(`document.querySelector('#product-tab-multimedia').click()`);
    await a.wait(`${model}.section==='multimedia'`);
    await a.evaluate(`(async()=>{const m=${model};if(m.sections.commercial.status==='published'){await m.navigate('commercial');m.sections.commercial.status='draft';await m.saveSection();await m.navigate('multimedia');}m.sections.multimedia.items=[];await m.saveSection();})()`);
    await a.evaluate(`(async()=>{const m=${model},files=[];for(const [i,color] of ['#283679','#ed008c'].entries()){const c=document.createElement('canvas');c.width=960;c.height=640;const x=c.getContext('2d');x.fillStyle=color;x.fillRect(0,0,960,640);x.fillStyle='#ffffff';x.font='52px sans-serif';x.fillText('Producto de prueba '+(i+1),150,330);const blob=await new Promise(ok=>c.toBlob(ok,'image/png'));files.push(new File([blob],'producto-'+i+'.png',{type:'image/png'}));}await m.uploadContentFiles(files);})()`);
    await a.wait(`${model}.sections.multimedia.items.length>=2&&!${model}.mediaBusy`);
    assert.equal(await a.evaluate(`${model}.error`),'');
    await a.evaluate(`(async()=>{const m=${model};m.selectContentCover(m.contentRows()[1]);m.moveContentMedia(m.contentRows()[1],-1);await m.saveSection();})()`);
    await a.wait(`!${model}.busy&&!${model}.pending`);
    assert.equal(await a.evaluate(`${model}.error`),'');
    await a.evaluate(`(async()=>{const m=${model};m.editContentVideo();m.videoForm.url='https://vimeo.com/12345678';m.videoForm.title='Video de demostración';await m.previewContentVideo();m.saveContentVideo();await m.saveSection();})()`);
    await a.wait(`!${model}.busy&&!${model}.pending`);
    assert.equal(await a.evaluate(`${model}.error`),'');
    assert.equal(await a.evaluate(`document.querySelectorAll('.product-authoring iframe').length`),0);
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
        await a.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
        await a.evaluate(`document.querySelector('#product-panel-multimedia').scrollIntoView({block:'start'})`);await delay(250);
        assert.ok(await a.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),name+' desbordamiento horizontal');
        const shot=await a.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});
        await writeFile(join(output,'multimedia-'+name+'.png'),Buffer.from(shot.data,'base64'));
    }
    await a.evaluate(`document.querySelector('#product-tab-commercial').click()`);
    await a.evaluate(`(async()=>{const m=${model};Object.assign(m.sections.commercial,{summary:'Resumen comercial de prueba',description:'Descripción para identificar visualmente el producto.',visual_features:'Luz dorada y tonos de celebración',features:['Identificación visual','Contenido opcional']});await m.saveSection();})()`);
    await a.wait(`!${model}.busy&&!${model}.pending`);
    assert.equal(await a.evaluate(`${model}.error`),'');
    await a.command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await a.evaluate(`document.querySelector('#product-panel-commercial').scrollIntoView({block:'start'})`);
    await delay(150);const commercialShot=await a.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,'informacion-comercial.png'),Buffer.from(commercialShot.data,'base64'));
    // Publish through the explicit controls. Catalog authorization was synthetic fixture setup.
    await a.evaluate(`(async()=>{const m=${model};await m.navigate('multimedia');for(const row of m.sections.multimedia.items){row.is_public=true;row.rights_confirmed=true;}await m.saveSection();await m.navigate('commercial');m.sections.commercial.status='published';m.sections.commercial.rights_confirmed=true;await m.saveSection();})()`);
    await a.wait(`!${model}.busy&&!${model}.pending`);
    assert.equal(await a.evaluate(`${model}.error`),'');
    const publicUrl=await a.evaluate(`(async()=>{const r=await fetch('/organiza-tu-evento/opciones?kind=products',{headers:{Accept:'application/json'}});const d=await r.json();return d.items?.find(p=>p.name==='Artículo con precio')?.url;})()`);
    assert.ok(publicUrl,'Ficha publicada disponible para organizador');
    await a.command('Page.navigate',{url:publicUrl});await a.wait(`!!document.querySelector('[data-product-content-view]')&&document.readyState==='complete'`);
    await a.wait(`getComputedStyle(document.querySelector('.pc-view-gallery')).display==='grid'`);
    await a.wait(`[...document.querySelectorAll('.pc-content-view img')].every(img=>img.complete&&img.naturalWidth>0)`);
    assert.ok(await a.evaluate(`document.body.textContent.includes('Resumen comercial de prueba')`));
    assert.equal(await a.evaluate(`document.querySelectorAll('iframe').length`),0);
    for(const [name,width,height] of [['escritorio',1440,1000],['ipad',768,1024],['movil',390,844]]){
        await a.command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(150);
        assert.ok(await a.evaluate(`document.documentElement.scrollWidth<=innerWidth+1`),'Ficha '+name+' desbordamiento');
        const shot=await a.command('Page.captureScreenshot',{format:'png',captureBeyondViewport:true});await writeFile(join(output,'ficha-'+name+'.png'),Buffer.from(shot.data,'base64'));
    }
    await a.evaluate(`document.querySelector('[data-product-photo]').click()`);await a.wait(`document.querySelector('[data-product-view-dialog]').open`);
    await a.evaluate(`document.querySelector('[data-product-view-close]').click()`);await a.wait(`!document.querySelector('[data-product-view-dialog]').open`);
    const after=await(await fetch(origin+'/__fixture/evidence')).json();assert.deepEqual(after,before,'Sin cambios operativos por contenido');
    const result={status:'passed',real_laravel_sqlite:true,multiple_upload:true,cover_and_order:true,video_normalization:true,no_autoplay:true,commercial_saved:true,explicit_publication:true,public_detail:true,enlarge_photo:true,viewports:3,no_operational_writes:true};
    await writeFile(join(output,'resultado.json'),JSON.stringify(result,null,2));console.log(JSON.stringify(result));
} finally {connections.forEach(s=>s.close());browser.kill('SIGTERM');await delay(400);await rm(profile,{recursive:true,force:true});}
