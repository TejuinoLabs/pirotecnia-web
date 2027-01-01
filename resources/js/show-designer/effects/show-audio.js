import {SAMPLE_RATE} from './audio-dsp.js';
export function audioVoices(items,cache,time,lookAhead=160,limit=64){
 const voices=[];let limited=false;
 function visit(effect,start,end,gain,key,loop,depth){
  if(!effect||depth>3||time>=end||start>time+lookAhead)return;
  const period=effect.duration_ms;if(!(period>0))return;
  const first=loop?Math.max(0,Math.floor((time-start)/period)):0,last=loop?Math.min(Math.ceil((end-start)/period)-1,Math.floor((time+lookAhead-start)/period)):0;
  for(let cycle=first;cycle<=last;cycle++){
   const at=start+cycle*period,until=Math.min(end,at+period);if(until<=time||at>time+lookAhead)continue;
   if(effect.sound){if(voices.length>=limit){limited=true;return;}voices.push({key:key+':'+cycle,sound:effect.sound,start:at,end:until,gain});}
   if(effect.kind==='composition')for(const layer of effect.layers||[])if(layer.active&&!layer.muted)visit(cache.get(layer.resource_id),at+layer.start_ms,Math.min(until,at+layer.start_ms+layer.duration_ms),gain*layer.gain,key+':'+cycle+':'+layer.id,layer.loop,depth+1);
  }
 }
 for(const item of items)if(!item.muted)visit(cache.get(item.effect_id),item.start_ms,item.start_ms+item.duration_ms,item.gain??1,item.id,true,0);
 return {voices,limited};
}
export class ShowAudio {
 constructor(cache,{contextFactory=()=>{const C=globalThis.AudioContext||globalThis.webkitAudioContext;return C?new C():null;},onNotice=()=>{}}={}){Object.assign(this,{cache,contextFactory,onNotice,context:null,master:null,compressor:null,sources:new Map(),buffers:new WeakMap(),volume:.25,muted:false,last:null,limitNotice:false});}
 async enable(){
  if(!this.context){this.context=this.contextFactory();if(!this.context){this.onNotice('El navegador no dispone de reproducción de audio. La vista visual sigue disponible.');return false;}this.master=this.context.createGain();this.master.gain.value=0;this.compressor=this.context.createDynamicsCompressor();Object.assign(this.compressor.threshold,{value:-10});this.compressor.knee.value=6;this.compressor.ratio.value=12;this.compressor.attack.value=.003;this.compressor.release.value=.15;this.master.connect(this.compressor);this.compressor.connect(this.context.destination);}
  await this.context.resume();const running=this.context.state==='running';if(!running)this.onNotice('El navegador mantiene el audio suspendido. Pulsa reproducir o vuelve a activar el sonido.');return running;
 }
 stop(){for(const {source,gain} of this.sources.values()){try{source.stop();}catch{}source.disconnect();gain.disconnect();}this.sources.clear();this.last=null;}
 sync(items,time,playing,speed=1,{force=false}={}){
  const ctx=this.context;if(!ctx||ctx.state!=='running')return;
  const signature=items.map(i=>[i.id,i.effect_id,i.start_ms,i.duration_ms,i.gain??1,!!i.muted,!!this.cache.get(i.effect_id)].join(':')).join('|');
  const previous=this.last,discontinuity=force||!previous||previous.signature!==signature||!playing||previous.speed!==speed||Math.abs(time-(previous.time+(ctx.currentTime-previous.contextTime)*1000*speed))>70;
  if(discontinuity)this.stop();
  this.last={time,contextTime:ctx.currentTime,speed,signature};if(!playing)return;
  const {voices,limited}=audioVoices(items,this.cache,time);
  if(limited&&!this.limitNotice){this.onNotice('La mezcla alcanza el límite de 64 fuentes simultáneas. Reduce las capas sonoras para escuchar todas.');this.limitNotice=true;}
  this.master.gain.setTargetAtTime(this.muted?0:this.volume/Math.sqrt(Math.max(1,voices.length)),ctx.currentTime,.01);
  for(const voice of voices){if(this.sources.has(voice.key))continue;let buffer=this.buffers.get(voice.sound.samples);if(!buffer){buffer=ctx.createBuffer(1,voice.sound.samples.length,voice.sound.sampleRate);buffer.copyToChannel(voice.sound.samples,0);this.buffers.set(voice.sound.samples,buffer);}const offset=Math.max(0,(time-voice.start)/1000),duration=Math.min(buffer.duration-offset,(voice.end-Math.max(time,voice.start))/1000);if(duration<=0)continue;
   const source=ctx.createBufferSource(),gain=ctx.createGain();source.buffer=buffer;source.playbackRate.value=speed;gain.gain.value=Math.max(0,Math.min(2,voice.gain));source.connect(gain);gain.connect(this.master);this.sources.set(voice.key,{source,gain});source.onended=()=>{if(this.sources.get(voice.key)?.source===source)this.sources.delete(voice.key);source.disconnect();gain.disconnect();};source.start(ctx.currentTime+Math.max(0,(voice.start-time)/1000/speed),offset,duration);
  }
 }
 refresh(items,time,playing,speed){this.sync(items,time,playing,speed,{force:true});}
 destroy(){this.stop();this.master?.disconnect();this.compressor?.disconnect();void this.context?.close();this.context=null;this.buffers=new WeakMap();}
}
export function mixResourceAudio(effect,cache,durationMs=effect.duration_ms){
 const samples=new Float32Array(Math.round(durationMs/1000*SAMPLE_RATE));
 // Use the same bounded event expansion as real-time playback, in short windows.
 const seen=new Set(),events=[];
 for(let t=0;t<durationMs;t+=150){const {voices}=audioVoices([{id:'export',effect_id:effect.id,start_ms:0,duration_ms:durationMs,gain:1,muted:false}],cache,t,160);for(const v of voices)if(!seen.has(v.key)){seen.add(v.key);events.push(v);}}
 const overlap=new Uint8Array(samples.length);
 for(const voice of events){const start=Math.round(voice.start/1000*SAMPLE_RATE),end=Math.min(samples.length,Math.round(voice.end/1000*SAMPLE_RATE));for(let n=Math.max(0,start);n<end;n++){const source=n-start;if(source<voice.sound.samples.length){samples[n]+=voice.sound.samples[source]*voice.gain;overlap[n]=Math.min(255,overlap[n]+1);}}}
 for(let n=0;n<samples.length;n++)samples[n]=Math.tanh(samples[n]/Math.sqrt(Math.max(1,overlap[n])));
 return {samples,sampleRate:SAMPLE_RATE};
}
