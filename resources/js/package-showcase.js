// Public package interactions; all markup and prices are projected by the server.
const root = document.querySelector('[data-package-showcase]');
const player = document.querySelector('[data-experience-player]');
let playerTrigger;
function stopPlayer() {
    player?.querySelector('[data-experience-player-target]').replaceChildren();
    playerTrigger?.focus({ preventScroll: true });
}
if (player) {
    player.addEventListener('close', stopPlayer);
    player.querySelector('[data-video-close]').addEventListener('click', () => player.close());
    document.querySelectorAll('[data-experience-video]').forEach(button => button.hidden = false);
}
function openVideo(button) {
    if (!player) return;
    if(button.dataset.videoProvider==='external'){
        let original;try{original=new URL(button.dataset.videoLink);}catch{return;}
        if(original.protocol!=='https:')return;
        playerTrigger=button;player.querySelector('#experience-player-title').textContent=button.dataset.videoTitle;
        player.querySelector('[data-experience-provider]').href=original.href;
        const message=document.createElement('p');message.textContent='Este video se consulta en la página de su proveedor. Usa «Abrir en el proveedor» para verlo en otra pestaña.';
        player.querySelector('[data-experience-player-target]').replaceChildren(message);player.showModal();player.querySelector('[data-video-close]').focus();return;
    }
    let url, original;
    try { url = new URL(button.dataset.videoSrc); original = new URL(button.dataset.videoLink); } catch { return; }
    const localFile = button.dataset.videoProvider === 'file' && url.origin === location.origin && original.origin === location.origin && /^\/(?:experiencias\/videos\/|settings\/website\/library\/)/.test(url.pathname);
    if (!localFile && (url.protocol !== 'https:' || original.protocol !== 'https:')) return;
    playerTrigger = button;
    player.querySelector('#experience-player-title').textContent = button.dataset.videoTitle;
    player.querySelector('[data-experience-provider]').href = original.href;
    const target = player.querySelector('[data-experience-player-target]');
    const video = document.createElement(button.dataset.videoProvider === 'file' ? 'video' : 'iframe');
    video.src = url.href;
    video.title = 'Video de ' + button.dataset.videoTitle;
    if (video.tagName === 'VIDEO') { video.controls = true; video.preload = 'metadata'; video.playsInline = true; }
    else { video.allowFullscreen = true; video.referrerPolicy = 'no-referrer'; video.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation'); }
    video.addEventListener('error', () => {
        const message = document.createElement('p');
        message.textContent = 'Este video no está disponible. Puedes abrirlo en el proveedor o cerrar esta ventana para continuar.';
        message.setAttribute('role', 'status');
        target.replaceChildren(message);
    });
    target.replaceChildren(video);
    player.showModal();
    player.querySelector('[data-video-close]').focus();
}
document.addEventListener('click', event => {
    const button = event.target.closest('[data-experience-video]');
    if (button) openVideo(button);
});
function imageFailed(image) {
    const parent = image.closest('[data-experience-image]');
    if (parent) { image.hidden = true; const fallback = parent.querySelector('[data-image-fallback]'); if (fallback) fallback.hidden = false; }
}
document.addEventListener('error', event => { if (event.target.tagName === 'IMG') imageFailed(event.target); }, true);
for (const image of document.querySelectorAll('[data-experience-image] img')) if (image.complete && !image.naturalWidth) imageFailed(image);
if (root) {
    const state = JSON.parse(root.querySelector('[data-experience-state]').textContent);
    const known = new Map([...state.items, ...state.comparison].map(item => [Number(item.id), item]));
    const selected = new Set(state.comparison.map(item => Number(item.id)));
    const results = root.querySelector('[data-experience-results]');
    const comparison = root.querySelector('[data-experience-comparison]');
    const bar = root.querySelector('[data-experience-comparebar]');
    const status = root.querySelector('[data-experience-status]');
    const error = root.querySelector('[data-experience-error]');
    const loading = root.querySelector('[data-experience-loading]');
    let controller, sequence = 0, retryUrl, retryComparison = false, busy = false;
    const selectedUrl = (href = location.href) => {
        const url = new URL(href, location.origin);
        url.searchParams.delete('compare[]'); url.searchParams.delete('compare');
        for (const key of [...url.searchParams.keys()]) if (/^compare\[/.test(key)) url.searchParams.delete(key);
        for (const id of selected) url.searchParams.append('compare[]', id);
        return url;
    };
    function urlState() { history.replaceState(null, '', selectedUrl()); }
    function enhance() {
        results.querySelectorAll('[data-experience-video]').forEach(button => button.hidden = false);
        sync();
    }
    function sync() {
        const list = bar.querySelector('[data-experience-compare-items]');
        list.replaceChildren();
        for (const id of selected) {
            const item = known.get(id);
            if (!item) continue;
            const li = document.createElement('li'), button = document.createElement('button'), title = document.createElement('span'), cross = document.createElement('span');
            button.type = 'button'; button.disabled = busy; button.setAttribute('aria-label', 'Quitar ' + item.name + ' de la comparación');
            title.textContent = item.name; cross.textContent = '×'; cross.setAttribute('aria-hidden', 'true');
            button.append(title, cross); button.addEventListener('click', () => { change(id, false); (bar.querySelector('li button') || (bar.hidden ? root.querySelector('[name="compare[]"]') : bar.querySelector('[data-experience-clear]')))?.focus(); }); li.append(button); list.append(li);
        }
        bar.hidden = selected.size === 0;
        bar.querySelector('[data-experience-compare-count]').textContent = selected.size + ' de 3 experiencias seleccionadas';
        const action = bar.querySelector('[data-experience-compare]'); action.disabled = busy || selected.size < 2;
        bar.querySelector('[data-experience-clear]').disabled = busy;
        action.title = selected.size < 2 ? 'Selecciona al menos dos experiencias' : '';
        for (const box of root.querySelectorAll('[name="compare[]"]')) { box.checked = selected.has(Number(box.value)); box.disabled = busy || (selected.size >= 3 && !box.checked); }
        requestAnimationFrame(syncSpace);
    }
    new ResizeObserver(syncSpace).observe(bar);
    function syncSpace() { document.body.style.setProperty('--experience-compare-space', bar.hidden ? '0px' : bar.offsetHeight + 30 + 'px'); }
    function change(id, checked) {
        if (busy) { sync(); return; }
        if (checked && selected.size >= 3) { status.textContent = 'Puedes comparar hasta tres experiencias. Quita una para elegir otra.'; sync(); return; }
        checked ? selected.add(id) : selected.delete(id);
        comparison.hidden = true; urlState(); sync();
        status.textContent = selected.size ? selected.size + (selected.size === 1 ? ' experiencia seleccionada.' : ' experiencias seleccionadas.') + ' Selecciona al menos dos para comparar.' : 'Selección de comparación vacía.';
    }
    async function load(href, { push = true, compare = false } = {}) {
        controller?.abort(); controller = new AbortController(); const current = ++sequence;
        const url = new URL(href, location.origin); retryUrl = url.href; retryComparison = compare;
        busy = true; sync(); results.setAttribute('aria-busy', 'true'); loading.hidden = false; error.hidden = true;
        status.textContent = compare ? 'Preparando comparación…' : 'Consultando experiencias…';
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal, cache: 'no-store' });
            if (!response.ok) throw Error('No se pudo actualizar');
            const data = await response.json();
            if (!Array.isArray(data.items) || !Array.isArray(data.comparison) || typeof data.html !== 'string' || typeof data.comparison_html !== 'string') throw Error('Respuesta incompleta');
            if (current !== sequence) return;
            for (const item of [...data.items, ...data.comparison]) known.set(Number(item.id), item);
            selected.clear(); for (const item of data.comparison) selected.add(Number(item.id));
            // Both fragments are same-origin server-rendered Blade, with escaped public DTO fields.
            results.innerHTML = data.html; comparison.innerHTML = data.comparison_html;
            comparison.hidden = !compare || selected.size < 2;
            const committed = selectedUrl(url); if (push) history.pushState(null, '', committed); else history.replaceState(null, '', committed);
            const type = String(data.active_type_id ?? url.searchParams.get('event_type_id') ?? '');
            root.querySelectorAll('[data-experience-filters] a').forEach(link => {
                const active = (link.dataset.experienceType ?? new URL(link.href).searchParams.get('event_type_id') ?? '') === type;
                active ? link.setAttribute('aria-current', 'true') : link.removeAttribute('aria-current');
            });
            status.textContent = data.unavailable_count ? 'Una experiencia seleccionada dejó de estar disponible. Puedes elegir otra.' : data.total + (data.total === 1 ? ' experiencia disponible' : ' experiencias disponibles') + ' para esta selección.';
            const filters = root.querySelector('[data-experience-filters]'); if (filters) filters.hidden = !data.has_packages;
            enhance();
            if (compare && selected.size >= 2) { const title = comparison.querySelector('h2'); title.focus({ preventScroll: true }); title.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' }); }
        } catch (failure) {
            if (failure.name !== 'AbortError' && current === sequence) { error.hidden = false; status.textContent = 'La consulta no se completó. Los resultados anteriores siguen disponibles.'; }
        } finally { if (current === sequence) { busy = false; results.removeAttribute('aria-busy'); loading.hidden = true; sync(); } }
    }
    root.addEventListener('click', event => {
        const link = event.target.closest('[data-experience-filter], [data-experience-pagination] a');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault(); void load(selectedUrl(link.href));
    });
    root.addEventListener('change', event => { if (event.target.matches('[name="compare[]"]')) change(Number(event.target.value), event.target.checked); });
    root.querySelector('[data-experience-clear]').addEventListener('click', () => { if (busy) return; selected.clear(); comparison.hidden = true; urlState(); sync(); root.querySelector('[name="compare[]"]')?.focus(); status.textContent = 'Selección de comparación vacía.'; });
    root.querySelector('[data-experience-compare]').addEventListener('click', () => { if (selected.size >= 2) void load(selectedUrl(), { compare: true }); });
    root.querySelector('[data-experience-retry]').addEventListener('click', () => void load(retryUrl, { compare: retryComparison }));
    window.addEventListener('popstate', () => void load(location.href, { push: false, compare: new URLSearchParams(location.search).getAll('compare[]').length >= 2 }));
    enhance();
}
