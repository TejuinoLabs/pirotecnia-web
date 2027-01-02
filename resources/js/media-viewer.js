import '../css/media-viewer.css';
import {mediaItem,safeUrl} from './media-viewer/contract.js';
import {mountResource} from './media-viewer/player.js';
let viewer;
const make=(tag,text,className)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(className)n.className=className;return n;};
export function openMediaViewer(items,options={}) { viewer??=new MediaViewer();viewer.open(items,options);return viewer; }
export function closeMediaViewer(){viewer?.close();}
class MediaViewer {
    constructor(){
        this.dialog=make('dialog',undefined,'psr-media-viewer');this.dialog.dataset.mediaViewer='';this.dialog.setAttribute('aria-labelledby','psr-media-title');
        const heading=make('header',undefined,'mv-heading'),labels=make('div');this.title=make('h2');this.title.id='psr-media-title';this.counter=make('p',undefined,'mv-counter');labels.append(this.counter,this.title);this.closeButton=this.button('Cerrar',()=>this.close(),'mv-close');heading.append(labels,this.closeButton);
        this.description=make('p',undefined,'mv-description');this.description.id='psr-media-description';this.dialog.setAttribute('aria-describedby',this.description.id);
        this.metadata=make('p',undefined,'mv-metadata');this.metadata.dataset.mediaMetadata='';
        this.stage=make('div',undefined,'mv-stage');this.stage.dataset.mediaStage='';this.target=make('div',undefined,'mv-target');this.stage.append(this.target);
        this.status=make('p',undefined,'mv-status');this.status.setAttribute('role','status');this.status.setAttribute('aria-live','polite');this.status.dataset.mediaStatus='';
        this.retry=this.button('Reintentar',()=>this.draw(this.index));this.retry.dataset.mediaRetry='';this.original=make('a','Abrir original ↗');this.original.target='_blank';this.original.rel='noopener noreferrer';
        this.zoom=this.button('Ampliar fotografía',()=>{this.zoomed=!this.zoomed;this.zoom.setAttribute('aria-pressed',String(this.zoomed));this.zoom.textContent=this.zoomed?'Ajustar fotografía':'Ampliar fotografía';this.fit();});this.zoom.setAttribute('aria-pressed','false');
        this.fullscreen=this.button('Pantalla completa',()=>void this.toggleFullscreen());
        this.orientation=make('select');this.orientation.setAttribute('aria-label','Formato del video externo');for(const[value,label]of[['','Formato automático'],['0.5625','Vertical 9:16'],['1.7777777778','Horizontal 16:9'],['1','Cuadrado 1:1'],['1.3333333333','Clásico 4:3']]){const o=make('option',label);o.value=value;this.orientation.append(o);}this.orientation.onchange=()=>{this.ratio=Number(this.orientation.value)||this.item.ratio||16/9;this.fit();};
        const controls=make('div',undefined,'mv-controls');controls.append(this.retry,this.original,this.zoom,this.fullscreen,this.orientation);
        this.previous=this.button('← Anterior',()=>this.navigate(-1));this.next=this.button('Siguiente →',()=>this.navigate(1));this.navigation=make('nav',undefined,'mv-navigation');this.navigation.setAttribute('aria-label','Recursos multimedia');this.position=make('span');this.position.setAttribute('aria-live','polite');this.navigation.append(this.previous,this.position,this.next);
        this.actions=make('div',undefined,'mv-context-actions');this.surface=make('div',undefined,'mv-surface');this.surface.append(heading,this.description,this.stage,this.status,this.metadata,controls,this.navigation,this.actions);this.dialog.append(this.surface);document.body.append(this.dialog);
        this.dialog.addEventListener('close',()=>{if(!this.dialog.open&&this.options)this.cleanup();});this.dialog.addEventListener('cancel',e=>{e.preventDefault();this.close();});
        this.dialog.addEventListener('keydown',e=>{if(['INPUT','SELECT','TEXTAREA','VIDEO','IFRAME'].includes(e.target.tagName)||e.altKey||e.ctrlKey||e.metaKey)return;if(e.key==='ArrowLeft'||e.key==='ArrowRight'){e.preventDefault();this.navigate(e.key==='ArrowRight'?1:-1);}});
        this.stage.addEventListener('touchstart',e=>{if(e.target.closest('video,iframe')||this.zoomed)return;this.touch={x:e.changedTouches[0].clientX,y:e.changedTouches[0].clientY};},{passive:true});
        this.stage.addEventListener('touchend',e=>{if(!this.touch)return;const dx=e.changedTouches[0].clientX-this.touch.x,dy=e.changedTouches[0].clientY-this.touch.y;this.touch=null;if(Math.abs(dx)>60&&Math.abs(dx)>Math.abs(dy)*1.5)this.navigate(dx<0?1:-1);},{passive:true});
        new ResizeObserver(()=>this.fit()).observe(this.stage);window.addEventListener('resize',()=>this.fit());window.visualViewport?.addEventListener('resize',()=>this.fit());window.addEventListener('pagehide',()=>this.close());document.addEventListener('fullscreenchange',()=>{this.fullscreen.textContent=document.fullscreenElement===this.surface?'Salir de pantalla completa':'Pantalla completa';this.fit();});
    }
    button(text,click,className=''){const b=make('button',text,className);b.type='button';b.onclick=click;return b;}
    open(items,options={}){
        if(this.dialog.open){this.dispose?.dispose();this.options?.onReplace?.();}else{this.trigger=options.trigger||document.activeElement;this.scroll={x:scrollX,y:scrollY};this.overflow=document.body.style.overflow;document.body.style.overflow='hidden';}
        this.options=options;this.setItems(items,options.index||0);this.actions.replaceChildren();
        for(const action of options.actions||[]){let a;if(action.run)a=this.button(action.label,()=>action.run(this));else{const u=safeUrl(action.url);if(!u)continue;a=make('a',action.label);a.href=u.href;if(action.newTab){a.target='_blank';a.rel='noopener noreferrer';}}if(action.disabled)a.disabled=true;this.actions.append(a);}
        if(!this.dialog.open)this.dialog.showModal();this.closeButton.focus({preventScroll:true});this.fit();
    }
    setItems(items,index=0){this.items=items.map(mediaItem);this.draw(Math.max(0,Math.min(index,this.items.length-1)));}
    setLoading(message='Cargando recursos…'){this.dispose?.dispose();this.target.replaceChildren(make('p',message,'mv-placeholder'));this.state('loading',message);}
    setError(message,retry){this.dispose?.dispose();this.target.replaceChildren(make('p',message,'mv-placeholder'));this.state('unavailable',message);this.retry.hidden=!retry;this.retry.onclick=retry||(()=>this.draw(this.index));}
    state(name,message){this.dialog.dataset.state=name;this.dialog.toggleAttribute('aria-busy',name==='loading');this.status.textContent=message;this.status.hidden=!message;this.retry.hidden=!['error','slow'].includes(name);this.retry.onclick=()=>this.draw(this.index);}
    draw(index){
        this.dispose?.dispose();this.target.replaceChildren();this.index=index;this.item=this.items[index];this.zoomed=false;this.zoom.setAttribute('aria-pressed','false');this.zoom.textContent='Ampliar fotografía';this.orientation.value='';
        this.title.textContent=this.item?.title||this.options?.title||'Contenido multimedia';this.description.textContent=this.item?.description||this.options?.description||'';this.description.hidden=!this.description.textContent;
        this.counter.textContent=(this.options?.label||'Pirotecnia San Rafael')+(this.items.length>1?` · ${index+1} de ${this.items.length}`:'');this.position.textContent=`${index+1} de ${this.items.length}`;this.navigation.hidden=this.items.length<2;this.previous.disabled=index<=0;this.next.disabled=index>=this.items.length-1;
        const original=safeUrl(this.item?.video?.url||this.item?.src);this.original.hidden=!original;if(original)this.original.href=original.href;else this.original.removeAttribute('href');
        this.zoom.hidden=this.item?.kind!=='image';this.fullscreen.hidden=!document.fullscreenEnabled;this.orientation.hidden=!this.item?.video||['file','external'].includes(this.item.video.provider);
        this.natural={width:this.item?.width,height:this.item?.height};this.ratio=this.item?.ratio||(this.item?.kind==='video'?16/9:4/3);
        if(this.item)this.dispose=mountResource(this.target,this.item,{state:(s,m)=>this.state(s,m),dimensions:(w,h,d)=>{if(w>0&&h>0){this.natural={width:w,height:h};this.ratio=w/h;this.item.width=w;this.item.height=h;this.item.ratio=w/h;this.item.duration=d;this.metadataText();this.fit();}}});else this.state('loading','Cargando recursos…');
        this.metadataText();this.fit();this.options?.onChange?.(index,this.item);
    }
    metadataText(){const size=this.item?.width&&this.item?.height?`${this.item.width} × ${this.item.height}`:'';const duration=Number.isFinite(this.item?.duration)&&this.item.duration>0?`${Math.round(this.item.duration)} s`:'';this.metadata.textContent=[this.item?.kind==='video'?(this.item.video?.provider||'Video'):'Fotografía',size,duration].filter(Boolean).join(' · ');}
    navigate(delta){if(!this.dialog.open)return;const index=this.index+delta;if(index>=0&&index<this.items.length){const focused=document.activeElement;this.draw(index);if(focused?.disabled)(this.next.disabled?this.previous:this.next).focus({preventScroll:true});}}
    fit(){
        if(!this.dialog.open)return;const viewport=window.visualViewport;const vw=viewport?.width||innerWidth,vh=viewport?.height||innerHeight;
        const maxW=Math.max(160,Math.min(1180,vw-48)),maxH=Math.max(120,vh*.76-56);
        let w=Math.min(maxW,maxH*this.ratio),h=w/this.ratio;
        if(this.natural?.width&&!this.zoomed){const scale=Math.min(1,w/this.natural.width,h/this.natural.height);w=this.natural.width*scale;h=this.natural.height*scale;}
        this.zoom.disabled=this.item?.kind==='image'&&!this.zoomed&&!!this.natural?.width&&this.natural.width<=w+1;
        this.target.style.width=`${w}px`;this.target.style.height=`${h}px`;this.dialog.style.setProperty('--mv-width',`${Math.min(maxW+32,Math.max(Math.min(520,maxW+32),w+32))}px`);
        this.stage.classList.toggle('is-zoomed',this.zoomed);
        if(this.zoomed&&this.item?.kind==='image'){this.target.style.width=`${Math.max(w,Math.min(this.natural.width||w,w*2))}px`;this.target.style.height='auto';}
    }
    async toggleFullscreen(){try{if(document.fullscreenElement===this.surface)await document.exitFullscreen();else if(document.fullscreenElement===null)await this.surface.requestFullscreen();this.fit();}catch{this.status.hidden=false;this.status.textContent='Usa la opción de pantalla completa del reproductor cuando esté disponible.';}}
    close(){if(this.dialog.open){this.dialog.close();this.cleanup();}}
    cleanup(){this.dispose?.dispose();this.dispose=null;this.target.replaceChildren();this.touch=null;if(document.fullscreenElement===this.surface)void document.exitFullscreen().catch(()=>{});document.body.style.overflow=this.overflow||'';if(this.scroll)window.scrollTo(this.scroll.x,this.scroll.y);const trigger=this.trigger;this.options?.onClose?.();if(trigger?.isConnected)trigger.focus({preventScroll:true});this.options=null;this.items=[];}
}
// Small Blade resources can opt in without a module-specific player.
document.addEventListener('click',event=>{const trigger=event.target.closest('[data-media-open]');if(!trigger)return;try{const item=JSON.parse(trigger.dataset.mediaOpen);openMediaViewer([item],{trigger});}catch{/* Malformed declarative data never becomes HTML or a player URL. */}});
