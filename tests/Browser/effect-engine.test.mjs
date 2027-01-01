import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {particleFrame} from '../../resources/js/show-designer/effects/particles.js';
import {synthesize,editAudio,decodePcmWav,encodeWav,waveform,SAMPLE_RATE} from '../../resources/js/show-designer/effects/audio-dsp.js';
import {audioVoices,ShowAudio,mixResourceAudio} from '../../resources/js/show-designer/effects/show-audio.js';
import {EffectCache} from '../../resources/js/show-designer/engine.js';
import {pngArchive,crc32} from '../../resources/js/show-designer/effects/zip.js';
const catalog=JSON.parse(await readFile(new URL('../../resources/show-effects/constructor-presets.json',import.meta.url),'utf8'));
const edits=duration=>({...catalog.audio_edit_defaults,trim_end_ms:duration});
const cacheOf=effects=>({get:id=>effects.find(e=>e.id===Number(id))});
test('all 16 editable visual presets seek deterministically and stay inside the particle budget',()=>{
 assert.equal(Object.keys(catalog.visual_presets).length,16);
 for(const [key,preset]of Object.entries(catalog.visual_presets)){const config={...catalog.visual_defaults,...preset.parameters};const first=particleFrame(config,config.duration_ms*.55);particleFrame(config,100);const repeat=particleFrame(config,config.duration_ms*.55);assert.deepEqual(repeat,first,key);assert.ok(first.length>0&&first.length<=600*9,key);assert.ok(first.every(p=>[p.x,p.y,p.size,p.alpha].every(Number.isFinite)),key);}
 const c=catalog.visual_defaults;assert.notDeepEqual(particleFrame(c,1500),particleFrame({...c,seed:c.seed+1},1500));assert.throws(()=>particleFrame({...c,particle_count:1e9},1000));
});
test('intervals, repetitions and pixel quantization are reproducible',()=>{
 const c={...catalog.visual_defaults,repetitions:2,interval_ms:500,pixel_size:3};assert.deepEqual(particleFrame(c,3200),[]);assert.deepEqual(particleFrame(c,1500),particleFrame(c,5000));assert.ok(particleFrame(c,1500).every(p=>p.x%3===0&&p.y%3===0));
});
test('all eight synthesized presets are seeded, finite and digitally bounded',()=>{
 for(const preset of Object.values(catalog.sound_presets)){const c={...catalog.sound_defaults,...preset.parameters};const a=synthesize(c),b=synthesize(c);assert.deepEqual(a.samples,b.samples);assert.ok(a.samples.some(n=>Math.abs(n)>.0001));assert.ok(a.samples.every(n=>Number.isFinite(n)&&Math.abs(n)<=1));}
 assert.throws(()=>synthesize({...catalog.sound_defaults,duration_ms:1e9}));
});
test('audio editing retains the original and applies trim, fades, pitch, speed, repeat and mute',()=>{
 const original=synthesize({...catalog.sound_defaults,...catalog.sound_presets.whistle.parameters}),before=original.samples.slice();
 const e={...edits(1800),trim_start_ms:100,trim_end_ms:1500,speed:2,pitch_semitones:4,repeats:2,fade_in_ms:50,fade_out_ms:80,normalize:true,gain:.8};const changed=editAudio(original,e);assert.equal(changed.samples.length,Math.round(1.4*SAMPLE_RATE));assert.deepEqual(original.samples,before);assert.ok(changed.samples.every(n=>Number.isFinite(n)&&Math.abs(n)<=1));assert.equal(changed.samples[0],0);assert.equal(changed.samples.at(-1),0);
 const muted=editAudio(original,{...edits(1800),muted:true});assert.ok(muted.samples.every(n=>n===0));assert.throws(()=>editAudio(original,{...e,repeats:1000}));
});
test('WAV export is PCM16 mono and round-trips with bounded quantization error',()=>{
 const audio=synthesize({...catalog.sound_defaults,duration_ms:200}),wav=encodeWav(audio),decoded=decodePcmWav(wav);assert.equal(decoded.sampleRate,SAMPLE_RATE);assert.equal(decoded.samples.length,audio.samples.length);assert.ok(decoded.samples.every((n,i)=>Math.abs(n-audio.samples[i])<.0001));assert.equal(waveform(decoded).length,256);assert.throws(()=>decodePcmWav(new ArrayBuffer(10)));
});
test('nested audiovisual voices follow layer offsets, repetition and mute independently of visual visibility',()=>{
 const sound={id:1,kind:'synth',duration_ms:1000,sound:{samples:new Float32Array(22050).fill(.4),sampleRate:SAMPLE_RATE}};
 const combined={id:2,kind:'composition',duration_ms:2500,layers:[{id:'layer',resource_id:1,start_ms:500,duration_ms:2000,gain:.5,muted:false,active:true,loop:true}]};
 const cache=cacheOf([sound,combined]),items=[{id:'instance',effect_id:2,start_ms:200,duration_ms:5000,gain:.8,muted:false,visible:false}];
 let voices=audioVoices(items,cache,900).voices;assert.equal(voices[0].start,700);assert.equal(voices[0].end,1700);assert.equal(voices[0].gain,.4);voices=audioVoices(items,cache,1800).voices;assert.equal(voices[0].start,1700);assert.equal(audioVoices([{...items[0],muted:true}],cache,900).voices.length,0);
 combined.layers[0].muted=true;assert.equal(audioVoices(items,cache,900).voices.length,0);
});
test('large mixes expose a voice limit and offline mixing remains bounded',()=>{
 const sound={id:1,kind:'synth',duration_ms:200,sound:{samples:new Float32Array(4410).fill(.8),sampleRate:SAMPLE_RATE}};
 const cache=cacheOf([sound]),items=Array.from({length:80},(_,i)=>({id:String(i),effect_id:1,start_ms:0,duration_ms:200,gain:1}));const result=audioVoices(items,cache,10);assert.equal(result.voices.length,64);assert.equal(result.limited,true);const mixed=mixResourceAudio(sound,cache,200);assert.equal(mixed.samples.length,4410);assert.ok(mixed.samples.every(n=>Math.abs(n)<=1));
});
function audioContext(){const created=[];const parameter=()=>({value:0,targets:[],setTargetAtTime(value){this.value=value;this.targets.push(value);}});const node=()=>({connect(){},disconnect(){}});const context={currentTime:0,state:'running',destination:{},async resume(){},async close(){this.state='closed';},createGain:()=>({...node(),gain:parameter()}),createDynamicsCompressor:()=>({...node(),threshold:parameter(),knee:parameter(),ratio:parameter(),attack:parameter(),release:parameter()}),createBuffer:(channels,length,rate)=>({duration:length/rate,copyToChannel(){}}),createBufferSource(){const source={...node(),playbackRate:parameter(),calls:[],stops:0,start(...args){this.calls.push(args);},stop(){this.stops++;}};created.push(source);return source;}};return {context,created};}
test('pause, seek and speed changes stop prior sources and resume from the central clock offset without duplicates',async()=>{
 const {context,created}=audioContext(),effect={id:1,duration_ms:1000,sound:{samples:new Float32Array(22050),sampleRate:SAMPLE_RATE}},audio=new ShowAudio(cacheOf([effect]),{contextFactory:()=>context}),items=[{id:'a',effect_id:1,start_ms:0,duration_ms:1000,gain:1,muted:false}];
 await audio.enable();audio.sync(items,300,true,1);assert.equal(created.length,1);assert.equal(created[0].calls[0][1],.3);context.currentTime=.02;audio.sync(items,320,true,1);assert.equal(created.length,1);audio.sync(items,320,false,1);assert.equal(created[0].stops,1);assert.equal(audio.sources.size,0);
 context.currentTime=.5;audio.sync(items,320,true,1);assert.equal(created.length,2);assert.equal(created[1].calls[0][1],.32);audio.refresh(items,800,true,1);assert.equal(created[1].stops,1);assert.equal(created.at(-1).calls[0][1],.8);audio.sync(items,800,true,.5);assert.equal(created.at(-1).playbackRate.value,.5);const count=created.length;audio.muted=true;audio.sync(items,800,true,.5);assert.equal(created.length,count);assert.equal(audio.master.gain.value,0);audio.destroy();assert.equal(context.state,'closed');assert.equal(audio.sources.size,0);
});
test('PNG ZIP output has standard local/central headers and deterministic checksums',async()=>{
 assert.equal(crc32(new TextEncoder().encode('123456789')),0xcbf43926);const zip=await pngArchive([{name:'frame-0000.png',bytes:new Uint8Array([1,2,3])}]).arrayBuffer(),v=new DataView(zip);assert.equal(v.getUint32(0,true),0x04034b50);assert.equal(v.getUint32(zip.byteLength-22,true),0x06054b50);assert.equal(v.getUint16(zip.byteLength-12,true),1);
});

