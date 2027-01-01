const root = document.querySelector('[data-portfolio-gallery]');
if (root) initializeGallery(root);

function initializeGallery(root) {
    const find = selector => root.querySelector(selector) || (selector === '#gallery-title' ? document.querySelector(selector) : null);
    const results = find('[data-portfolio-results]');
    const form = find('[data-portfolio-filters]');
    const status = find('[data-portfolio-status]');
    const failure = find('[data-portfolio-error]');
    const skeleton = find('[data-portfolio-loading]');
    const dialog = find('[data-portfolio-viewer]');
    const advanced = find('[data-gallery-advanced]');
    const endpoint = new URL(root.dataset.endpoint, location.origin);
    let payload, listingController, viewerController, listingUrl = location.href, attemptedUrl = location.href;
    let selected = null, opener = null, busy = false, touchStart = null;
    root.closest('main').setAttribute('data-gallery-enhanced', '');
    find('[data-gallery-filters-close]')?.removeAttribute('hidden');

    function readPayload() { payload = JSON.parse(results.querySelector('[data-portfolio-data]').textContent); }
    readPayload();
    function syncFilters(url) {
        const params = new URL(url).searchParams;
        if (!form) return;
        for (const element of form.elements) {
            if (!element.name) continue;
            if (element.type === 'checkbox') element.checked = params.get(element.name) === element.value;
            else element.value = params.get(element.name) || '';
        }
        form.querySelectorAll('[data-event-type], [data-kind]').forEach(link => {
            const key = link.hasAttribute('data-kind') ? 'kind' : 'event_type_id';
            const value = key === 'kind' ? link.dataset.kind : link.dataset.eventType;
            link.toggleAttribute('aria-current', false);
            if ((params.get(key) || '') === value) link.setAttribute('aria-current', 'true');
            const destination = new URL(url); destination.hash = ''; destination.searchParams.delete('page');
            if (value) destination.searchParams.set(key, value); else destination.searchParams.delete(key);
            link.href = destination.href;
        });
    }
    syncFilters(location.href);

    async function loadListing(url, historyMode = 'push', moveFocus = false) {
        const destination = new URL(url, location.href);
        if (destination.origin !== location.origin || destination.pathname !== endpoint.pathname) return false;
        if (busy && attemptedUrl === destination.href) return false;
        listingController?.abort();
        const controller = new AbortController(); listingController = controller;
        attemptedUrl = destination.href; busy = true;
        syncFilters(destination.href);
        skeleton.hidden = false; failure.hidden = true;
        results.setAttribute('aria-busy', 'true'); results.inert = true;
        status.textContent = 'Buscando momentos…';
        const timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(destination, {headers: {Accept: 'application/json'}, signal: controller.signal});
            if (!response.ok) throw Error('listing');
            const data = await response.json();
            if (controller !== listingController) return false;
            results.innerHTML = data.html; readPayload(); listingUrl = destination.href;
            if (historyMode === 'push') history.pushState(null, '', destination);
            status.textContent = `${data.total} ${data.total === 1 ? 'publicación disponible' : 'publicaciones disponibles'}.`;
            if (moveFocus) find('#gallery-title').focus({preventScroll: true});
            return true;
        } catch (error) {
            if (controller !== listingController) return false;
            failure.hidden = false;
            status.textContent = 'La galería no se pudo actualizar. Puedes reintentar con los mismos filtros.';
            return false;
        } finally {
            clearTimeout(timeout);
            if (controller === listingController) {
                busy = false; skeleton.hidden = true; results.removeAttribute('aria-busy'); results.inert = false;
            }
        }
    }

    root.addEventListener('click', event => {
        const link = event.target.closest('[data-gallery-query]');
        if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0) {
            event.preventDefault();
            if (advanced) advanced.open = false;
            void loadListing(link.href, 'push', Boolean(link.closest('.gallery-pagination')));
        }
        const card = event.target.closest('[data-portfolio-open]');
        if (card && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0 && typeof dialog.showModal === 'function') {
            event.preventDefault(); opener = card; void openPublication(card.dataset.portfolioOpen);
        }
    });
    form?.addEventListener('submit', event => { event.preventDefault(); applyForm(); });
    form?.addEventListener('change', applyForm);
    function applyForm() {
        const url = new URL(endpoint);
        for (const [key, value] of new FormData(form)) if (value !== '') url.searchParams.set(key, value);
        void loadListing(url.href);
    }
    find('[data-portfolio-retry]').addEventListener('click', () => void loadListing(attemptedUrl));
    find('[data-gallery-filters-close]')?.addEventListener('click', () => { advanced.open = false; advanced.querySelector('summary').focus(); });
    advanced?.addEventListener('keydown', event => { if (event.key === 'Escape') { advanced.open = false; advanced.querySelector('summary').focus(); } });
    // Keep the mobile sheet keyboard-contained while open, using the native details disclosure.
    advanced?.addEventListener('keydown', event => {
        if (event.key !== 'Tab' || !advanced.open || !matchMedia('(max-width:700px)').matches) return;
        const nodes = [...advanced.querySelectorAll('summary,button:not([hidden]),select,input,a')].filter(n => n.getClientRects().length);
        if (event.shiftKey && document.activeElement === nodes[0]) { event.preventDefault(); nodes.at(-1).focus(); }
        else if (!event.shiftKey && document.activeElement === nodes.at(-1)) { event.preventDefault(); nodes[0].focus(); }
    });
    document.addEventListener('click', event => { if (advanced?.open && !advanced.contains(event.target)) advanced.open = false; });
    window.addEventListener('popstate', () => {
        if (dialog.open) dialog.close();
        void loadListing(location.href, 'none');
    });
    find('[data-gallery-explore]')?.addEventListener('click', event => {
        event.preventDefault();
        find('#gallery-content').scrollIntoView({behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
        find('#gallery-title').focus({preventScroll: true});
    });

    window.addEventListener('pagehide', () => { if (dialog.open) dialog.close(); clearPlayer(); });

    const text = (selector, value) => { find(selector).textContent = value || ''; };
    const mediaTarget = find('[data-viewer-media]');
    function clearPlayer() {
        mediaTarget.querySelectorAll('video').forEach(video => { video.pause(); video.removeAttribute('src'); video.load(); });
        mediaTarget.replaceChildren();
    }
    async function openPublication(id) {
        const item = payload.items.find(item => String(item.id) === String(id)); if (!item) return;
        viewerController?.abort(); const controller = new AbortController(); viewerController = controller;
        selected = null; find('[data-viewer-retry]').hidden = true; clearPlayer(); find('[data-viewer-media-tabs]').replaceChildren();
        text('#gallery-viewer-title', 'Abriendo este momento…'); text('#gallery-viewer-description', '');
        text('[data-viewer-category]', ''); text('[data-viewer-location]', '');
        text('[data-viewer-status]', 'Cargando publicación…');
        find('[data-viewer-organize]').hidden = true; find('[data-viewer-permalink]').hidden = true;
        dialog.setAttribute('aria-busy', 'true');
        if (!dialog.open) dialog.showModal();
        find('[data-viewer-close]').focus();
        const timeout = setTimeout(() => controller.abort(), 20000);
        try {
            // Recheck publication status on every opening, including previously loaded cards.
            const response = await fetch(item.read_url || item.url, {headers: {Accept: 'application/json'}, signal: controller.signal});
            if (!response.ok) throw Error('publication');
            const data = await response.json();
            if (controller !== viewerController || !dialog.open) return;
            selected = data.event;
            text('#gallery-viewer-title', selected.title); text('#gallery-viewer-description', selected.description);
            text('[data-viewer-category]', [selected.event_type, selected.category].filter(Boolean).join(' · '));
            text('[data-viewer-location]', selected.public_location);
            const organize = find('[data-viewer-organize]'); organize.href = selected.organizer_url; organize.hidden = false;
            const permalink = find('[data-viewer-permalink]'); permalink.href = selected.url; permalink.hidden = false;
            text('[data-viewer-status]', selected.title);
            drawMedia(selected.media.findIndex(m => m.video && new URL(listingUrl).searchParams.get('kind') === 'video'));
        } catch (error) {
            if (controller !== viewerController || !dialog.open) return;
            find('[data-viewer-retry]').hidden = false;
            text('#gallery-viewer-title', 'Este momento no está disponible ahora');
            text('[data-viewer-status]', 'La publicación pudo cambiar o la conexión falló. Cierra el visor e inténtalo de nuevo.');
        } finally {
            clearTimeout(timeout);
            if (controller === viewerController) { dialog.removeAttribute('aria-busy'); updateNavigation(id); }
        }
    }
    function updateNavigation(id) {
        const position = payload.items.findIndex(item => String(item.id) === String(id));
        text('[data-viewer-counter]', 'Portafolio San Rafael');
        text('[data-viewer-position]', `${position + 1} de ${payload.items.length} en esta página`);
        find('[data-viewer-previous]').disabled = position <= 0 && !payload.previous;
        find('[data-viewer-next]').disabled = position >= payload.items.length - 1 && !payload.next;
        dialog.dataset.publication = String(id);
    }
    function drawMedia(index = 0) {
        if (!selected) return;
        clearPlayer();
        const media = selected.media.filter(item => item.image || item.video);
        const active = media[Math.max(0, index)] || media[0];
        const tabs = find('[data-viewer-media-tabs]'); tabs.replaceChildren();
        if (!active) { text('[data-viewer-status]', 'Las fotografías y videos de esta publicación ya no están disponibles.'); return; }
        media.forEach((item, i) => {
            const button = document.createElement('button'); button.type = 'button';
            button.textContent = `${item.video ? 'Video' : 'Foto'} ${i + 1}`;
            button.setAttribute('aria-pressed', String(item === active));
            button.addEventListener('click', () => { drawMedia(i); tabs.children[i]?.focus(); }); tabs.append(button);
        });
        function image(source, alt, className = '') {
            const img = document.createElement('img'); img.src = source; img.alt = alt || selected.title; img.className = className;
            img.addEventListener('error', () => { img.remove(); text('[data-viewer-status]', 'No pudimos cargar esta imagen. Puedes elegir otra fotografía.'); }, {once: true});
            mediaTarget.append(img);
        }
        if (active.video) {
            const poster = selected.cover?.image || active.video.thumbnail;
            if (poster) image(poster, selected.cover?.alt || selected.title, 'gallery-video-poster');
            if (active.video.provider === 'external') {
                const external = document.createElement('a'); external.href = active.video.url; external.target = '_blank'; external.rel = 'noopener noreferrer';
                external.className = 'gallery-secondary'; external.textContent = 'Ver video en el proveedor ↗'; mediaTarget.append(external);
            } else {
                const launch = document.createElement('button'); launch.type = 'button'; launch.className = 'gallery-video-launch';
                const icon = document.createElement('span'); icon.textContent = '▶'; icon.setAttribute('aria-hidden', 'true');
                const label = document.createElement('span'); label.textContent = 'Reproducir video'; launch.append(icon, label);
                launch.addEventListener('click', () => {
                    const video = active.video;
                    const player = document.createElement(video.provider === 'file' ? 'video' : 'iframe');
                    player.title = active.alt || selected.title;
                    if (player.tagName === 'VIDEO') { player.controls = true; player.playsInline = true; player.preload = 'metadata'; }
                    else { player.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation'); player.referrerPolicy = 'strict-origin-when-cross-origin'; player.allowFullscreen = true; }
                    player.src = video.embed;
                    clearPlayer(); mediaTarget.append(player); player.focus();
                    if (player.tagName === 'VIDEO') void player.play().catch(() => text('[data-viewer-status]', 'Usa los controles del video para iniciar la reproducción.'));
                    const fallback = document.createElement('a'); fallback.href = video.url; fallback.target = '_blank'; fallback.rel = 'noopener noreferrer';
                    fallback.textContent = 'Abrir video por separado ↗'; fallback.className = 'gallery-text-link'; tabs.append(fallback);
                    player.addEventListener('error', () => text('[data-viewer-status]', 'No pudimos reproducir el video. Puedes abrirlo por separado o elegir otra fotografía.'));
                }, {once: true});
                mediaTarget.append(launch);
            }
        } else { const full = new URL(active.image, location.href); full.searchParams.set('full','1'); image(full.href, active.alt); }
    }
    async function navigatePublication(direction) {
        if (busy || dialog.getAttribute('aria-busy') === 'true') return;
        const index = payload.items.findIndex(item => String(item.id) === dialog.dataset.publication);
        const next = payload.items[index + direction];
        if (next) return openPublication(next.id);
        const page = direction > 0 ? payload.next : payload.previous;
        if (!page) return;
        if (await loadListing(page, 'push')) {
            const item = direction > 0 ? payload.items[0] : payload.items.at(-1);
            if (item) return openPublication(item.id);
        } else text('[data-viewer-status]', 'No pudimos cargar más publicaciones. Intenta de nuevo.');
    }
    find('[data-viewer-previous]').addEventListener('click', () => void navigatePublication(-1));
    find('[data-viewer-next]').addEventListener('click', () => void navigatePublication(1));
    find('[data-viewer-retry]').addEventListener('click', () => void openPublication(dialog.dataset.publication));
    find('[data-viewer-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => {
        const rect = dialog.getBoundingClientRect();
        if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom)) dialog.close();
    });
    dialog.addEventListener('cancel', clearPlayer);
    dialog.addEventListener('close', () => {
        viewerController?.abort(); clearPlayer(); selected = null;
        const current = opener?.isConnected ? opener : find(`[data-portfolio-open="${dialog.dataset.publication}"]`);
        (current || find('#gallery-title')).focus({preventScroll: true});
    });
    dialog.addEventListener('keydown', event => {
        if (['INPUT', 'SELECT', 'VIDEO', 'IFRAME'].includes(event.target.tagName)) return;
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') { event.preventDefault(); void navigatePublication(event.key === 'ArrowRight' ? 1 : -1); }
    });
    mediaTarget.addEventListener('touchstart', event => { touchStart = {x: event.changedTouches[0].clientX, y: event.changedTouches[0].clientY}; }, {passive: true});
    mediaTarget.addEventListener('touchend', event => {
        if (!touchStart || event.target.closest('video,iframe')) return;
        const dx = event.changedTouches[0].clientX - touchStart.x, dy = event.changedTouches[0].clientY - touchStart.y;
        touchStart = null; if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.5) void navigatePublication(dx < 0 ? 1 : -1);
    }, {passive: true});
    find('[data-viewer-copy]').addEventListener('click', async () => {
        if (!selected) return;
        try { await navigator.clipboard.writeText(selected.url); text('[data-viewer-status]', 'Enlace copiado.'); }
        catch { text('[data-viewer-status]', 'Puedes copiar el enlace desde «Abrir publicación».'); find('[data-viewer-permalink]').focus(); }
    });
    find('[data-viewer-share]').addEventListener('click', async () => {
        if (!selected) return;
        if (!navigator.share) { find('[data-viewer-copy]').click(); return; }
        try { await navigator.share({title: selected.title, url: selected.url}); }
        catch (error) { if (error.name !== 'AbortError') text('[data-viewer-status]', 'No se pudo compartir. Puedes copiar el enlace.'); }
    });
}
