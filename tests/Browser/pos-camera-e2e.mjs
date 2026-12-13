import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || 'docs/implementacion/pos-camera/evidencia');
const profile = await mkdtemp(join(tmpdir(), 'psr-platform-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'], { stdio:'ignore' });
let socket;
const results = [];
try {
    let port;
    for(let i=0;i<100;i++) { try {port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch {await delay(100);} }
    assert.ok(port,'Chrome no inició');
    const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    socket=new WebSocket(targets.find(t=>t.type==='page').webSocketDebuggerUrl);
    await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
    let serial=0;const pending=new Map();
    socket.addEventListener('message',event=>{const message=JSON.parse(event.data),r=pending.get(message.id);if(!r)return;clearTimeout(r.timer);pending.delete(message.id);message.error?r.fail(Error(message.error.message)):r.ok(message.result);});
    const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timeout'));},20000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
    const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});assert.ok(!r.exceptionDetails,JSON.stringify(r.exceptionDetails));return r.result.value;};
    await command('Page.enable');
    const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}console.log(await evaluate(`window.Alpine&&document.querySelector('.pos')?(()=>{const m=Alpine.$data(document.querySelector('.pos'));return {scanner:JSON.parse(JSON.stringify(m.scanner)),open:m.scannerOpen,locked:m.locked,busy:m.busy,error:m.error,items:m.form.items.map(i=>({id:i.product_id,count:i.count,price:i.entered_price})),priceDraft:!!m.priceDraft}})():{}`));throw Error('Estado no alcanzado: '+expression);};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};

    const fixture='data:image/svg+xml;base64,'+Buffer.from(await readFile(resolve('tests/Fixtures/barcodes/code39-00002.svg'))).toString('base64');
    const qrFixture='data:image/svg+xml;base64,'+Buffer.from(await readFile(resolve('tests/Fixtures/barcodes/qr-0523480123.svg'))).toString('base64');
    await command('Page.addScriptToEvaluateOnNewDocument',{source:`
      window.__failWasm=false;const originalFetch=window.fetch.bind(window);window.fetch=(input,...args)=>window.__failWasm&&new URL(typeof input==='string'?input:input.url,location.href).pathname.endsWith('.wasm')?Promise.reject(new TypeError('Fixture WASM network failure')):originalFetch(input,...args);
      window.__codes=[];window.__streams=[];window.__cameraRequests=[];window.__denyCamera=false;window.__stops=0;
      class Detector {static async getSupportedFormats(){return ['code_39','code_128','ean_13','ean_8','qr_code','upc_a','upc_e','data_matrix'];}async detect(){return window.__codes.map(rawValue=>({rawValue}));}}
      Object.defineProperty(window,'BarcodeDetector',{value:Detector,configurable:true});
      Object.defineProperty(navigator,'mediaDevices',{configurable:true,value:{
        async getUserMedia(constraints){window.__cameraRequests.push(constraints);if(window.__denyCamera)throw new DOMException('Denied','NotAllowedError');
          const canvas=document.createElement('canvas');canvas.width=960;canvas.height=540;const ctx=canvas.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,960,540);const image=new Image();image.src=window.__qrCamera?${JSON.stringify(qrFixture)}:${JSON.stringify(fixture)};await image.decode();if(window.__qrCamera)ctx.drawImage(image,280,70,400,400);else ctx.drawImage(image,180,160,600,200);
          const stream=canvas.captureStream(5);const track=stream.getVideoTracks()[0];const stop=track.stop.bind(track);track.stop=()=>{window.__stops++;stop();};track.getSettings=()=>({deviceId:constraints.video.deviceId?.exact||'rear'});track.getCapabilities=()=>({torch:true});track.applyConstraints=async()=>{};window.__streams.push(stream);return stream;},
        async enumerateDevices(){return [{kind:'videoinput',deviceId:'rear',label:'Cámara trasera de prueba'},{kind:'videoinput',deviceId:'front',label:'Cámara frontal de prueba'}];}
      }});
    `});
    await command('Page.navigate',{url:origin+'/cashier'});
    const m=`Alpine.$data(document.querySelector('.pos'))`;
    await wait(`window.Alpine&&document.querySelector('.pos')&&${m}.draftReady&&${m}.context&&!${m}.busy`);
    assert.equal(await evaluate(`window.__cameraRequests.length`),0,'Camera opened before user action');
    assert.ok(await evaluate(`!performance.getEntriesByType('resource').some(entry=>entry.name.includes('pos-barcode-decoder'))`),'Decoder loaded before opening scanner');
    await evaluate(`window.__failWasm=true;window.__nativeFormats=window.BarcodeDetector.getSupportedFormats;window.BarcodeDetector.getSupportedFormats=async()=>[];${m}.openScanner()`);
    await wait(`${m}.scanner.error.includes('lector local')&&!${m}.scanner.starting`);
    assert.ok(await evaluate(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`));
    await evaluate(`${m}.closeScanner();window.__failWasm=false;window.BarcodeDetector.getSupportedFormats=window.__nativeFormats`);
    results.push({wasm_download_failure_releases_camera:true,retry_without_reload:true});
    // Decode the real Code 39 fixture through the bundled JavaScript fallback, independently of the fake camera detector.
    const decoded=await evaluate(`(async()=>{const manifest=await fetch('/build/manifest.json').then(r=>r.json());const file=Object.values(manifest).find(e=>e.src==='resources/js/pos-barcode-decoder.js').file;const module=await import('/build/'+file);const decoder=await module.javascriptDecoder();const image=new Image();image.src=${JSON.stringify(fixture)};await image.decode();const canvas=document.createElement('canvas');canvas.width=900;canvas.height=200;canvas.getContext('2d').drawImage(image,0,0,900,200);const codes=await decoder.detect(canvas);canvas.getContext('2d').fillStyle='#fff';canvas.getContext('2d').fillRect(0,0,900,200);const blank=await decoder.detect(canvas);return {codes,blank};})()`);
    assert.deepEqual(decoded,{codes:['00002'],blank:[]});results.push({real_code39_fixture_decoded:true,leading_zeros:true,javascript_blank_frame:true});
    for(const [kind,file,expected] of [['qr','qr-0523480123.svg','0523480123'],['code128','code128-0523480123.svg','0523480123'],['datamatrix','datamatrix.svg','0523480123'],['ean13','ean13.svg','5901234123457'],['ean8','ean8.svg','96385074'],['upca','upca.svg','0012345678905'],['upce','upce.svg','01234565']]) {
      const fixtureCode='data:image/svg+xml;base64,'+Buffer.from(await readFile(resolve(`tests/Fixtures/barcodes/${file}`))).toString('base64');
      const codes=await evaluate(`(async()=>{const manifest=await fetch('/build/manifest.json').then(r=>r.json());const file=Object.values(manifest).find(e=>e.src==='resources/js/pos-barcode-decoder.js').file;const module=await import('/build/'+file);const decoder=await module.javascriptDecoder();const image=new Image();image.src=${JSON.stringify(fixtureCode)};await image.decode();const canvas=document.createElement('canvas');canvas.width=image.naturalWidth*5+100;canvas.height=image.naturalHeight*5+100;const ctx=canvas.getContext('2d');ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);ctx.drawImage(image,50,50,image.naturalWidth*5,image.naturalHeight*5);return decoder.detect(canvas);})()`);
      assert.deepEqual(codes,[expected],kind);results.push({format:kind,real_fixture_decoded:true,decoded_text_exact:true});
    }

    await evaluate(`${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    assert.equal(await evaluate(`window.__cameraRequests[0].video.facingMode.ideal`),'environment');
    await evaluate(`${m}.scanner.continuous=true;${m}.scannerPreference();window.__codes=['00002']`);
    await wait(`${m}.form.items[0]?.count===1&&${m}.scanner.last?.quantity===1`);
    await delay(1300);assert.equal(await evaluate(`${m}.form.items[0].count`),1,'Held code duplicated');
    await evaluate(`window.__codes=[]`);await delay(850);await evaluate(`window.__codes=['00002']`);
    await wait(`${m}.form.items[0].count===2`);
    await evaluate(`window.__codes=['NO-REGISTRADO']`);await wait(`${m}.scanner.error.includes('Código no registrado')`);
    assert.equal(await evaluate(`${m}.form.items.length`),1);
    await evaluate(`window.__codes=['DUP']`);await wait(`${m}.scanner.error.includes('varios registros')`);
    assert.equal(await evaluate(`${m}.form.items[0].count`),2);
    await evaluate(`window.__codes=['00003']`);await wait(`${m}.priceDraft!==null`);
    assert.ok(await evaluate(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`),'Camera remains active during price review');
    assert.equal(await evaluate(`${m}.form.items.length`),1,'Unpriced item added before review');
    await evaluate(`${m}.priceInput='12.50';${m}.confirmPrice(false)`);
    await wait(`${m}.form.items.length===2&&${m}.scanner.cameraActive`);
    assert.equal(await evaluate(`${m}.form.items[1].entered_price`),'12.50');
    results.push({held_code_deduplicated:true,intentional_repeat:true,unknown_blocked:true,ambiguous_blocked:true,required_price_review:true,manual_price_preserved:true});
    for(const [viewport,width,height]of [['escritorio',1440,900],['iphone',390,844],['ipad-vertical',768,1024],['ipad-horizontal',1024,768],['android',412,915]]){
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await delay(120);
      assert.ok(await evaluate(`document.querySelector('[x-ref=scannerDialog]').scrollWidth<=innerWidth+1`));
      const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,viewport+'.png'),Buffer.from(shot.data,'base64'));results.push({viewport,no_overflow:true});
    }
    await evaluate(`${m}.setDensity('accessible')`);
    assert.ok(await evaluate(`document.querySelector('[x-ref=scannerDialog] button').getBoundingClientRect().height>=64`));
    assert.ok(await evaluate(`document.querySelector('[x-ref=scannerDialog]').scrollWidth<=innerWidth+1`));
    let accessibleShot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'baja-vision.png'),Buffer.from(accessibleShot.data,'base64'));
    await evaluate(`${m}.prefs.theme='light';${m}.preference()`);await delay(100);
    accessibleShot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,'tema-claro.png'),Buffer.from(accessibleShot.data,'base64'));
    await evaluate(`${m}.prefs.theme='dark';${m}.setDensity('normal')`);
    await evaluate(`${m}.scannerTorch()`);assert.ok(await evaluate(`${m}.scanner.torchOn`));
    await evaluate(`${m}.scanner.deviceId='front';${m}.scannerCamera()`);await wait(`${m}.scanner.cameraActive&&${m}.scanner.deviceId==='front'`);
    assert.ok(await evaluate(`window.__streams.slice(0,-1).every(s=>s.getTracks().every(t=>t.readyState==='ended'))`));
    await evaluate(`${m}.closeScanner()`);assert.ok(await evaluate(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`));
    await evaluate(`window.__denyCamera=true;window.__codes=[];${m}.scanner.continuous=false;${m}.scannerPreference();${m}.openScanner()`);
    await wait(`${m}.scanner.error.includes('Autoriza')`);
    await evaluate(`${m}.scanner.manual='00002';${m}.scannerManual()`);await wait(`!${m}.scannerOpen&&${m}.form.items[0].count===3`);
    await evaluate(`window.__denyCamera=false;${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    await command('Network.enable');await command('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0});
    await evaluate(`${m}.scanner.manual='00002';${m}.scannerManual()`);await wait(`${m}.scanner.error.includes('Sin conexión')`);
    assert.equal(await evaluate(`${m}.form.items[0].count`),3);
    await command('Network.emulateNetworkConditions',{offline:false,latency:0,downloadThroughput:-1,uploadThroughput:-1});
    await evaluate(`${m}.scannerManual()`);await wait(`!${m}.scannerOpen&&${m}.form.items[0].count===4`);
    await evaluate(`${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    await evaluate(`${m}.scanner.continuous=true;${m}.scannerPreference();window.__scanInFlight=0;window.__scanMaximum=0;window.__originalPosApi=${m}.api.bind(${m});${m}.api=async(...args)=>{if(!args[0].startsWith('/barcode?'))return window.__originalPosApi(...args);window.__scanInFlight++;window.__scanMaximum=Math.max(window.__scanMaximum,window.__scanInFlight);try{await new Promise(done=>setTimeout(done,900));return await window.__originalPosApi(...args);}finally{window.__scanInFlight--;}};window.__codes=['00002']`);
    await wait(`${m}.scanner.busy`);await evaluate(`window.__codes=['00003']`);await wait(`${m}.scanner.queued===1`);
    await wait(`${m}.form.items[0].count===5&&${m}.form.items[1].count===2&&!${m}.scanner.busy`);
    assert.equal(await evaluate(`window.__scanMaximum`),1);await evaluate(`${m}.api=window.__originalPosApi`);
    results.push({rapid_different_scans_queued:true,requests_serial:true,queued_items_processed_once:true});
    await evaluate(`document.dispatchEvent(new Event('livewire:navigating'))`);await wait(`!${m}.scannerOpen`);
    assert.ok(await evaluate(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`));
    await evaluate(`${m}.openScanner()`);await wait(`${m}.scanner.cameraActive`);
    await evaluate(`document.querySelector('.pos').remove()`);await wait(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`);
    results.push({dom_removal_releases_camera:true,low_vision_targets:true,explicit_light_theme:true});
    results.push({torch_when_supported:true,camera_switch_releases_previous:true,denied_permission_manual_fallback:true,network_failure_preserves_cart:true,single_scan_closes:true,navigation_releases_camera:true});
    await command('Page.reload');await delay(200);await wait(`window.Alpine&&document.querySelector('.pos')&&${m}.draftReady&&${m}.context&&!${m}.locked`);
    await evaluate(`window.BarcodeDetector.getSupportedFormats=async()=>[];${m}.scanner.continuous=false;${m}.scannerPreference();${m}.openScanner()`);
    await wait(`${m}.form.items[0]?.count===1&&!${m}.scannerOpen`);
    assert.ok(await evaluate(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`));
    results.push({javascript_camera_to_cart_real_decode:true,code39_frame:'00002',single_scan_releases_camera:true});
    await command('Page.reload');await delay(200);await wait(`window.Alpine&&document.querySelector('.pos')&&${m}.draftReady&&${m}.context&&!${m}.locked`);
    await evaluate(`window.__qrCamera=true;window.BarcodeDetector.getSupportedFormats=async()=>[];${m}.scanner.continuous=true;${m}.scannerPreference();${m}.openScanner()`);
    await wait(`${m}.form.items[0]?.count===1&&${m}.scanner.cameraActive`);
    await delay(600);assert.equal(await evaluate(`${m}.form.items[0].count`),1);
    await evaluate(`${m}.scannerRepeat()`);await wait(`${m}.form.items[0]?.count===2`);
    assert.equal(await evaluate(`${m}.scannerOpen`),true);
    await evaluate(`${m}.closeScanner()`);assert.equal(await evaluate(`${m}.form.items[0].count`),2);
    assert.ok(await evaluate(`window.__streams.every(s=>s.getTracks().every(t=>t.readyState==='ended'))`));
    results.push({javascript_qr_camera_to_cart_real_decode:true,sku:'0523480123',continuous:true,held_not_repeated:true,explicit_repeat:true,close_preserves_cart:true});
    assert.ok(await evaluate(`performance.getEntriesByType('resource').filter(e=>e.name.endsWith('.wasm')).every(e=>new URL(e.name).origin===location.origin)`));
    results.push({wasm_served_from_application:true});
    await writeFile(join(output,'navegador.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
