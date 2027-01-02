// One stage owns one resource. Disposing it cancels listeners, metadata, timers and playback.
export function mountResource(target, item, {state, dimensions}) {
    const controller = new AbortController(), {signal} = controller;
    let element, timer, failedPlayback=false;
    const listen=(node,event,callback)=>node.addEventListener(event,callback,{signal});
    const loading=()=>{if(failedPlayback||signal.aborted)return;state('loading',item.kind==='video'?'Cargando video…':'Cargando fotografía…');clearTimeout(timer);timer=setTimeout(()=>{state('slow','La carga está tardando. Puedes reintentar o abrir el recurso original.');},18000);};
    const ready=()=>{if(failedPlayback||signal.aborted)return;clearTimeout(timer);state('ready','');};
    const failed=()=>{if(signal.aborted)return;failedPlayback=true;clearTimeout(timer);state('error',item.kind==='video'?'No pudimos reproducir este video':'No pudimos cargar esta fotografía');document.dispatchEvent(new CustomEvent('psr:media-error',{detail:{code:'playback_failed',provider:item.video?.provider||'image',id:item.id.slice(0,100)}}));};
    const poster=()=>{if(item.poster){const img=document.createElement('img');img.src=item.poster;img.alt='';img.className='mv-poster';target.append(img);}};
    if(!item.available || (item.kind==='video'?!item.video:!item.src)){const message=document.createElement('p');message.className='mv-placeholder';message.textContent='Recurso no disponible';target.append(message);state('unavailable','Este recurso no está disponible. Puede haber cambiado o requerir autorización.');return {dispose:()=>controller.abort()};}
    if(item.kind==='image') {
        element=document.createElement('img');element.alt=item.alt;element.decoding='async';
        listen(element,'load',()=>{dimensions(element.naturalWidth,element.naturalHeight);ready();});listen(element,'error',failed);loading();element.src=item.src;target.append(element);
    } else if(item.video.provider==='external') {
        poster();if(!item.poster){const message=document.createElement('p');message.className='mv-placeholder';message.textContent='Consulta el video en su plataforma original con el enlace de abajo.';target.append(message);}state('external','Este video está disponible en su plataforma original');
    } else {
        poster();state('initial','El video se carga cuando lo solicitas.');
        const launch=document.createElement('button');launch.type='button';launch.className='mv-play';launch.textContent='▶ Reproducir video';target.append(launch);
        listen(launch,'click',()=>{
            launch.remove();loading();
            if(item.video.provider==='file') {
                element=document.createElement('video');element.setAttribute('aria-label',item.title);element.controls=true;element.playsInline=true;element.preload='metadata';if(item.poster)element.poster=item.poster;
                listen(element,'loadedmetadata',()=>{dimensions(element.videoWidth,element.videoHeight,element.duration);ready();});listen(element,'canplay',ready);listen(element,'playing',ready);listen(element,'waiting',loading);listen(element,'error',failed);
            } else {
                element=document.createElement('iframe');element.title=item.title;element.allowFullscreen=true;element.allow='fullscreen; picture-in-picture';element.referrerPolicy='strict-origin-when-cross-origin';element.setAttribute('sandbox','allow-scripts allow-same-origin allow-presentation');
                // A loaded cross-origin frame is not proof that the provider allows this video.
                // Keep its native messages/controls; do not inspect its document or extract streams.
                listen(element,'load',ready);listen(element,'error',failed);
            }
            element.src=item.video.embed;target.replaceChildren(element);element.tabIndex=0;element.focus({preventScroll:true});
            if(element.tagName==='VIDEO')void element.play().catch(error=>{if(signal.aborted)return;if(element.error||error.name==='NotSupportedError')failed();else if(!failedPlayback)state('ready','Usa los controles del video para iniciar la reproducción.');});
        });
    }
    return {dispose(){clearTimeout(timer);controller.abort();if(element?.tagName==='VIDEO'){element.pause();element.removeAttribute('src');element.load();}if(['IFRAME','IMG'].includes(element?.tagName))element.removeAttribute('src');target.replaceChildren();}};
}
