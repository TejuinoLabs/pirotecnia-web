import {frameAt} from '../engine.js';
export const MAX_RENDER_COST=80000;
import {drawParticles} from './particles.js';
export function drawResource(ctx,effect,cache,time,depth=0){
 if(depth>3||time<0||time>=effect.duration_ms)return;
 const kind=effect.kind||'gif';
 if(kind==='gif'){const frame=frameAt(effect,{visible:true,start_ms:0,duration_ms:effect.duration_ms},time);if(frame)ctx.drawImage(effect.images[frame.atlas],frame.x,frame.y,frame.width,frame.height,frame.offset_x,frame.offset_y,frame.width,frame.height);}
 else if(kind==='static'&&effect.images[0])ctx.drawImage(effect.images[0],0,0,effect.width,effect.height);
 else if(kind==='procedural')drawParticles(ctx,effect.definition,time,effect.width,effect.height);
 else if(kind==='composition')for(const layer of effect.layers||[]){if(!layer.active||time<layer.start_ms||time>=layer.start_ms+layer.duration_ms)continue;const child=cache.get(layer.resource_id);if(!child)continue;const local=time-layer.start_ms;if(!layer.loop&&local>=child.duration_ms)continue;ctx.save();ctx.translate(layer.x*effect.width,layer.y*effect.height);ctx.rotate(layer.rotation*Math.PI/180);ctx.scale(layer.scale,layer.scale);ctx.translate(-child.anchor_x*child.width,-child.anchor_y*child.height);ctx.globalAlpha*=layer.opacity;drawResource(ctx,child,cache,local%child.duration_ms,depth+1);ctx.restore();}
}
export function renderResourceFrame(canvas,effect,cache,time,{transparent=false,zoom=1,pixelScale=1}={}){
 const ctx=canvas.getContext('2d',{willReadFrequently:true});ctx.setTransform(1,0,0,1,0,0);ctx.clearRect(0,0,canvas.width,canvas.height);if(!transparent){ctx.fillStyle='#080d20';ctx.fillRect(0,0,canvas.width,canvas.height);}ctx.imageSmoothingEnabled=false;
 const scale=Math.min(canvas.width/effect.width,canvas.height/effect.height)*zoom;
 ctx.save();ctx.translate((canvas.width-effect.width*scale)/2,(canvas.height-effect.height*scale)/2);ctx.scale(scale,scale);
 if(pixelScale>1){const lower=typeof OffscreenCanvas!=='undefined'?new OffscreenCanvas(Math.ceil(effect.width/pixelScale),Math.ceil(effect.height/pixelScale)):document.createElement('canvas');lower.width=Math.ceil(effect.width/pixelScale);lower.height=Math.ceil(effect.height/pixelScale);const local=lower.getContext('2d');local.scale(1/pixelScale,1/pixelScale);drawResource(local,effect,cache,time);ctx.drawImage(lower,0,0,effect.width,effect.height);}else drawResource(ctx,effect,cache,time);
 ctx.restore();
}
