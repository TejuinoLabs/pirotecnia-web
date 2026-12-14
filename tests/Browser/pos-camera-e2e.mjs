// Isolated real-browser integration: synthetic products and camera streams, no application DB.
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {createServer} from 'node:http';
import {mkdtemp,mkdir,readFile,rm,writeFile} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve,extname} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const output=resolve(process.argv[2] || '/private/tmp/psr-identification-browser');await mkdir(output,{recursive:true});
const partial=await readFile('resources/views/panel/cashier/partials/scanner.blade.php','utf8');
const manifest=JSON.parse(await readFile('public/build/manifest.json','utf8'));
const decoderPath='/public/build/'+Object.values(manifest).find(e=>e.src==='resources/js/pos-barcode-decoder.js').file;
const html=`<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/css/cashier-pos.css"><style>body{margin:0;font-family:Arial,sans-serif}[x-cloak]{display:none}</style><section class="pos" x-data="fixture()"><button class="scanner-launch" @click="openScanner()">Identificar</button>${partial}</section><script type="module">
import Alpine from '/node_modules/alpinejs/dist/module.esm.js';import {posScanner} from '/resources/js/pos-scanner.js';
window.Alpine=Alpine;window.fixture=()=>({...posScanner(1),base:'/fixture/cashier',prefs:{sound:false,haptic:false},form:{items:[{count:7}]},preference(){},closeDialog(name){this.$refs[name]?.close();},add(){throw Error('Mutación comercial prohibida');}});Alpine.start();
</script></html>`;
const root=resolve('.');
const server=createServer(async(req,res)=>{try{let path=new URL(req.url,'http://localhost').pathname;if(path.startsWith('/build/'))path='/public'+path;
    if(path==='/fixture.html'){res.setHeader('Content-Type','text/html');res.end(html);return;}
    if(!['/resources/','/node_modules/alpinejs/','/public/build/','/tests/Fixtures/barcodes/'].some(p=>path.startsWith(p))) {res.writeHead(404).end();return;}
    const file=resolve(root,'.'+path);if(!file.startsWith(root+'/')){res.writeHead(403).end();return;}
    res.setHeader('Content-Type',({'.js':'text/javascript','.css':'text/css','.wasm':'application/wasm','.svg':'image/svg+xml'})[extname(file)]||'application/octet-stream');res.end(await readFile(file));
}catch{res.writeHead(404).end();}});
await new Promise(done=>server.listen(0,'127.0.0.1',done));const origin=`http://127.0.0.1:${server.address().port}`;
const profile=await mkdtemp(join(tmpdir(),'psr-identification-chrome-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--no-sandbox','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
let socket;const results=[];
try{
    let port;for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
    assert.ok(port,'Chrome no inició');const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
    let serial=0;const pending=new Map();socket.addEventListener('message',e=>{const message=JSON.parse(e.data),r=pending.get(message.id);if(!r)return;clearTimeout(r.timer);pending.delete(message.id);message.error?r.fail(Error(message.error.message)):r.ok(message.result);});
    const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>fail(Error(method+' timeout: '+JSON.stringify(params).slice(0,180))),20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
    const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
    const wait=async expression=>{for(let i=0;i<120;i++){if(await evaluate(expression))return;await delay(50);}console.log(await evaluate(`window.Alpine?JSON.parse(JSON.stringify(Alpine.$data(document.querySelector('.pos')).scanner)):{} `));throw Error('Estado no alcanzado: '+expression);};
    const m=`Alpine.$data(document.querySelector('.pos'))`;
    await command('Page.enable');await command('Page.addScriptToEvaluateOnNewDocument',{source:`
        window.__codes=[];window.__lookups=[];window.__stops=0;window.__deny=false;window.__slow=false;
        const originalFetch=window.fetch.bind(window);window.fetch=async(input,options)=>{if(String(input).includes('/fixture/products/identify?')){const code=new URL(input,location.origin).searchParams.get('scan_code');window.__lookups.push(code);if(window.__slow)await new Promise(done=>setTimeout(done,800));return {ok:true,json:async()=>({data:code==='UNKNOWN'?{status:'unknown',message:'Código no registrado'}:{status:'recognized',identity:{product_id:1,presentation_id:25},product:{name:'Producto de prueba',presentation:'Paquete de 25',sku:code,active:true,requires_review:true,cart_eligible:window.__eligible===true,review_reason:'Revisión física obligatoria'}}})};}return originalFetch(input,options);};
        class Detector{static async getSupportedFormats(){return ['qr_code','code_39','code_128','ean_13','ean_8','upc_a','upc_e','data_matrix'];}async detect(canvas){return window.__codes.map((rawValue,i)=>({rawValue,format:'qr_code',cornerPoints:[{x:20+i*90,y:20},{x:80+i*90,y:20},{x:80+i*90,y:100},{x:20+i*90,y:100}]}));}}
        Object.defineProperty(window,'BarcodeDetector',{value:Detector,configurable:true});
        Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{async getUserMedia(){if(window.__deny)throw new DOMException('Denied','NotAllowedError');const canvas=document.createElement('canvas');canvas.width=960;canvas.height=540;const ctx=canvas.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,960,540);const stream=canvas.captureStream(10),track=stream.getVideoTracks()[0],stop=track.stop.bind(track),timer=setInterval(()=>ctx.fillRect(0,0,960,540),100);track.stop=()=>{clearInterval(timer);window.__stops++;stop();};track.getCapabilities=()=>({torch:true,zoom:{min:1,max:3,step:.1},focusMode:['continuous']});track.getSettings=()=>({deviceId:'rear'});track.applyConstraints=async()=>{};return stream;},async enumerateDevices(){return [{kind:'videoinput',deviceId:'rear',label:'Trasera de prueba'}];}}});
    `});
    await command('Emulation.setDeviceMetricsOverride',{width:1440,height:1000,deviceScaleFactor:1,mobile:false});
    await command('Page.navigate',{url:origin+'/fixture.html'});await wait(`window.Alpine&&document.querySelector('.pos')._x_dataStack`);
    await evaluate(`${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    await evaluate(`window.__codes=['0000000025','OTHER']`);await wait(`${m}.scanner.status==='AMBIGUOUS_CODE'`);assert.equal(await evaluate('window.__lookups.length'),0);
    await evaluate(`window.__codes=['0000000025']`);await wait(`${m}.scanner.reviewPending`);assert.equal(await evaluate(`${m}.scanner.last.sku`),'0000000025');
    await evaluate(`${m}.scannerReview('verified')`);await delay(1100);assert.equal(await evaluate('window.__lookups.length'),1);assert.equal(await evaluate(`${m}.form.items[0].count`),7);
    await evaluate(`window.__codes=[]`);await delay(850);await evaluate(`window.__codes=['0000000025']`);await wait(`${m}.scanner.history.length===2`);await evaluate(`${m}.scannerReview('not_found')`);
    results.push({adjacent_candidates_rejected:true,held_not_duplicated:true,intentional_rescan:true,physical_review:true,cart_preserved:true});
    for(const [name,width,height] of [['desktop',1440,1000],['ipad-portrait',768,1024],['ipad-landscape',1024,768],['phone',390,844],['phone-landscape',844,390]]){
        await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(150);await evaluate(`document.fonts.ready`);
        const dimensions=await evaluate(`(()=>{const d=document.querySelector('dialog'),g=document.querySelector('.scanner-guide').getBoundingClientRect(),v=document.querySelector('video').getBoundingClientRect();return {width:d.clientWidth,scroll:d.scrollWidth,guide:g.width,height:g.height,inside:g.left>=v.left&&g.right<=v.right&&g.top>=v.top&&g.bottom<=v.bottom}})()`);
        if(dimensions.scroll>dimensions.width+1)console.log(name,dimensions,await evaluate(`Array.from(document.querySelector('dialog').querySelectorAll('*')).filter(e=>e.getBoundingClientRect().right>document.querySelector('dialog').getBoundingClientRect().right).map(e=>({tag:e.tagName,cls:e.className,w:e.getBoundingClientRect().width,right:e.getBoundingClientRect().right}))`));assert.ok(dimensions.scroll<=dimensions.width+1,name+' horizontal overflow');assert.ok(Math.abs(dimensions.guide-dimensions.height)<1,name+' square ROI');assert.ok(dimensions.inside,name+' guide outside video');
        const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport:name,layout_passed:true});
    }
    await evaluate(`window.__codes=[];${m}.closeScanner();window.__deny=true;${m}.openScanner()`);await wait(`${m}.scanner.error.includes('Autoriza')`);
    await evaluate(`${m}.scanner.manual='0000000001';void ${m}.scannerManual()`);await wait(`${m}.scanner.reviewPending`);await evaluate(`${m}.scannerReview('rejected')`);assert.equal(await evaluate(`${m}.form.items[0].count`),7);
    await evaluate(`${m}.closeScanner();window.__deny=false;window.__slow=true;${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    await evaluate(`${m}.scanner.manual='0000000002';void ${m}.scannerManual()`);await wait(`${m}.scanner.busy`);await evaluate(`${m}.closeScanner();window.__slow=false;${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);await delay(1000);assert.equal(await evaluate(`${m}.scanner.history.length`),0);
    await evaluate(`${m}.closeScanner()`);assert.ok(await evaluate('window.__stops>=3'));results.push({permission_denied_manual_identification:true,late_response_after_close_ignored:true,camera_released:true});
    // Real bundled WASM against synthetic adjacent QR images and the actual ROI crop.
    const real=await evaluate(`(async()=>{const {javascriptDecoder}=await import(${JSON.stringify(decoderPath)});const {RegionOfInterest}=await import('/resources/js/product-identification/RegionOfInterest.js');const decoder=await javascriptDecoder();const image=new Image();image.src='/tests/Fixtures/barcodes/qr-0523480123.svg';await image.decode();const full=document.createElement('canvas');full.width=960;full.height=540;const ctx=full.getContext('2d');ctx.fillStyle='white';ctx.fillRect(0,0,960,540);ctx.drawImage(image,420,210,120,120);ctx.drawImage(image,50,210,120,120);const roi=RegionOfInterest.source({width:960,height:540,viewport:{left:0,top:0,width:400,height:300},guide:{left:100,top:50,width:200,height:200}});const crop=document.createElement('canvas');crop.width=roi.width;crop.height=roi.height;crop.getContext('2d').drawImage(full,roi.x,roi.y,roi.width,roi.height,0,0,crop.width,crop.height);const found=await decoder.detectCandidates(crop);ctx.fillStyle='white';ctx.fillRect(0,0,960,540);ctx.drawImage(image,50,210,120,120);crop.getContext('2d').drawImage(full,roi.x,roi.y,roi.width,roi.height,0,0,crop.width,crop.height);const outside=await decoder.detectCandidates(crop);return {codes:found.map(c=>c.code),bounds:found.every(c=>RegionOfInterest.inside(c,{width:crop.width,height:crop.height})),outside};})()`);
    assert.deepEqual(real.codes,['0523480123']);assert.equal(real.bounds,true);assert.deepEqual(real.outside,[]);results.push({real_wasm_adjacent_qr:true,outside_roi_ignored:true,bounding_boxes_valid:true});
    await evaluate(`window.__eligible=true;window.__codes=[];${m}.scannerCartEnabled=true;${m}.canRecord=true;${m}.form.warehouse_location_id=1;${m}.form.client_type_id=2;${m}.api=async(path)=>{if(!path.includes('identification_cart=1'))throw Error('Falta control de elegibilidad');return {data:{status:'recognized',identity:{product_id:1,presentation_id:25},product:{id:1,name:'Cinta decorativa',price_options:[{key:'presentation:25:unit',product_id:1,presentation_id:25,price_tier:'unit',unit_price:'10.00',presentation:'Paquete de 25'}]}}};};${m}.add=(product,quantity)=>{if(quantity!==1||product.selected_tier!=='presentation:25:unit')throw Error('Presentación incorrecta');${m}.form.items[0].count++;return {status:'added',message:'Se agregó una presentación.'};};${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    await evaluate(`window.__codes=['0000000025']`);await wait(`${m}.form.items[0].count===8&&!${m}.scannerCartPending`);await delay(1100);assert.equal(await evaluate(`${m}.form.items[0].count`),8);assert.equal(await evaluate(`${m}.scanner.history[0].review`),'identified');
    await evaluate(`window.__codes=[]`);await delay(850);await evaluate(`window.__codes=['0000000025']`);await wait(`${m}.form.items[0].count===9`);await evaluate(`${m}.closeScanner()`);assert.equal(await evaluate(`${m}.form.items[0].count`),9);
    results.push({non_pyrotechnic_pos_consumer:true,exact_presentation_added_once:true,prior_cart_preserved:true,intentional_repeat_adds_one:true,inventory_identification_remains_independent:true});
    await writeFile(join(output,'results.json'),JSON.stringify(results,null,2));console.log(JSON.stringify(results,null,2));
}finally{socket?.close();browser.kill('SIGTERM');await delay(300);server.closeAllConnections();await new Promise(done=>server.close(done));await rm(profile,{recursive:true,force:true});}
