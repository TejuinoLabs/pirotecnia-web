import {openMediaViewer,closeMediaViewer} from './media-viewer.js';
const root = document.querySelector('[data-portfolio-gallery]');
if (root) initializeGallery(root);

function initializeGallery(root) {
    const find = selector => root.querySelector(selector) || (selector === '#gallery-title' ? document.querySelector(selector) : null);
    const results = find('[data-portfolio-results]');
    const form = find('[data-portfolio-filters]');
    const status = find('[data-portfolio-status]');
    const failure = find('[data-portfolio-error]');
    const skeleton = find('[data-portfolio-loading]');
    let activeViewer;
    const advanced = find('[data-gallery-advanced]');
    const endpoint = new URL(root.dataset.endpoint, location.origin);
    let payload, listingController, viewerController, listingUrl = location.href, attemptedUrl = location.href;
    let selected = null, opener = null, busy = false;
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
        if (card && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0) {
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
        closeMediaViewer();
        void loadListing(location.href, 'none');
    });
    find('[data-gallery-explore]')?.addEventListener('click', event => {
        event.preventDefault();
        find('#gallery-content').scrollIntoView({behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
        find('#gallery-title').focus({preventScroll: true});
    });


    async function openPublication(id) {
        const item=payload.items.find(item=>String(item.id)===String(id));if(!item)return;
        viewerController?.abort();const controller=new AbortController();viewerController=controller;
        const position=payload.items.indexOf(item),actions=[
          {label:'← Publicación anterior',run:()=>navigatePublication(-1,id),disabled:position===0&&!payload.previous},
          {label:'Publicación siguiente →',run:()=>navigatePublication(1,id),disabled:position===payload.items.length-1&&!payload.next}
        ];
        const options={trigger:opener,label:`Galería · ${position+1} de ${payload.items.length} publicaciones`,onClose:()=>{viewerController?.abort();selected=null;},actions};
        activeViewer=openMediaViewer([],options);activeViewer.dialog.dataset.publication=String(id);activeViewer.setLoading('Cargando publicación…');
        const timeout=setTimeout(()=>controller.abort(),20000);
        try{
            const url=new URL(item.read_url||item.url,location.href);if(url.origin!==location.origin)throw Error('publication');
            const response=await fetch(url,{headers:{Accept:'application/json'},signal:controller.signal,cache:'no-store'});if(!response.ok)throw Error('publication');
            const data=await response.json();if(controller!==viewerController||controller.signal.aborted)return;selected=data.event;
            const media=selected.media.filter(m=>m.image||m.video).map(m=>({...m,title:m.title||selected.title,description:[m.description,selected.description,selected.public_location].filter(Boolean).join(' · '),poster:m.video?.thumbnail||selected.cover?.image}));
            const index=new URL(listingUrl).searchParams.get('kind')==='video'?Math.max(0,media.findIndex(m=>m.video)):0;
            activeViewer=openMediaViewer(media,{...options,index,actions:[...actions,{label:'Quiero un espectáculo similar',url:selected.organizer_url},{label:'Abrir publicación',url:selected.url},
             {label:'Compartir',run:async()=>{try{const url=new URL(selected.url,location.href);if(url.origin!==location.origin)return;if(navigator.share)await navigator.share({title:selected.title,url:url.href});else{await navigator.clipboard.writeText(url.href);activeViewer.state('ready','Enlace copiado.');}}catch(error){if(error.name!=='AbortError')activeViewer.state('ready','Puedes compartir desde Abrir publicación.');}}}
            ]});
        }catch(error){if(controller!==viewerController)return;if(activeViewer?.dialog.open)activeViewer.setError('Esta publicación no está disponible ahora. Puede haber cambiado o la conexión falló.',()=>void openPublication(id));}
        finally{clearTimeout(timeout);}
    }
    async function navigatePublication(direction,id){
        if(busy)return;const index=payload.items.findIndex(item=>String(item.id)===String(id)),next=payload.items[index+direction];if(next)return openPublication(next.id);
        const page=direction>0?payload.next:payload.previous;if(!page)return;
        if(await loadListing(page,'push')){const item=direction>0?payload.items[0]:payload.items.at(-1);if(item)return openPublication(item.id);}
        else activeViewer?.state('ready','No pudimos cargar más publicaciones. Intenta de nuevo.');
    }
}
