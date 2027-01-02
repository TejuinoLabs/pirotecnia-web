import {test} from 'node:test';
import assert from 'node:assert/strict';
import {mountResource} from '../../resources/js/media-viewer/player.js';
class Element extends EventTarget{
 constructor(tag){super();this.tagName=tag.toUpperCase();this.children=[];this.attributes={};this.paused=true;}
 append(node){this.children.push(node);}
 replaceChildren(...nodes){this.children=nodes;}
 remove(){this.removed=true;}
 setAttribute(k,v){this.attributes[k]=v;}
 removeAttribute(k){delete this.attributes[k];if(k==='src')this.src='';}
 focus(){}
 play(){this.paused=false;return Promise.resolve();}
 pause(){this.paused=true;}
 load(){this.released=true;}
}
const doc=new EventTarget();doc.createElement=tag=>new Element(tag);globalThis.document=doc;
const fire=(el,event)=>el.dispatchEvent(new Event(event));
const video={id:'synthetic',kind:'video',title:'Video',available:true,video:{provider:'file',url:'/video',embed:'/video'}};
test('no native player or network source is created before explicit play',()=>{
 const target=new Element('div'),states=[];const stage=mountResource(target,video,{state:s=>states.push(s),dimensions:()=>{}});
 assert.equal(target.children.length,1);assert.equal(target.children[0].tagName,'BUTTON');assert.deepEqual(states,['initial']);stage.dispose();
});
test('metadata resolves the real dimensions and disposal stops playback and releases the source',()=>{
 const target=new Element('div'),dimensions=[];const stage=mountResource(target,video,{state:()=>{},dimensions:(...args)=>dimensions.push(args)});fire(target.children[0],'click');const player=target.children[0];player.videoWidth=360;player.videoHeight=640;player.duration=3;fire(player,'loadedmetadata');assert.deepEqual(dimensions,[[360,640,3]]);assert.equal(player.playsInline,true);assert.equal(player.controls,true);
 stage.dispose();assert.equal(player.paused,true);assert.equal(player.src,'');assert.equal(player.released,true);assert.deepEqual(target.children,[]);fire(player,'loadedmetadata');assert.equal(dimensions.length,1);
});
test('late waiting/canplay events cannot replace a playback integrity error with an empty loading stage',()=>{
 const target=new Element('div'),states=[],stage=mountResource(target,video,{state:s=>states.push(s),dimensions:()=>{}});fire(target.children[0],'click');const player=target.children[0];player.error={code:4};fire(player,'error');fire(player,'waiting');fire(player,'canplay');assert.equal(states.at(-1),'error');stage.dispose();
});
test('external sharing providers never create an iframe or autoplay',()=>{
 const target=new Element('div'),states=[],stage=mountResource(target,{...video,video:{provider:'external',url:'https://photos.app.goo.gl/abcdefghijk'}},{state:s=>states.push(s),dimensions:()=>{}});assert.equal(target.children.length,1);assert.equal(target.children[0].tagName,'P');assert.deepEqual(states,['external']);stage.dispose();
});
test('closed iframe players are detached and cannot update state later',()=>{
 const target=new Element('div'),states=[],stage=mountResource(target,{...video,video:{provider:'youtube',url:'https://www.youtube.com/watch?v=abcdefghijk',embed:'https://www.youtube-nocookie.com/embed/abcdefghijk'}},{state:s=>states.push(s),dimensions:()=>{}});fire(target.children[0],'click');const frame=target.children[0];assert.equal(frame.tagName,'IFRAME');assert.ok(frame.attributes.sandbox.includes('allow-scripts'));stage.dispose();fire(frame,'load');assert.equal(states.at(-1),'loading');assert.equal(frame.src,'');assert.deepEqual(target.children,[]);
});
