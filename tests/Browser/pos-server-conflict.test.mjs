// Two isolated browser contexts; requires the disposable seed-pos-accounts.php fixture.
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp,readFile,rm,writeFile,mkdir} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';
const manifest=process.argv[2];
assert.ok(manifest?.startsWith('/private/tmp/psr-access-phase2-'));
const fixture=JSON.parse(await readFile(manifest,'utf8'));
const origin='http://127.0.0.1:8804';
const output='/private/tmp/psr-server-conflict';
await mkdir(output,{recursive:true});
const profile=await mkdtemp(join(tmpdir(),'psr-server-conflict-'));
const browser=spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',['--headless','--disable-background-networking','--no-first-run','--no-default-browser-check','--disable-extensions','--password-store=basic','--use-mock-keychain','--remote-debugging-port=0',`--user-data-dir=${profile}`,'about:blank'],{stdio:'ignore'});
const sockets=[];
const pos='window.Alpine.$data(document.querySelector(".pos"))';
try {
 let port;
 for(let i=0;i<100;i++){try{port=(await readFile(join(profile,'DevToolsActivePort'),'utf8')).split('\n')[0];break;}catch{await delay(100);}}
 assert.ok(port,'Chrome did not start');
 async function connect(id){
  const targets=await(await fetch(`http://127.0.0.1:${port}/json/list`)).json();
  const endpoint = id === '__browser__' ? (await(await fetch(`http://127.0.0.1:${port}/json/version`)).json()).webSocketDebuggerUrl : targets.find(t=>id?t.id===id:t.type==='page').webSocketDebuggerUrl;
  const socket=new WebSocket(endpoint);sockets.push(socket);
  await new Promise((ok,fail)=>{socket.addEventListener('open',ok,{once:true});socket.addEventListener('error',fail,{once:true});});
  let serial=0;const pending=new Map();
  socket.addEventListener('message',event=>{const m=JSON.parse(event.data),p=pending.get(m.id);if(!p)return;clearTimeout(p.timer);pending.delete(m.id);m.error?p.fail(Error(m.error.message)):p.ok(m.result);});
  const command=(method,params={})=>new Promise((ok,fail)=>{const id=++serial,timer=setTimeout(()=>{pending.delete(id);fail(Error(method+' timed out'));},30000);pending.set(id,{ok,fail,timer});socket.send(JSON.stringify({id,method,params}));});
  const evaluate=async expression=>{const r=await command('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});assert.ok(!r.exceptionDetails,r.exceptionDetails?.exception?.description);return r.result.value;};
  const wait=async expression=>{for(let i=0;i<200;i++){if(await evaluate(expression))return;await delay(100);}throw Error('Timed out: '+expression+' '+await evaluate('document.body.innerText.slice(0,300)'));};
  if(id !== '__browser__') await command('Page.enable');
  const go=async path=>{await command('Page.navigate',{url:origin+path});await wait('document.readyState==="complete"');};
  async function enter(){await go('/login');await wait('!!document.querySelector("#email")');await evaluate(`document.querySelector('#email').value=${JSON.stringify(fixture.admin.email)};document.querySelector('#password').value=${JSON.stringify(fixture.admin.password)};document.querySelector('form').requestSubmit()`);await wait('location.pathname!=="/login"');await go('/cashier');await wait(`window.Alpine && document.querySelector('.pos') && ${pos}.draftReady && !${pos}.busy && !${pos}.catalogLoading && ${pos}.activeAccountUuid && !${pos}.accountCreating`);}
  return {command,evaluate,wait,enter};
 }
 const A=await connect();
 const control=await connect('__browser__');
 const context=(await control.command('Target.createBrowserContext')).browserContextId;
 const target=(await control.command('Target.createTarget',{url:'about:blank',browserContextId:context})).targetId;
 const B=await connect(target);
 await A.enter();await A.evaluate(`${pos}.newAccount()`);await A.wait(`!${pos}.accountCreating && !${pos}.accountLoading`);
 const product=(await A.evaluate(`${pos}.api('/context?q=HYBRID-TEST&location_id=${fixture.phase5.matriz}')`)).data.products.data.find(p=>p.id===fixture.hybrid.product);
 assert.ok(product,'Synthetic product available');
 await A.evaluate(`${pos}.form.warehouse_location_id=${fixture.phase5.matriz};${pos}.add(${JSON.stringify(product)},1);`);
 await A.evaluate(`${pos}.flushDraft(true)`);
 const uuid=await A.evaluate(`${pos}.activeAccountUuid`);
 await B.enter();await B.evaluate(`${pos}.selectAccount(${JSON.stringify(uuid)})`);await B.wait(`!${pos}.accountLoading && ${pos}.form.items.length===1`);
 // Stop background saves temporarily so the documented ordering is deterministic.
 await B.evaluate(`window.queueDraftSaveOriginal=${pos}.queueDraftSave;${pos}.queueDraftSave=()=>{};`);
 await A.evaluate(`${pos}.form.discounts={total:[{type:'amount',value:'10.00'}]}`);await A.evaluate(`${pos}.flushDraft(true)`);
 await B.evaluate(`${pos}.editPrice(${pos}.form.items[0])`);await B.wait(`${pos}.$refs.priceDialog.open`);
 await B.evaluate(`${pos}.priceInput='120.00';${pos}.confirmPrice(false)`);
 await B.evaluate(`${pos}.flushDraft(true).catch(()=>{})`);await B.wait(`${pos}.accountConflict`);
 if(process.argv.includes('--reload')){await B.evaluate(`${pos}.protectPosState()`);await B.command('Page.navigate',{url:origin+'/cashier'});await B.wait(`window.Alpine && document.querySelector('.pos') && ${pos}.draftReady && !${pos}.busy && ${pos}.activeAccountUuid===${JSON.stringify(uuid)} && (${pos}.accountConflict || ${pos}.posLegacyConflict)`);}
 if(process.argv.includes('--recovery')){
  await B.evaluate(`${pos}.protectPosState()`);await B.evaluate(`${pos}.inspectPosRecovery()`);await B.wait(`${pos}.$refs.posRecoveryDialog.open`);await B.evaluate(`${pos}.useServerPosRecovery()`);
 }else{
  await B.evaluate(`${pos}.resolveAccountConflict()`);await B.wait(`${pos}.$refs.accountConflictDialog.open`);await B.evaluate(`${pos}.useServerAccountVersion()`);
 }
 const locks=await B.evaluate(`({locked:${pos}.locked,busy:${pos}.busy,priceDraft:!!${pos}.priceDraft,captureDraft:!!${pos}.captureDraft,ready:${pos}.draftReady,recovery:${pos}.recoveryRequired,pending:!!${pos}.pending,editable:${pos}.accountEditable,conflict:${pos}.accountConflict,legacyConflict:${pos}.posLegacyConflict,sync:${pos}.visualSync().key,error:${pos}.accountError,priceError:${pos}.priceError,dialogs:[...document.querySelectorAll('dialog[open]')].map(d=>d.getAttribute('x-ref'))})`);
 await writeFile(join(output,'result.json'),JSON.stringify(locks,null,2));
 console.log(JSON.stringify(locks));assert.equal(locks.locked,false,'Cart editable after server choice');assert.equal(locks.legacyConflict,false,'Recovery conflict cleared');assert.notEqual(locks.sync,'conflict','No stale conflict badge');assert.deepEqual(locks.dialogs,[],'Server resolution closes its dialog');
 if(process.argv.includes('--recovery')){await B.evaluate(`${pos}.inspectPosRecovery()`);await B.wait(`${pos}.$refs.posRecoveryDialog.open`);assert.equal(await B.evaluate(`${pos}.posRecovery.revision===${pos}.draftRevision`),true,'Next recovery uses the reconciled revision');await B.evaluate(`${pos}.closeDialog('posRecoveryDialog')`);}
 await B.evaluate(`${pos}.editPrice(${pos}.form.items[0])`);await B.wait(`${pos}.$refs.priceDialog.open`);
 await B.evaluate(`${pos}.priceInput='130.00';${pos}.confirmPrice(false)`);
 await B.evaluate(`${pos}.flushDraft(true)`);
 const remote=(await B.evaluate(`${pos}.api('/accounts/${uuid}')`)).data;
 assert.equal(remote.items[0].unit_price,'130.00');
 assert.ok(remote.discounts.total.length,'Remote discount retained');
 console.log('PASS: two browser contexts can resolve to server and continue price edits');
} finally {for(const socket of sockets)socket.close();browser.kill();await rm(profile,{recursive:true,force:true,maxRetries:10,retryDelay:100});}
