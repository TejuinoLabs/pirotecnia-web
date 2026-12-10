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
