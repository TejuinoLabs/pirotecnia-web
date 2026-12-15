import test from 'node:test';
import assert from 'node:assert/strict';
import { createLiveSearch } from '../../resources/js/live-search.js';
const deferred = () => { let resolve, reject; const promise = new Promise((a,b) => {resolve=a; reject=b;}); return {promise,resolve,reject}; };
const clock = () => { let id=0; const timers=new Map(); return {setTimer:f=>{timers.set(++id,f);return id;},clearTimer:i=>timers.delete(i),tick:()=>{for(const [i,f] of timers){timers.delete(i);f();}},size:()=>timers.size}; };
const flush = () => new Promise(resolve => setImmediate(resolve));

test('typing coalesces requests and clearing searches the complete catalog', async () => {
 const timers=clock(), calls=[], results=[];
 const search=createLiveSearch({...timers,request:async q=>{calls.push(q);return q;},apply:r=>results.push(r)});
 search.schedule('C');search.schedule('Co');search.schedule('Cometa');
 assert.equal(timers.size(),1);assert.deepEqual(calls,[]);timers.tick();await flush();
 assert.deepEqual(calls,['Cometa']);assert.deepEqual(results,['Cometa']);
 search.schedule('');timers.tick();await flush();assert.deepEqual(results,['Cometa','']);
});
test('an old response cannot render even while a new query is waiting for debounce', async () => {
 const timers=clock(), old=deferred(), results=[], states=[];
 const search=createLiveSearch({...timers,request:q=>q==='old'?old.promise:Promise.resolve(q),apply:r=>results.push(r),busy:b=>states.push(b)});
 const pending=search.run('old');search.schedule('new');old.resolve('old');await pending;
 assert.deepEqual(results,[]);assert.equal(states.at(-1),true);
 timers.tick();await flush();assert.deepEqual(results,['new']);assert.equal(states.at(-1),false);
});
test('older success and errors cannot overwrite a newer success', async () => {
 const old=deferred(), errors=[], results=[];
 const search=createLiveSearch({request:q=>q==='old'?old.promise:Promise.resolve(q),apply:r=>results.push(r),error:e=>errors.push(e.message)});
 const pending=search.run('old');await search.run('new');old.reject(new Error('obsolete'));await pending;
 assert.deepEqual(results,['new']);assert.deepEqual(errors,[]);
});
test('Enter runs immediately and cancels the queued duplicate', async () => {
 const timers=clock(),calls=[];
 const search=createLiveSearch({...timers,request:async q=>calls.push(q),apply:()=>{}});
 search.schedule('REF-1');await search.run('REF-1');timers.tick();await flush();assert.deepEqual(calls,['REF-1']);
});
test('current errors are visible and a later search recovers', async () => {
 const errors=[],results=[];const search=createLiveSearch({request:async q=>{if(q==='bad')throw Error('Sin conexión');return q;},apply:r=>results.push(r),error:e=>errors.push(e.message)});
 assert.equal(await search.run('bad'),false);assert.equal(await search.run('good'),true);
 assert.deepEqual(errors,['Sin conexión']);assert.deepEqual(results,['good']);
});
test('disposing prevents timers and in-flight results from touching a replaced view', async () => {
 const timers=clock(),old=deferred(),results=[];
 const search=createLiveSearch({...timers,request:()=>old.promise,apply:r=>results.push(r)});
 const pending=search.run('old');search.schedule('new');search.dispose();timers.tick();old.resolve('old');await pending;
 assert.deepEqual(results,[]);assert.equal(timers.size(),0);assert.equal(await search.run('ignored'),false);
});
test('typing and disposal abort the previous transport without changing focus ownership',async()=>{const timers=clock(),old=deferred(),signals=[];const search=createLiveSearch({...timers,request:(q,{signal})=>{signals.push(signal);return old.promise;},apply:()=>{}});const p=search.run('primero');search.schedule('segundo');assert.equal(signals[0].aborted,true);search.dispose();old.resolve('primero');assert.equal(await p,false);});
