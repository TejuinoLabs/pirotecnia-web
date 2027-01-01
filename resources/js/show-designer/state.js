export const clone=value=>JSON.parse(JSON.stringify(value));
export class ShowState {
    constructor(document){this.document=clone(document);this.selection=[];this.undoStack=[];this.redoStack=[];this.clipboard=null;}
    checkpoint(){this.undoStack.push(clone(this.document));if(this.undoStack.length>60)this.undoStack.shift();this.redoStack=[];}
    change(fn){const before=JSON.stringify(this.document);this.checkpoint();try{fn(this.document);}catch(error){this.document=this.undoStack.pop();throw error;}if(JSON.stringify(this.document)===before)this.undoStack.pop();}
    undo(){if(!this.undoStack.length)return false;this.redoStack.push(clone(this.document));this.document=this.undoStack.pop();this.selection=this.selection.filter(id=>this.document.items.some(i=>i.id===id));return true;}
    redo(){if(!this.redoStack.length)return false;this.undoStack.push(clone(this.document));this.document=this.redoStack.pop();return true;}
    selected({unlocked=false}={}){return this.document.items.filter(i=>this.selection.includes(i.id)&&(!unlocked||!i.locked));}
    select(id,multiple=false){const item=this.document.items.find(i=>i.id===id);if(!item)return;const ids=item.group_id?this.document.items.filter(i=>i.group_id===item.group_id).map(i=>i.id):[id];this.selection=multiple?[...new Set([...this.selection,...ids])]:ids;}
    copy(){this.clipboard=clone(this.selected());}
    paste(offsetMs=100,offsetX=.025){if(!this.clipboard?.length)return;const inserted=[];const groups=new Map();this.change(doc=>{for(const original of this.clipboard){if(doc.items.length>=240)break;const item=clone(original);item.id=crypto.randomUUID();item.locked=false;item.x=Math.max(0,Math.min(1,item.x+offsetX));item.start_ms=Math.max(0,item.start_ms+offsetMs);if(item.start_ms+item.duration_ms>doc.duration_ms)item.start_ms=Math.max(0,doc.duration_ms-item.duration_ms);if(!doc.tracks.some(t=>t.id===item.track_id))item.track_id=doc.tracks[0].id;if(item.group_id){if(!groups.has(item.group_id))groups.set(item.group_id,crypto.randomUUID());item.group_id=groups.get(item.group_id);}doc.items.push(item);inserted.push(item.id);}});this.selection=inserted;}
    duplicate(){this.copy();this.paste();}
    remove(){const ids=new Set(this.selected({unlocked:true}).map(i=>i.id));this.change(doc=>{doc.items=doc.items.filter(i=>!ids.has(i.id));});this.selection=this.selection.filter(id=>!ids.has(id));}
    group(){const id=crypto.randomUUID();this.change(()=>this.selected({unlocked:true}).forEach(i=>i.group_id=id));}
    ungroup(){this.change(()=>this.selected({unlocked:true}).forEach(i=>i.group_id=null));}
    move(dx,dy){const items=this.selected({unlocked:true});if(!items.length)return;dx=Math.max(-Math.min(...items.map(i=>i.x)),Math.min(dx,1-Math.max(...items.map(i=>i.x))));dy=Math.max(-Math.min(...items.map(i=>i.y)),Math.min(dy,1-Math.max(...items.map(i=>i.y))));items.forEach(i=>{i.x+=dx;i.y+=dy;});}
    arrange(kind,gap=80){const items=this.selected({unlocked:true});if(!items.length)return;this.change(doc=>{
        if(kind==='horizontal'){const y=items.reduce((n,i)=>n+i.y,0)/items.length;items.forEach(i=>i.y=y);}
        if(kind==='center'){const mid=(Math.min(...items.map(i=>i.x))+Math.max(...items.map(i=>i.x)))/2;items.forEach(i=>i.x=Math.max(0,Math.min(1,i.x+.5-mid)));}
        if(kind==='mirror')items.forEach(i=>{i.x=1-i.x;i.rotation=-i.rotation;i.flip_x=!i.flip_x;});
        if(['distribute','gap'].includes(kind)&&items.length>1){items.sort((a,b)=>a.x-b.x);const first=items[0].x,last=items.at(-1).x;const step=kind==='gap'?Number(gap)/doc.settings.width:(last-first)/(items.length-1);if(step*(items.length-1)>1)throw Error('La separación visual no cabe en el lienzo.');const start=Math.max(0,Math.min(first,1-step*(items.length-1)));items.forEach((i,n)=>i.x=start+n*step);}
    });}
}
