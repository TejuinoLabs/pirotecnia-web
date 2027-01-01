import {decodePcmWav,editAudio,synthesize} from './effects/audio-dsp.js';
export class ShowClock {
    constructor({duration=30000,onFrame=()=>{},now=()=>performance.now(),raf=fn=>requestAnimationFrame(fn),cancel=id=>cancelAnimationFrame(id)}={}) {
        Object.assign(this,{duration,onFrame,now,raf,cancel,time:0,speed:1,loop:false,playing:false,handle:null,last:0});
    }
    advance(now) { if(this.playing){this.time+=(now-this.last)*this.speed;this.last=now;if(this.time>=this.duration){if(this.loop)this.time%=this.duration;else{this.time=this.duration;this.playing=false;}}} }
    play(){if(this.playing)return;if(this.time>=this.duration)this.time=0;this.playing=true;this.last=this.now();this.schedule();this.onFrame(this.time);}
    schedule(){if(this.handle!==null)return;this.handle=this.raf(now=>{this.handle=null;this.advance(now);this.onFrame(this.time);if(this.playing)this.schedule();});}
    pause(){this.advance(this.now());this.playing=false;if(this.handle!==null)this.cancel(this.handle);this.handle=null;this.onFrame(this.time);}
    seek(ms){this.time=Math.max(0,Math.min(this.duration,Number(ms)||0));this.last=this.now();this.onFrame(this.time);}
    stop(){this.pause();this.seek(0);}
    setSpeed(speed){this.advance(this.now());this.speed=Math.max(.25,Math.min(2,Number(speed)||1));}
    destroy(){this.pause();this.onFrame=()=>{};}
}
export function frameAt(effect,item,time){
    if(!item.visible||time<item.start_ms||time>=item.start_ms+item.duration_ms)return null;
    const local=(time-item.start_ms)%effect.duration_ms;
    let low=0,high=effect.frames.length-1;
    while(low<high){const mid=Math.ceil((low+high)/2);if(effect.frames[mid].start_ms<=local)low=mid;else high=mid-1;}
    return effect.frames[low];
}
export function localToWorld(item,effect,x,y,settings){
    const sx=(x-item.anchor_x*effect.width)*item.scale*(item.flip_x?-1:1),sy=(y-item.anchor_y*effect.height)*item.scale,a=item.rotation*Math.PI/180;
    return {x:item.x*settings.width+sx*Math.cos(a)-sy*Math.sin(a),y:item.y*settings.height+sx*Math.sin(a)+sy*Math.cos(a)};
}
export function worldToLocal(item,effect,x,y,settings){
    const dx=x-item.x*settings.width,dy=y-item.y*settings.height,a=-item.rotation*Math.PI/180;
    return {x:(dx*Math.cos(a)-dy*Math.sin(a))/(item.scale*(item.flip_x?-1:1))+item.anchor_x*effect.width,y:(dx*Math.sin(a)+dy*Math.cos(a))/item.scale+item.anchor_y*effect.height};
}
export class EffectCache {
    constructor(api,{limit=201326592}={}){this.api=api;this.limit=limit;this.entries=new Map();this.bytes=0;}
    get(id){return this.entries.get(Number(id));}
    preload(ids){
        const pending=(this.pending??Promise.resolve()).catch(()=>{}).then(()=>this.load(ids));
        this.pending=pending;
        return pending;
    }
    async load(ids){
        if(this.destroyed)return;
        const needed=new Set();
        const load=async(id,depth=0,parents=[])=>{
            id=Number(id);if(depth>3||parents.includes(id))throw Error('Referencia de composición no válida.');if(needed.has(id))return;if(needed.size>=96)throw Error('La composición supera el límite de recursos anidados.');needed.add(id);
            let effect=this.entries.get(id);
            if(!effect){
                effect=await this.api('/effects/'+id);if(this.destroyed)return;
                const images=[],atlases=effect.atlases||[];
                const sizes=atlases.map((_,index)=>effect.frames.filter(f=>f.atlas===index).reduce((a,f)=>({w:Math.max(a.w,f.x+f.width),h:Math.max(a.h,f.y+f.height)}),{w:0,h:0}));
                let bytes=sizes.reduce((n,s)=>n+s.w*s.h*4,0);
                if(effect.image_url)bytes+=effect.width*effect.height*4;
                // Remove resources no longer rooted in this composition before allocating.
                if(this.bytes+bytes>this.limit){for(const [key,value]of this.entries)if(!needed.has(key)&&!ids.map(Number).includes(key)){this.entries.delete(key);this.bytes-=value.bytes;}}
                if(this.bytes+bytes>this.limit)throw Error('La composición excede la memoria de previsualización. Reduce los recursos.');
                for(const url of [...atlases,...(effect.image_url?[effect.image_url]:[])]){const image=new Image();image.decoding='async';image.src=url;await image.decode();images.push(image);}
                let sound=null,rawSound=null;
                if(effect.kind==='audio'){const response=await fetch(effect.audio_url,{credentials:'same-origin'});if(!response.ok)throw Error('No se pudo cargar el audio.');rawSound=decodePcmWav(await response.arrayBuffer());sound=editAudio(rawSound,effect.definition.edits);}
                if(effect.kind==='synth'){rawSound=synthesize(effect.definition.synthesis);sound=editAudio(rawSound,effect.definition.edits);}
                bytes+=sound?sound.samples.byteLength+rawSound.samples.byteLength:0;
                if(this.bytes+bytes>this.limit)throw Error('La composición excede la memoria de audio y fotogramas.');
                effect={...effect,images,sound,rawSound,bytes};if(this.destroyed)return;this.entries.set(id,effect);this.bytes+=bytes;
            }
            for(const layer of effect.layers||[])await load(layer.resource_id,depth+1,[...parents,id]);
        };
        // Release irrelevant leaf resources even when the next allocation uses the full budget.
        const roots=new Set(ids.map(Number));
        const keep=id=>{if(needed.has(id))return;needed.add(id);for(const layer of this.entries.get(id)?.layers||[])keep(layer.resource_id);};for(const id of roots)keep(id);
        for(const [id,value]of this.entries)if(!needed.has(id)){this.entries.delete(id);this.bytes-=value.bytes;}
        needed.clear();for(const id of roots)await load(id);
        for(const [id,value]of this.entries)if(!needed.has(id)){this.entries.delete(id);this.bytes-=value.bytes;}
    }
    destroy(){this.destroyed=true;this.entries.clear();this.bytes=0;}
}
