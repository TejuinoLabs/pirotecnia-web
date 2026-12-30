import { showFormErrors } from './public-form-feedback.js';
import './public-navigation.js';
import './public-analytics.js';
// Progressive enhancement only: core navigation, content and video controls work without JS.
const filters = document.querySelector('[data-gallery-filters]');
const galleryItems = [...document.querySelectorAll('[data-gallery-item]')];
if (filters && galleryItems.length) {
    filters.hidden = false;
    filters.addEventListener('click', (event) => {
        const button = event.target.closest('[data-gallery-filter]');
        if (!button) return;
        const category = button.dataset.galleryFilter;
        filters.querySelectorAll('button').forEach((candidate) => {
            candidate.setAttribute('aria-pressed', String(candidate === button));
        });
        let visible = 0;
        galleryItems.forEach((item) => {
            item.hidden = Boolean(category && item.dataset.category !== category);
            if (item.hidden) item.querySelectorAll('video').forEach((video) => video.pause());
            else visible += 1;
        });
        const status = document.querySelector('[data-gallery-status]');
        if (status) status.textContent = `${visible} ${visible === 1 ? 'elemento' : 'elementos'} en la galería.`;
    });
}

// Preserve incoming fragment URLs from the former one-page layout.
const legacyAnchors = { '#paquetes': '#eventos', '#jugueteria': '#eventos', '#cta-final': '#contacto' };
const destination = legacyAnchors[window.location.hash];
if (destination) {
    history.replaceState(null, '', `${window.location.pathname}${window.location.search}${destination}`);
    document.querySelector(destination)?.scrollIntoView({ behavior: 'instant' });
}

const requestForm=document.querySelector('[data-professional-request]');
requestForm?.addEventListener('submit',async event=>{
 event.preventDefault();if(requestForm.dataset.sending)return;
 const error=requestForm.querySelector('[data-professional-error]'),button=requestForm.querySelector('[type=submit]');
 showFormErrors(requestForm);
 const controller = new AbortController();
 const timeout = setTimeout(() => controller.abort(), 30000);
 error.hidden=true;requestForm.dataset.sending='1';button.disabled=true;button.textContent='Enviando solicitud…';requestForm.setAttribute('aria-busy','true');
 try{
  const response=await fetch(requestForm.action,{method:'POST',body:new FormData(requestForm),headers:{Accept:'application/json'},signal:controller.signal});
  const json=await response.json();if(response.status===422)showFormErrors(requestForm,json.errors);if(!response.ok)throw Error(response.status===422?Object.values(json.errors||{}).flat().join(' '):'No se pudo confirmar la solicitud. Conserva tus datos y reintenta la misma operación.');
  const destination=new URL(json.url,location.origin);if(destination.origin!==location.origin)throw Error('No se pudo abrir el seguimiento.');
  document.dispatchEvent(new Event('psr:professional-request-received'));location.assign(destination.href);
 }catch(failure){error.textContent=failure.name==='AbortError'?'La confirmación está tardando más de lo esperado. Conservamos tus datos; reintenta la misma solicitud.':failure instanceof TypeError||failure instanceof SyntaxError?'No se pudo confirmar el envío. Revisa tu conexión y reintenta sin cambiar los datos.':failure.message;error.hidden=false;if(!requestForm.querySelector('[aria-invalid=true]'))error.focus();button.disabled=false;button.textContent='Enviar solicitud ↗';delete requestForm.dataset.sending;requestForm.removeAttribute('aria-busy');}finally{clearTimeout(timeout);}
});

import "./pos-payment-result.js";

// Provider URLs are normalized by the server; no player is created before an explicit request.
document.addEventListener('click',event=>{
 const button=event.target.closest('[data-website-video-play]');if(!button)return;const wrapper=button.closest('[data-website-video]');if(!wrapper)return;
 const player=document.createElement(wrapper.dataset.provider==='file'?'video':'iframe');player.src=wrapper.dataset.embed;player.title=wrapper.dataset.title||'Video demostrativo';
 if(player.tagName==='VIDEO'){player.controls=true;player.preload='none';player.playsInline=true;}else{player.setAttribute('sandbox','allow-scripts allow-same-origin allow-presentation');player.referrerPolicy='strict-origin-when-cross-origin';player.allowFullscreen=true;}
 player.addEventListener('error',()=>{button.hidden=false;player.remove();});wrapper.querySelector('[data-website-video-target]').append(player);button.hidden=true;
});
