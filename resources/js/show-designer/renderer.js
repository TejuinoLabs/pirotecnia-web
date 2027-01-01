import {localToWorld,worldToLocal} from './engine.js';
import {drawResource,MAX_RENDER_COST} from './effects/resource-renderer.js';
export class ShowRenderer {
    constructor(canvas,cache){this.canvas=canvas;this.cache=cache;this.view={scale:1,x:0,y:0};this.guides=[];}
    resize(){const box=this.canvas.getBoundingClientRect(),ratio=Math.min(devicePixelRatio||1,2);if(this.canvas.width!==Math.round(box.width*ratio)||this.canvas.height!==Math.round(box.height*ratio)){this.canvas.width=Math.max(1,Math.round(box.width*ratio));this.canvas.height=Math.max(1,Math.round(box.height*ratio));}return {width:box.width,height:box.height,ratio};}
    render(doc,time,selection=[],presentation=false){
        this.last={doc,time,selection:[...selection],presentation};
        const size=this.resize(),ctx=this.canvas.getContext('2d'),s=doc.settings;
        ctx.setTransform(size.ratio,0,0,size.ratio,0,0);ctx.clearRect(0,0,size.width,size.height);ctx.fillStyle='#050811';ctx.fillRect(0,0,size.width,size.height);
        const scale=Math.min(size.width/s.width,size.height/s.height)*(presentation?1:s.zoom),x=(size.width-s.width*scale)/2+(presentation?0:s.pan_x),y=(size.height-s.height*scale)/2+(presentation?0:s.pan_y);this.view={scale,x,y};
        ctx.save();ctx.translate(x,y);ctx.scale(scale,scale);ctx.beginPath();ctx.rect(0,0,s.width,s.height);ctx.clip();ctx.fillStyle=s.background;ctx.fillRect(0,0,s.width,s.height);ctx.imageSmoothingEnabled=false;
        if(!presentation){ctx.lineWidth=1/scale;if(s.grid){ctx.strokeStyle='#ffffff15';ctx.beginPath();for(let v=0;v<=1;v+=s.grid_step){ctx.moveTo(v*s.width,0);ctx.lineTo(v*s.width,s.height);ctx.moveTo(0,v*s.height);ctx.lineTo(s.width,v*s.height);}ctx.stroke();}ctx.strokeStyle='#8290b280';ctx.beginPath();ctx.moveTo(0,s.horizon*s.height);ctx.lineTo(s.width,s.horizon*s.height);ctx.stroke();}
        let renderCost=0;this.limited=false;
        for(const item of [...doc.items].sort((a,b)=>a.z_index-b.z_index)){
            const effect=this.cache.get(item.effect_id);if(!effect)continue;
            if(item.visible&&time>=item.start_ms&&time<item.start_ms+item.duration_ms){renderCost+=effect.render_cost??1;if(renderCost>MAX_RENDER_COST){this.limited=true;continue;}}
            if(item.visible&&time>=item.start_ms&&time<item.start_ms+item.duration_ms){ctx.save();ctx.translate(item.x*s.width,item.y*s.height);ctx.rotate(item.rotation*Math.PI/180);ctx.scale(item.scale*(item.flip_x?-1:1),item.scale);ctx.translate(-item.anchor_x*effect.width,-item.anchor_y*effect.height);ctx.globalAlpha=item.opacity;drawResource(ctx,effect,this.cache,(time-item.start_ms)%effect.duration_ms);ctx.restore();}
            if(!presentation&&item.visible){const selected=selection.includes(item.id);ctx.strokeStyle=selected?'#ff54bc':'#98a8d0';ctx.lineWidth=(selected?2:1)/scale;const px=item.x*s.width,py=item.y*s.height;ctx.beginPath();ctx.arc(px,py,4/scale,0,Math.PI*2);ctx.stroke();if(selected){const corners=[[0,0],[effect.width,0],[effect.width,effect.height],[0,effect.height]].map(([u,v])=>localToWorld(item,effect,u,v,s));ctx.beginPath();corners.forEach((p,n)=>n?ctx.lineTo(p.x,p.y):ctx.moveTo(p.x,p.y));ctx.closePath();ctx.setLineDash(item.locked?[5/scale,4/scale]:[]);ctx.stroke();ctx.setLineDash([]);if(selection.length===1){const h=this.handle(item,effect,s);ctx.beginPath();ctx.moveTo(px,py);ctx.lineTo(h.x,h.y);ctx.stroke();ctx.beginPath();ctx.arc(h.x,h.y,6/scale,0,Math.PI*2);ctx.fillStyle='#ff54bc';ctx.fill();}}}
        }
        if(!presentation&&selection.length){ctx.strokeStyle='#5ed9ef';ctx.setLineDash([5/scale,5/scale]);ctx.lineWidth=1/scale;const selected=doc.items.find(i=>selection.includes(i.id));if(selected){ctx.beginPath();ctx.moveTo(selected.x*s.width,0);ctx.lineTo(selected.x*s.width,s.height);ctx.moveTo(0,selected.y*s.height);ctx.lineTo(s.width,selected.y*s.height);ctx.stroke();}ctx.setLineDash([]);}
        ctx.restore();
    }
    point(event){const box=this.canvas.getBoundingClientRect();return {x:(event.clientX-box.left-this.view.x)/this.view.scale,y:(event.clientY-box.top-this.view.y)/this.view.scale};}
    hit(point,doc){for(const item of [...doc.items].sort((a,b)=>b.z_index-a.z_index)){if(!item.visible)continue;const effect=this.cache.get(item.effect_id);if(!effect)continue;const local=worldToLocal(item,effect,point.x,point.y,doc.settings);if(local.x>=0&&local.y>=0&&local.x<=effect.width&&local.y<=effect.height)return item;}return null;}
    handle(item,effect,s){const distance=effect.height*item.scale*item.anchor_y+24/this.view.scale,a=item.rotation*Math.PI/180;return {x:item.x*s.width+Math.sin(a)*distance,y:item.y*s.height-Math.cos(a)*distance};}
    thumbnail(){const last=this.last;if(last)this.render(last.doc,last.time,[],true);const image=document.createElement('canvas');image.width=320;image.height=180;const ctx=image.getContext('2d');ctx.imageSmoothingEnabled=false;ctx.drawImage(this.canvas,0,0,320,180);const result=image.toDataURL('image/png');if(last)this.render(last.doc,last.time,last.selection,last.presentation);return result;}
}