test('the shared cache resolves repeated children once and rejects cycles',async()=>{
 let calls=0;const child={id:1,kind:'procedural',definition:catalog.visual_defaults,atlases:[],frames:[]},composition={id:2,kind:'composition',atlases:[],frames:[],layers:[{resource_id:1},{resource_id:1}]};
 const cache=new EffectCache(async path=>{calls++;return path.endsWith('/2')?composition:child;});await cache.preload([2]);assert.equal(calls,2);assert.ok(cache.get(1));assert.ok(cache.get(2));cache.destroy();assert.equal(cache.entries.size,0);
 const cyclic=new EffectCache(async()=>({...composition,id:3,layers:[{resource_id:3}]}));await assert.rejects(cyclic.preload([3]),/composición/);cyclic.destroy();
});
test('audio sample storage counts toward the shared cache memory limit',async()=>{
 const original=globalThis.fetch,raw=synthesize({...catalog.sound_defaults,duration_ms:100}),bytes=encodeWav(raw);
 globalThis.fetch=async()=>({ok:true,arrayBuffer:async()=>bytes});
 try{const cache=new EffectCache(async()=>({id:1,kind:'audio',atlases:[],frames:[],audio_url:'/private-pcm',definition:{edits:edits(100)}}),{limit:100});await assert.rejects(cache.preload([1]),/memoria/);assert.equal(cache.bytes,0);assert.equal(cache.get(1),undefined);}finally{globalThis.fetch=original;}
});
