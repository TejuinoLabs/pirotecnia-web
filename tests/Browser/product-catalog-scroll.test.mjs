import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const origin = process.argv[2] || 'http://127.0.0.1:8797';
const output = resolve(process.argv[3] || '/private/tmp/psr-product-scroll-evidence');
const profile = await mkdtemp(join(tmpdir(), 'psr-platform-chrome-'));
await mkdir(output, { recursive: true });
const browser = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', ['--headless','--allow-file-access-from-files','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'], { stdio:'ignore' });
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
    const wait=async expression=>{for(let i=0;i<100;i++){if(await evaluate(expression))return;await delay(60);}throw Error('Estado no alcanzado: '+expression);};
    const key=async(name,code,number)=>{for(const type of ['keyDown','keyUp'])await command('Input.dispatchKeyEvent',{type,key:name,code,windowsVirtualKeyCode:number,...(name==='Enter'&&type==='keyDown'?{text:'\r',unmodifiedText:'\r'}:{})});await delay(100);};
    const fixture='file:///private/tmp/psr-catalog-workspace.html';
    for(const [name,width,height,font] of [['desktop',1280,800,16],['zoom-200',640,400,16],['text-200',1280,800,32],['ipad-portrait',768,1024,16],['ipad-landscape',1024,768,16],['phone',390,844,16],['short-landscape',844,390,16]]) {
      await command('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});
      await command('Page.navigate',{url:fixture+'?scenario='+name});
      await wait(`location.search.includes('scenario=${name}')&&document.querySelector('#result')?.textContent.startsWith('PASS')`);
      await evaluate(`document.documentElement.style.fontSize='${font}px';const per=document.querySelector('.pc-pagination select');per.value='15';per.dispatchEvent(new Event('change'));`);
      await wait(`document.querySelector('.pc-pagination [role=status]')?.textContent.includes('Página 1 de 2')`);await delay(200);
      let metrics=await evaluate(`(()=>{const s=document.querySelector('.pc-scroll');return {width:innerWidth,height:innerHeight,scrollHeight:s.scrollHeight,clientHeight:s.clientHeight,scrollWidth:s.scrollWidth,clientWidth:s.clientWidth,tabIndex:s.tabIndex,maxHeight:getComputedStyle(s).maxHeight};})()`);
      if(metrics.scrollHeight>metrics.clientHeight+1) assert.equal(metrics.tabIndex,0,name+': vertical scroll must be keyboard accessible');
      if(width<640||height<=400||font===32) assert.equal(metrics.maxHeight,'none',name+': zoom/short view must use document vertical scrolling');
      if(metrics.scrollHeight>metrics.clientHeight+1) {
        await evaluate(`document.querySelector('.pc-scroll').focus()`);await key('End','End',35);
        await wait(`(()=>{const s=document.querySelector('.pc-scroll');return s.scrollTop+s.clientHeight>=s.scrollHeight-3;})()`);
      }
      await evaluate(`const s=document.querySelector('.pc-scroll');s.scrollTop=s.scrollHeight;window.scrollTo(0,document.scrollingElement.scrollHeight)`);await delay(200);
      const button=await evaluate(`(()=>{const b=[...document.querySelectorAll('.pc-pagination button')].find(b=>b.textContent==='Siguiente');const r=b.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2,top:r.top,bottom:r.bottom,disabled:b.disabled};})()`);
      assert.ok(!button.disabled&&button.top>=64&&button.bottom<=height,name+': next page must be reachable');
      await command('Input.dispatchMouseEvent',{type:'mousePressed',x:button.x,y:button.y,button:'left',clickCount:1});
      await command('Input.dispatchMouseEvent',{type:'mouseReleased',x:button.x,y:button.y,button:'left',clickCount:1});
      await wait(`document.querySelector('.pc-pagination [role=status]')?.textContent.includes('Página 2 de 2')`);
      await evaluate(`document.querySelector('.pc-pagination').scrollIntoView({block:'end'})`);await delay(150);
      const shot=await command('Page.captureScreenshot',{format:'png',captureBeyondViewport:false});await writeFile(join(output,name+'.png'),Buffer.from(shot.data,'base64'));
      results.push({name,...metrics,next_page_clicked:true});
    }
    await command('Emulation.setDeviceMetricsOverride',{width:1280,height:800,deviceScaleFactor:1,mobile:false});
    for(const [name,url] of [['workspace-regression',fixture+'?verify'],['table-regression','file://'+resolve('tests/Browser/product-catalog-table.html')]]) {
      await command('Page.navigate',{url});await delay(150);
      await wait(`document.querySelector('#result')?.textContent.match(/^(PASS|FAIL)/)`);
      const result=await evaluate(`document.querySelector('#result').textContent`);
      assert.ok(result.startsWith('PASS'),result);results.push({name,result});
    }
    await writeFile(join(output,'results.json'),JSON.stringify(results,null,2));console.log(results);
} finally {socket?.close();browser.kill('SIGTERM');await delay(500);await rm(profile,{recursive:true,force:true});}
