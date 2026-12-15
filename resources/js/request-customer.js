import Alpine from 'alpinejs';
import './request-collaboration.js';
window.Alpine=Alpine;
Alpine.start();

window.addEventListener('request-updated',event=>{const status=document.querySelector('[data-request-tracking-status]');if(status)status.textContent=event.detail.status;});
