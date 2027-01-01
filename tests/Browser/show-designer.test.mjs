import test from 'node:test';
import assert from 'node:assert/strict';
import {ShowClock,EffectCache,frameAt,localToWorld,worldToLocal} from '../../resources/js/show-designer/engine.js';
import {ShowState} from '../../resources/js/show-designer/state.js';
import {DraftSession} from '../../resources/js/show-designer/persistence.js';
import {assertVisual} from '../../resources/js/show-designer/validation.js';
const document=()=>({name:'Prueba',event_id:null,package_id:null,status:'draft',duration_ms:5000,settings:{width:1600,height:900,background:'#080d20',horizon:.85,grid:true,snap:true,grid_step:.025,time_snap_ms:100,zoom:1,pan_x:0,pan_y:0,timeline_zoom:60,loop:false},tracks:[{id:'track',name:'Pista',position:0,color:'#d90083'}],items:[]});
const item=(id='a')=>({id,track_id:'track',effect_id:1,name:'Instancia',start_ms:100,duration_ms:1000,x:.4,y:.8,rotation:0,scale:1,opacity:1,anchor_x:.5,anchor_y:1,z_index:0,visible:true,locked:false,flip_x:false,group_id:null});
test('overlapping preloads share decoded resources and enforce the memory budget after eviction',async()=>{
 const previous=globalThis.Image;globalThis.Image=class{async decode(){}};
 try{
  let calls=0;const cache=new EffectCache(async()=>{calls++;await Promise.resolve();return {atlases:['atlas'],frames:[{atlas:0,x:0,y:0,width:10,height:10}]};},{limit:600});
  await Promise.all([cache.preload([1,1]),cache.preload([1])]);assert.equal(calls,1);assert.equal(cache.bytes,400);
  await cache.preload([2]);assert.equal(calls,2);assert.equal(cache.get(1),undefined);assert.equal(cache.bytes,400);
  await assert.rejects(cache.preload([1,2]),/memoria/);assert.equal(cache.bytes,400);assert.equal(cache.get(1),undefined);
  await cache.preload([1]);assert.equal(cache.bytes,400);assert.equal(cache.get(2),undefined);
 }finally{if(previous===undefined)delete globalThis.Image;else globalThis.Image=previous;}
});
test('central clock pauses, resumes, stops, loops and changes preview speed without wall-clock drift',()=>{
 let now=0,pending=null;const clock=new ShowClock({duration:1000,now:()=>now,raf:fn=>(pending=fn,1),cancel:()=>pending=null});
 clock.play();now=200;pending(now);assert.equal(clock.time,200);now=250;clock.pause();assert.equal(clock.time,250);now=800;assert.equal(clock.time,250);clock.play();now=900;pending(now);assert.equal(clock.time,350);clock.setSpeed(2);now=1000;pending(now);assert.equal(clock.time,550);clock.seek(950);clock.loop=true;now=1050;pending(now);assert.equal(clock.time,50);clock.stop();assert.equal(clock.time,0);assert.equal(clock.playing,false);
});
test('simultaneous clips use one playhead and seeking deterministically selects the same frame',()=>{
 const effect={duration_ms:200,frames:[{start_ms:0,duration_ms:80},{start_ms:80,duration_ms:120}]},a=item(),b=item('b');
 assert.equal(frameAt(effect,a,99),null);assert.equal(frameAt(effect,a,180),effect.frames[1]);assert.equal(frameAt(effect,b,180),effect.frames[1]);assert.equal(frameAt(effect,a,300),effect.frames[0]);assert.equal(frameAt(effect,a,1100),null);assert.equal(frameAt(effect,{...a,visible:false},200),null);
});
test('rotation and horizontal reflection preserve the independent origin and invert correctly',()=>{
 const effect={width:320,height:320},i={...item(),rotation:43,scale:1.7,flip_x:true},s=document().settings;
 const anchor=localToWorld(i,effect,160,320,s);assert.equal(anchor.x,i.x*s.width);assert.equal(anchor.y,i.y*s.height);
 const p=localToWorld(i,effect,28,51,s),q=worldToLocal(i,effect,p.x,p.y,s);assert.ok(Math.abs(q.x-28)<1e-9);assert.ok(Math.abs(q.y-51)<1e-9);
});
test('undo redo and atomic failed edits preserve properties',()=>{
 const doc=document();doc.items=[item()];const state=new ShowState(doc);state.change(d=>d.items[0].rotation=28);state.undo();assert.equal(state.document.items[0].rotation,0);state.redo();assert.equal(state.document.items[0].rotation,28);
 assert.throws(()=>state.change(d=>{d.items[0].x=1;throw Error('invalid');}));assert.equal(state.document.items[0].x,.4);
});
test('copy paste duplication and groups receive fresh identifiers and remain within the simulation',()=>{
 const doc=document();doc.items=[item(),{...item('b'),x:.6}];const state=new ShowState(doc);state.selection=['a','b'];state.group();assert.equal(doc.items[0].group_id,null);assert.equal(state.document.items[0].group_id,state.document.items[1].group_id);state.copy();state.paste(100,0);assert.equal(state.document.items.length,4);assert.notEqual(state.document.items[0].id,state.document.items[2].id);assert.notEqual(state.document.items[0].group_id,state.document.items[2].group_id);assert.equal(state.document.items[2].start_ms,200);
});
test('locked instances resist movement and removal while multi-selection moves as one group',()=>{
 const doc=document();doc.items=[item(),{...item('b'),x:.7,locked:true}];const state=new ShowState(doc);state.selection=['a','b'];state.change(()=>state.move(.9,0));assert.equal(state.document.items[0].x,1);assert.equal(state.document.items[1].x,.7);state.remove();assert.deepEqual(state.document.items.map(i=>i.id),['b']);
});
test('spacing, centering and reflection preserve normalized units',()=>{
 const doc=document();doc.items=[item(),{...item('b'),x:.8}];const state=new ShowState(doc);state.selection=['a','b'];state.arrange('gap',160);assert.ok(Math.abs(state.document.items[1].x-state.document.items[0].x-.1)<1e-9);state.arrange('center');assert.ok(Math.abs((state.document.items[0].x+state.document.items[1].x)/2-.5)<1e-9);state.arrange('mirror');assert.equal(state.document.items[0].flip_x,true);
});
test('invalid grid steps and nonfinite properties cannot enter the renderer',()=>{
 const doc=document();assertVisual(doc);doc.settings.grid_step=0;assert.throws(()=>assertVisual(doc));doc.settings.grid_step=.025;doc.items=[{...item(),rotation:Infinity}];assert.throws(()=>assertVisual(doc));
});
test('a lost save response persists a frozen request and retries the exact same body after reload',async()=>{
 const map=new Map(),storage={getItem:k=>map.get(k),setItem:(k,v)=>map.set(k,v),removeItem:k=>map.delete(k)},doc=document(),bodies=[];let fail=true;
 const api=async(path,method,body)=>{bodies.push(JSON.stringify(body));if(fail)throw Error('network');return {id:1,revision:2,document:body.document};};
 const session=new DraftSession(api,storage,'draft',{id:1,revision:1,document:doc});doc.name='Cambio';await assert.rejects(session.save(()=>doc));assert.ok(session.pending);const next=new DraftSession(api,storage,'draft',{id:1,revision:1,document:document()});const recovered=next.recover();assert.equal(recovered.name,'Cambio');fail=false;await next.save(()=>recovered);assert.equal(bodies[0],bodies[1]);assert.equal(next.pending,null);assert.equal(next.revision,2);assert.equal(next.dirty(recovered),false);
});
test('edits made while saving remain dirty for a subsequent revision',async()=>{
 const storage={setItem(){},getItem(){return null},removeItem(){}},doc=document();let resolve;
 const session=new DraftSession(()=>new Promise(ok=>resolve=ok),storage,'draft',{id:1,revision:1,document:doc});doc.name='Primero';const saving=session.save(()=>doc);doc.name='Segundo';resolve({revision:2});await saving;assert.equal(session.dirty(doc),true);assert.equal(session.lastSaved.includes('Primero'),true);
});
