import './public-analytics.js';
// Progressive enhancement only: core navigation, content and video controls work without JS.
const menu = document.querySelector('[data-web-menu]');
menu?.addEventListener('click', (event) => {
    if (event.target.closest('nav a')) menu.open = false;
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && menu?.open) {
        menu.open = false;
        menu.querySelector('summary')?.focus();
    }
});
document.addEventListener('click', (event) => {
    if (menu?.open && !menu.contains(event.target)) menu.open = false;
});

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
 error.hidden=true;requestForm.dataset.sending='1';button.disabled=true;button.textContent='Enviando solicitud…';requestForm.setAttribute('aria-busy','true');
 try{
  const response=await fetch(requestForm.action,{method:'POST',body:new FormData(requestForm),headers:{Accept:'application/json'}});
  const json=await response.json();if(!response.ok)throw Error(response.status===422?Object.values(json.errors||{}).flat().join(' '):'No se pudo confirmar la solicitud. Conserva tus datos y reintenta la misma operación.');
  const destination=new URL(json.url,location.origin);if(destination.origin!==location.origin)throw Error('No se pudo abrir el seguimiento.');
  document.dispatchEvent(new Event('psr:professional-request-received'));location.assign(destination.href);
 }catch(failure){error.textContent=failure instanceof TypeError||failure instanceof SyntaxError?'No se pudo confirmar el envío. Revisa tu conexión y reintenta sin cambiar los datos.':failure.message;error.hidden=false;error.focus();button.disabled=false;button.textContent='Enviar solicitud ↗';delete requestForm.dataset.sending;requestForm.removeAttribute('aria-busy');}
});
