import Alpine from 'alpinejs';
import './request-collaboration.js';
import '../css/request-tracking.css';
window.Alpine=Alpine;
Alpine.start();

window.addEventListener('request-updated', event => {
    const status = document.querySelector('[data-request-tracking-status]');
    if (status) status.textContent = event.detail.presentation?.title || event.detail.status;
    const updated = document.querySelector('[data-request-tracking-updated]');
    if (updated && event.detail.updated_at) {
        const date = new Intl.DateTimeFormat('es-MX', {dateStyle:'medium', timeStyle:'short', timeZone:'America/Mexico_City'}).format(new Date(event.detail.updated_at));
        updated.textContent = 'Actualizada ' + date;
        updated.title = date;
    }
});
