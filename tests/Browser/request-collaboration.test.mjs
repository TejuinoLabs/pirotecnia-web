import test from 'node:test';
import assert from 'node:assert/strict';
globalThis.window={addEventListener(){},removeEventListener(){}};
const {collaborationState}=await import('../../resources/js/request-collaboration.js');
const snapshot=revision=>({revision,reference:'SOL-PRUEBA',draft:{items:[{presentation_id:1,quantity:2,name:'Cinta decorativa'}]},original:{items:[{presentation_id:1,quantity:1}]},history:[],read_only:false,phase:'submitted'});
const deferred=()=>{let resolve,reject;const promise=new Promise((a,b)=>{resolve=a;reject=b;});return {promise,resolve,reject};};
const model=()=>Object.assign(collaborationState({endpoint:'/pedido/private/collaboration',events:'/pedido/private/events'}),{state:snapshot(1),unlocked:true,items:[{presentation_id:1,quantity:7}]});
test('remote changes preserve unsaved input and require an explicit conflict decision',async()=>{const m=model();m.editing=true;m.message='Mi motivo';m.api=async()=>snapshot(2);await m.refresh();assert.equal(m.state.revision,1);assert.equal(m.remote.revision,2);assert.equal(m.items[0].quantity,7);assert.equal(m.message,'Mi motivo');m.useRemote(true);assert.equal(m.state.revision,2);assert.equal(m.items[0].quantity,7);assert.equal(m.remote,null);});
test('choosing saved version explicitly discards capture and resets pending request',()=>{const m=model();m.remote=snapshot(3);m.message='Mi cambio';m.pendingOperation={operation_id:'pending'};m.useRemote(false);assert.equal(m.state.revision,3);assert.equal(m.items[0].quantity,2);assert.equal(m.message,'');assert.equal(m.pendingOperation,null);});
test('lost response keeps exact operation identifier for retry without sending a different action',async()=>{const m=model(),bodies=[];m.message='Comentario del cliente';m.api=async(path,method,body)=>{bodies.push(structuredClone(body));if(bodies.length===1)throw new TypeError('network');return snapshot(2);};await m.save('comment');assert.ok(m.pendingOperation);const operation=m.pendingOperation.operation_id;m.discardPending();assert.equal(m.pendingOperation.operation_id,operation);await m.save('accept');assert.deepEqual(bodies[0],bodies[1]);assert.equal(bodies[1].action,'comment');assert.equal(m.pendingOperation,null);assert.equal(m.state.revision,2);});
test('stale GET response cannot overwrite a successfully saved newer revision',async()=>{const m=model(),old=deferred();m.api=(path,method)=>method==='POST'?Promise.resolve(snapshot(3)):old.promise;const reading=m.refresh();m.message='Nueva propuesta';await m.save('comment');old.resolve(snapshot(1));await reading;assert.equal(m.state.revision,3);});
test('slower updates and responses after destruction cannot replace current state',async()=>{const m=model(),first=deferred(),second=deferred();let n=0;m.api=()=>++n===1?first.promise:second.promise;const a=m.refresh(),b=m.refresh();second.resolve(snapshot(4));await b;first.resolve(snapshot(2));await a;assert.equal(m.state.revision,4);m.api=async()=>snapshot(5);m.destroy();await m.refresh();assert.equal(m.state.revision,4);});
test('permission loss locks the request without clearing unsaved capture',async()=>{const m=model();m.editing=true;m.message='Mi comentario';m.api=async()=>{const e=Error('Verifica el acceso');e.status=403;throw e;};await m.refresh();assert.equal(m.unlocked,false);assert.equal(m.message,'Mi comentario');assert.equal(m.items[0].quantity,7);});
test('concurrent save calls are serialized and carry exact revision and presentation',async()=>{const m=model(),response=deferred();let calls=0,body;m.editing=true;m.message='Cambiar cantidad';m.api=async(path,method,payload)=>{calls++;body=payload;return response.promise;};const saving=m.save('propose');await m.save('propose');assert.equal(calls,1);assert.equal(body.revision,1);assert.deepEqual(body.items,[{presentation_id:1,quantity:7}]);response.resolve(snapshot(2));await saving;assert.equal(m.saving,false);});
test('notification denial is handled with visual guidance',async()=>{await import('../../resources/js/request-attention.js');const m=window.requestAttention(1);const previous=globalThis.Notification;try{delete globalThis.Notification;await m.enablePush();assert.match(m.error,/no admite/);globalThis.Notification={requestPermission:async()=> 'denied'};await m.enablePush();assert.equal(m.push,false);assert.match(m.error,/No se concedió/);}finally{if(previous===undefined)delete globalThis.Notification;else globalThis.Notification=previous;}});
test('visible tabs share an exclusive announcement claim and reconnect does not repeat it',async()=>{
    await import('../../resources/js/request-attention.js');
    const saved={navigator:globalThis.navigator,document:globalThis.document,localStorage:globalThis.localStorage,Notification:globalThis.Notification};
    const values=new Map();let count=0,lock=Promise.resolve();
    try{
        Object.defineProperty(globalThis,'navigator',{configurable:true,value:{locks:{request:(key,fn)=>{const next=lock.then(fn);lock=next.catch(()=>{});return next;}}}});
        globalThis.document={visibilityState:'visible',querySelector:()=>null};
        globalThis.localStorage={getItem:k=>values.get(k)||null,setItem:(k,v)=>values.set(k,v)};
        globalThis.Notification=class{static permission='granted';constructor(){count++;}};
        const a=window.requestAttention(42),b=window.requestAttention(42);a.initialized=b.initialized=true;a.push=b.push=true;
        const rows=[{id:'one',reference:'SOL-01',title:'Nueva solicitud',read_at:null}];
        await Promise.all([a.announce(rows),b.announce(rows)]);await a.announce(rows);assert.equal(count,1);
        document.visibilityState='hidden';await a.announce([{...rows[0],id:'two'}]);
        document.visibilityState='visible';await b.announce([{...rows[0],id:'two'}]);assert.equal(count,2);
    }finally{for(const [k,v]of Object.entries(saved)){if(k==='navigator')Object.defineProperty(globalThis,k,{configurable:true,value:v});else if(v===undefined)delete globalThis[k];else globalThis[k]=v;}}
});
test('a failed event connection falls back to polling and reconciles before resubscribing',async()=>{
    const previous={EventSource:globalThis.EventSource,setTimeout:globalThis.setTimeout,clearTimeout:globalThis.clearTimeout};let callback;const sources=[];
    try{
        globalThis.EventSource=class{constructor(){this.readyState=1;this.closed=false;sources.push(this);}addEventListener(){}close(){this.closed=true;}};
        globalThis.setTimeout=fn=>{callback=fn;return 1;};globalThis.clearTimeout=()=>{};
        const m=model();m.api=async()=>snapshot(2);m.subscribe();sources[0].readyState=2;sources[0].onerror();assert.equal(m.connected,false);assert.equal(sources[0].closed,true);assert.equal(typeof callback,'function');
        await callback();assert.equal(m.state.revision,2);assert.equal(m.connected,true);assert.equal(sources.length,2);m.destroy();assert.equal(sources[1].closed,true);
    }finally{for(const [k,v]of Object.entries(previous)){if(v===undefined)delete globalThis[k];else globalThis[k]=v;}}
});
test('private-link access loads the request without automatically sending an email code',async()=>{const m=collaborationState({endpoint:'/pedido/private/collaboration',events:'/pedido/private/events',linkAccess:true});const calls=[];m.api=async(path,method)=>{calls.push({path,method});return snapshot(1);};m.subscribe=()=>{};await m.init();assert.equal(m.unlocked,true);assert.equal(m.state.revision,1);assert.equal(m.emailVerified,false);assert.ok(calls.every(c=>!c.path.includes('challenge')&&!c.path.includes('verify')));m.destroy();});
test('optional code errors stay inside verification and do not block private-link access',async()=>{const m=model();m.verificationCode='000000';m.api=async()=>{const e=Error('El código no es válido');e.status=422;throw e;};await m.verify();assert.equal(m.unlocked,true);assert.equal(m.error,'');assert.match(m.verificationError,/no es válido/);assert.equal(m.emailVerified,false);m.destroy();});
