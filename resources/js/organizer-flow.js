import '../css/package-showcase.css';
import '../css/organizer-flow.css';
import './package-showcase.js';
import { organizerPayload } from './event-organizer.js';

const form = document.querySelector('[data-organizer-flow]');
const node = (tag, text, className) => { const e = document.createElement(tag); if (text !== undefined) e.textContent = text; if (className) e.className = className; return e; };
const money = cents => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(cents) / 100);
const normalizeText = text => String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es');
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
async function requestJson(url, options = {}) {
    const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), ...options.headers } });
    let body; try { body = await response.json(); } catch { body = {}; }
    if (!response.ok) throw Object.assign(Error(response.status >= 500 ? 'No pudimos confirmar la operación. Conservamos tus selecciones.' : response.status === 419 ? 'Tu sesión venció. Conservamos la información de esta pestaña; vuelve a iniciar sesión antes de continuar.' : Object.values(body.errors || {}).flat().join(' ') || body.message || 'No se completó la operación.'), { status: response.status, fields: body.errors || {} });
    return body;
}
if (form) {
    const initial = JSON.parse(form.querySelector('[data-flow-initial]').textContent);
    const field = name => form.elements.namedItem(name);
    const value = name => field(name)?.value || '';
    const set = (name, text) => { const e = field(name); if (e) e.value = text ?? ''; };
    const steps = [...form.querySelectorAll('[data-flow-step]')];
    const labels = ['Tu celebración', 'Tu experiencia', 'Personalización', 'Tus datos', 'Tu propuesta'];
    const stages = ['celebration', 'experience', 'preferences', 'contact', 'review'];
    const next = form.querySelector('[data-flow-next]'), back = form.querySelector('[data-flow-back]'), submit = form.querySelector('[data-flow-submit]');
    const error = form.querySelector('[data-flow-error]'), errorText = form.querySelector('[data-flow-error-text]');
    const dialog = document.querySelector('[data-flow-dialog]'), dialogBody = dialog.querySelector('[data-flow-dialog-body]');
    const summaryDetails = form.querySelector('[data-flow-summary]');
    const references = new Map(), productReferences = new Map(), packages = new Map(), comparison = new Set();
    if (initial.selectedPackage) packages.set(Number(initial.selectedPackage.package_id), initial.selectedPackage);
    let selectedPackage = initial.selectedPackage, rememberedPackage = selectedPackage;
    let step = 0, furthest = 0, dirty = false, busy = false, pending = null, complete = false, lastEstimate = null, estimateStale = false;
    let estimateController, estimateSequence = 0, estimateTimer, packageTimer, dialogTrigger, leaving;
    let recoveryUrl = initial.recoveryUrl;
    const draftKey = 'psr-organizer-preferences-v2', pendingKey = 'psr-organizer-pending-v2';
    const storage = { get(key) { try { return JSON.parse(sessionStorage.getItem(key)); } catch { return null; } }, set(key, item) { try { sessionStorage.setItem(key, JSON.stringify(item)); } catch {} }, remove(key) { try { sessionStorage.removeItem(key); } catch {} } };
    const analytics = name => document.dispatchEvent(new CustomEvent('psr:organizer-analytics', { detail: { name, stage: stages[step] } }));
    const shortDate = date => date ? new Intl.DateTimeFormat('es-MX', { dateStyle: 'long' }).format(new Date(date + 'T12:00:00')) : '';
    const savedSelections = storage.get(draftKey), savedPending = storage.get(pendingKey);
    const resume = document.querySelector('[data-flow-resume]'), pendingRecovery = document.querySelector('[data-flow-pending-recovery]');
    resume.hidden = !savedSelections || savedSelections.expires < Date.now();
    pendingRecovery.hidden = !savedPending || savedPending.expires < Date.now();

    function go(index, focus = true) {
        if (busy || pending || complete) return;
        if (index > step) for (let i = 0; i < index; i++) if (!valid(i)) { index = i; break; }
        step = Math.max(0, Math.min(4, index)); furthest = Math.max(furthest, step);
        steps.forEach((section, i) => section.hidden = i !== step);
        form.querySelector('[data-flow-step-label]').textContent = `Paso ${step + 1} de 5 · ${labels[step]}`;
        form.querySelector('progress').value = step + 1;
        form.querySelectorAll('.flow-stepper [data-flow-go]').forEach(button => { const i = Number(button.dataset.flowGo); button.disabled = i > furthest; i === step ? button.setAttribute('aria-current', 'step') : button.removeAttribute('aria-current'); button.toggleAttribute('data-complete', i < step); });
        back.hidden = step === 0; next.hidden = step === 4; submit.hidden = step !== 4;
        next.textContent = step === 3 ? 'Revisar mi propuesta →' : 'Continuar →';
        const welcome = document.querySelector('[data-flow-welcome]'); welcome.hidden = step > 0;
        if (step === 1 && value('organizer[experience]') === 'packages' && !loaders.packages.loaded) void loadChoices('packages');
        if (step === 2 && value('organizer[experience]') === 'custom') { form.querySelector('[data-flow-visual]').open = true; if (!loaders.references.loaded && !loaders.references.loading) void loadChoices('references'); }
        updateSummary(); if (step === 4) review();
        if (focus) { steps[step].querySelector('legend').focus({ preventScroll: true }); form.querySelector('.flow-stepper').scrollIntoView({ block: 'start', behavior: 'instant' }); }
    }
    function errorStage(name) {
        if (/^(name|phone|email|notes|consent)$/.test(name) || name.includes('preferred_contact')) return 3;
        if (name.includes('package_id') || name.includes('experience')) return 1;
        if (/budget|colors|style|moments|references|intensity|lower_sound|service_ids/.test(name)) return 2;
        return 0;
    }
    function focusField(name) {
        const index = errorStage(name); go(index, false);
        let e = field(name);
        if (e instanceof RadioNodeList) e = [...e].find(n => n.checked) || e[0];
        if (e?.type === 'hidden') e = e.closest('[data-geo-combo]')?.querySelector('[role=combobox]') || steps[index].querySelector('legend');
        (e || steps[index].querySelector('legend')).focus();
    }
    function clearErrors() {
        error.hidden = true; form.querySelector('[data-flow-error-links]').replaceChildren();
        form.querySelectorAll('[aria-invalid]').forEach(e => e.removeAttribute('aria-invalid'));
    }
    function showError(message, fields = {}) {
        error.hidden = false; errorText.textContent = message;
        const list = form.querySelector('[data-flow-error-links]'); list.replaceChildren();
        for (const [key, messages] of Object.entries(fields)) {
            const name = key.split('.').map((part, i) => i ? '[' + part + ']' : part).join('');
            let e = field(name); if (e instanceof RadioNodeList) e = e[0]; e?.setAttribute?.('aria-invalid', 'true');
            const li = node('li'), button = node('button', messages.join(' ')); button.type = 'button'; button.addEventListener('click', () => focusField(name)); li.append(button); list.append(li);
        }
        const first = Object.keys(fields)[0];
        if (first) focusField(first.split('.').map((part, i) => i ? '[' + part + ']' : part).join(''));
        else error.focus();
    }
    function valid(index) {
        if (index === 0) {
            for (const [name, text] of [['organizer[event_type_id]', 'Selecciona el tipo de celebración.'], ['organizer[state_id]', 'Selecciona un estado del catálogo.'], ['organizer[municipality_id]', 'Selecciona un municipio del estado elegido.']]) if (!value(name)) { showError(text, { [name.replaceAll('[', '.').replaceAll(']', '')]: [text] }); return false; }
        }
        if (index === 1 && !value('organizer[experience]')) { showError('Elige cómo quieres preparar tu experiencia.', { 'organizer.experience': ['Selecciona una modalidad.'] }); return false; }
        if (index === 1 && value('organizer[experience]') === 'packages' && !value('organizer[package_id]')) { showError('Selecciona una experiencia o elige personalizar tu propuesta.', {'organizer.package_id':['Selecciona una experiencia publicada.']}); return false; }
        if (index === 2 && document.querySelector('[data-flow-budget-custom]').hidden === false && !budgetAmount()) { showError('Escribe un presupuesto válido en MXN.', { budget: ['Revisa el importe.'] }); return false; }
        for (const e of steps[index].querySelectorAll('input,textarea,select')) if (!e.disabled && e.type !== 'hidden' && !e.checkValidity()) { showError(e.validationMessage, { [e.name.replaceAll('[', '.').replaceAll(']', '')]: [e.validationMessage] }); e.setAttribute('aria-invalid', 'true'); e.reportValidity(); e.focus(); return false; }
        if (index === 3 && (value('phone').replace(/\D/g, '').length < 10 || value('phone').replace(/\D/g, '').length > 15)) { showError('Revisa el teléfono: debe contener entre 10 y 15 dígitos.', { phone: ['Escribe un teléfono válido.'] }); return false; }
        return true;
    }
    function choicesData() {
        const data = organizerPayload(form);
        if (data.experience !== 'packages') data.package_id = null;
        return data;
    }
    function savePreferences() {
        const colors = [...form.querySelectorAll('[name="organizer[colors][]"][type=checkbox]:checked')].map(e => e.value);
        storage.set(draftKey, { expires: Date.now() + 86400000, event_type_id: value('organizer[event_type_id]'), experience: value('organizer[experience]'), package_id: selectedPackage?.package_id || null, package_option_keys:selectedPackage?.chosen_options||[], references: [...references.keys()], product_references: [...productReferences.keys()], colors, style: value('organizer[style]'), intensity: value('organizer[intensity]') });
    }
    function changed() { if (complete || busy || pending) return; dirty = true; clearErrors(); savePreferences(); updateSummary(); if (step === 4) review(); scheduleEstimate(); }

    const geo = { state: { items: initial.states, index: -1 }, municipality: { items: [], index: -1 } };
    let geoController, geoSequence = 0;
    function renderGeo(kind) {
        const wrapper = form.querySelector(`[data-geo-combo="${kind}"]`), input = wrapper.querySelector('[role=combobox]'), list = wrapper.querySelector('ul');
        const term = normalizeText(input.value); geo[kind].visible = geo[kind].items.filter(item => normalizeText(item.name).includes(term)).slice(0, 30); geo[kind].index = -1;
        list.replaceChildren();
        for (const item of geo[kind].visible) { const li = node('li'), button = node('button', item.name); button.type = 'button'; button.id = 'geo-' + kind + '-' + item.id; button.setAttribute('role', 'option'); button.setAttribute('aria-selected', 'false'); button.addEventListener('click', () => selectGeo(kind, item)); li.append(button); list.append(li); }
        if (!list.children.length) list.append(node('li', 'No hay coincidencias en el catálogo.'));
        list.hidden = false; input.setAttribute('aria-expanded', 'true');
    }
    function closeGeo(kind) { const wrapper = form.querySelector(`[data-geo-combo="${kind}"]`); wrapper.querySelector('ul').hidden = true; wrapper.querySelector('[role=combobox]').setAttribute('aria-expanded', 'false'); wrapper.querySelector('[role=combobox]').removeAttribute('aria-activedescendant'); }
    function selectGeo(kind, item, notify = true) {
        const wrapper = form.querySelector(`[data-geo-combo="${kind}"]`); wrapper.querySelector('[role=combobox]').value = item.name;
        const name = kind === 'state' ? 'organizer[state_id]' : 'organizer[municipality_id]'; const previous = value(name); set(name, item.id); set(kind, item.name); closeGeo(kind);
        if (kind === 'state' && previous !== item.id) { set('organizer[municipality_id]', ''); set('municipality', ''); document.querySelector('#flow-municipality').value = ''; void loadMunicipalities(item.id); }
        if (notify) changed();
    }
    async function loadMunicipalities(stateId, restoreId) {
        geoController?.abort(); geoController = new AbortController(); const sequence = ++geoSequence;
        const input = document.querySelector('#flow-municipality'), status = form.querySelector('[data-geo-status]'), retry = form.querySelector('[data-geo-retry]');
        input.disabled = true; status.textContent = 'Cargando municipios…'; retry.hidden = true;
        try { const data = await requestJson(form.dataset.geographyUrl + '?' + new URLSearchParams({ state: stateId }), { signal: geoController.signal }); if (sequence !== geoSequence) return; geo.municipality.items = data.items; input.disabled = false; input.placeholder = 'Busca y selecciona un municipio'; status.textContent = ''; if (restoreId) { const selected = data.items.find(item => item.id === restoreId); if (selected) selectGeo('municipality', selected, false); } }
        catch (e) { if (e.name !== 'AbortError' && sequence === geoSequence) { status.textContent = 'No se pudieron cargar los municipios. Conservamos el estado elegido.'; retry.hidden = false; } }
    }
    for (const kind of ['state', 'municipality']) {
        const wrapper = form.querySelector(`[data-geo-combo="${kind}"]`), input = wrapper.querySelector('[role=combobox]');
        input.addEventListener('focus', () => renderGeo(kind));
        input.addEventListener('input', () => { set(kind === 'state' ? 'organizer[state_id]' : 'organizer[municipality_id]', ''); set(kind, ''); if (kind === 'state') { set('organizer[municipality_id]', ''); set('municipality', ''); document.querySelector('#flow-municipality').disabled = true; document.querySelector('#flow-municipality').value = ''; } renderGeo(kind); changed(); });
        input.addEventListener('keydown', event => {
            if (event.key === 'Escape') { closeGeo(kind); return; }
            if (event.key === 'Tab') { closeGeo(kind); return; }
            if (['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key)) {
                event.preventDefault(); if (wrapper.querySelector('ul').hidden) renderGeo(kind);
                if (event.key === 'Enter') { const item = geo[kind].visible?.[geo[kind].index]; if (item) selectGeo(kind, item); return; }
                const length = geo[kind].visible.length; if (!length) return; geo[kind].index = (geo[kind].index + (event.key === 'ArrowDown' ? 1 : -1) + length) % length;
                wrapper.querySelectorAll('[role=option]').forEach((button, i) => button.setAttribute('aria-selected', String(i === geo[kind].index)));
                const active = wrapper.querySelectorAll('[role=option]')[geo[kind].index]; input.setAttribute('aria-activedescendant', active.id); active.scrollIntoView({ block: 'nearest' });
            }
        });
        document.addEventListener('pointerdown', e => { if (!wrapper.contains(e.target)) closeGeo(kind); });
    }
    form.querySelector('[data-geo-retry]').addEventListener('click', () => void loadMunicipalities(value('organizer[state_id]')));
    const oldState = initial.states.find(item => item.id === value('organizer[state_id]'));
    if (oldState) { document.querySelector('#flow-state').value = oldState.name; set('state', oldState.name); void loadMunicipalities(oldState.id, value('organizer[municipality_id]')); }

    const loaders = { products: {page:1, loaded:false, all:true, controller:null, sequence:0}, packages: { page: 1, loaded: false, all: false, controller: null, sequence: 0 }, references: { page: 1, loaded: false, all: true, controller: null, sequence: 0 } };
    function placeholder() { const e = node('span', '✧'); e.setAttribute('aria-hidden', 'true'); return e; }
    function image(parent, cover) { if (!cover?.image) { parent.append(placeholder()); return; } const img = node('img'); img.src = cover.image; img.alt = cover.alt || ''; img.width = 640; img.height = 480; img.loading = 'lazy'; img.decoding = 'async'; img.addEventListener('error', () => parent.replaceChildren(placeholder())); parent.append(img); }
    function videoButton(item, title) { if (!item?.video) return null; const b = node('button', 'Ver video'); b.type = 'button'; b.className = 'experience-button-secondary'; b.dataset.experienceVideo = ''; b.dataset.videoSrc = item.video.embed; b.dataset.videoProvider = item.video.provider; b.dataset.videoLink = item.video.url; b.dataset.videoTitle = title; return b; }
    function openDialog(title, trigger) { dialogTrigger = trigger || document.activeElement; dialog.querySelector('h2').textContent = title; dialogBody.replaceChildren(); dialog.showModal(); dialog.querySelector('[data-flow-dialog-close]').focus(); }
    dialog.querySelector('[data-flow-dialog-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { dialogBody.replaceChildren(); dialogTrigger?.focus({ preventScroll: true }); });
    function packageDetails(p, trigger) {
        openDialog(p.name, trigger); analytics('package_viewed');
        if (p.cover) { const img = node('img'); img.src = p.cover.image; img.alt = p.cover.alt; img.width = 640; img.height = 480; dialogBody.append(img); }
        dialogBody.append(node('p', p.description || p.summary), node('strong', p.price.label));
        const ul = node('ul'); for (const feature of p.features) ul.append(node('li', feature)); dialogBody.append(ul);
        if (p.event_types.length) dialogBody.append(node('p', 'Eventos recomendados: ' + p.event_types.map(t => t.name).join(', ')));
        if (p.commercial_terms) dialogBody.append(node('p', p.commercial_terms));
        const video = videoButton(p.video, p.name); if (video) dialogBody.append(video);
        const choose = node('button', 'Seleccionar experiencia', 'web-button'); choose.type = 'button'; choose.addEventListener('click', () => { choosePackage(p); dialog.close(); }); dialogBody.append(choose);
    }
    function card(item, kind) {
        const card = node('article', undefined, 'flow-choice-card'); card.dataset.choiceId = item.id;
        const selections = kind === 'products' ? productReferences : references; const isPackage = kind === 'packages'; const title = item.name || item.title;
        if (isPackage ? Number(value('organizer[package_id]')) === item.package_id : selections.has(Number(item.id))) card.dataset.selected = 'true';
        const visual = node('div', undefined, 'flow-choice-image'); image(visual, item.cover);
        const body = node('div', undefined, 'flow-choice-body'); body.append(node('h3', title), node('p', item.summary || item.description || ''));
        if (isPackage) { body.append(node('strong', item.price.label)); if (item.event_types.length) body.append(node('p', item.event_types.map(t => t.name).join(' · '))); packages.set(Number(item.package_id), item); }
        const actions = node('div', undefined, 'flow-choice-actions');
        const select = node('button', isPackage ? (Number(value('organizer[package_id]')) === item.package_id ? 'Elegida ✓' : 'Seleccionar') : (selections.has(Number(item.id)) ? 'Seleccionada ✓' : 'Me gusta esta referencia'), 'web-button'); select.type = 'button';
        select.setAttribute('aria-pressed', String(isPackage ? Number(value('organizer[package_id]')) === item.package_id : selections.has(Number(item.id))));
        select.addEventListener('click', () => {
            if (isPackage) choosePackage(item);
            else { if (selections.has(Number(item.id))) selections.delete(Number(item.id)); else if ((references.size + productReferences.size) >= 12) { showError('Puedes seleccionar hasta doce referencias visuales.'); return; } else selections.set(Number(item.id), item); syncReferences(); renderChoices(kind, loaders[kind].items); form.querySelector(`[data-flow-${kind === 'products' ? 'product' : 'reference'}-items] [data-choice-id="${item.id}"] button`)?.focus({preventScroll:true}); changed(); }
        }); actions.append(select);
        if (isPackage) { const detail = node('button', 'Ver detalles', 'experience-text-button'); detail.type = 'button'; detail.addEventListener('click', () => packageDetails(item, detail)); actions.append(detail); }
        const video = videoButton(item.video, title); if (video) actions.append(video); body.append(actions);
        if (isPackage) { const label = node('label'), input = node('input'); input.type = 'checkbox'; input.checked = comparison.has(item.id); input.disabled = comparison.size >= 3 && !input.checked; input.setAttribute('aria-label', 'Comparar ' + title); input.addEventListener('change', () => { input.checked ? comparison.add(item.id) : comparison.delete(item.id); renderChoices(kind, loaders[kind].items); syncComparison(); form.querySelector(`[data-flow-package-items] [data-choice-id="${item.id}"] input[type=checkbox]`)?.focus({preventScroll:true}); }); label.append(input, node('span', 'Comparar')); body.append(label); }
        card.append(visual, body); return card;
    }
    function renderChoices(kind, items = []) {
        const target = form.querySelector(`[data-flow-${kind === 'packages' ? 'package' : (kind === 'products' ? 'product' : 'reference')}-items]`); target.replaceChildren();
        if (!items.length) { const empty = node('div', undefined, 'flow-empty'); empty.append(node('h3', kind === 'packages' ? 'Diseñemos una experiencia para ti' : 'Tu idea también cuenta'), node('p', kind === 'packages' ? 'Puedes explorar otras experiencias, personalizar tus preferencias o pedir una recomendación.' : 'Comparte tus colores e ideas. Nuestro equipo preparará una propuesta para tu celebración.')); if (kind === 'packages') { const b = node('button', 'Personalizar mi experiencia', 'experience-button-secondary'); b.type = 'button'; b.addEventListener('click', () => { field('organizer[experience]').value = 'custom'; modeChanged(); changed(); }); empty.append(b); } target.append(empty); }
        else items.forEach(item => target.append(card(item, kind)));
    }
    async function loadChoices(kind, page = 1) {
        const loader = loaders[kind]; loader.loading = true; loader.controller?.abort(); loader.controller = new AbortController(); const sequence = ++loader.sequence;
        const status = form.querySelector(`[data-flow-${kind}-status]`), retry = form.querySelector(`[data-flow-${kind}-retry]`);
        status.textContent = kind === 'packages' ? 'Consultando experiencias…' : 'Consultando referencias visuales…'; retry.hidden = true;
        const query = new URLSearchParams({ kind, page }); if (!loader.all && value('organizer[event_type_id]')) query.set('event_type_id', value('organizer[event_type_id]'));
        if (kind === 'packages' && form.querySelector('[data-flow-package-search]').value) query.set('q', form.querySelector('[data-flow-package-search]').value);
        try { const data = await requestJson(form.dataset.optionsUrl + '?' + query, { signal: loader.controller.signal }); if (sequence !== loader.sequence) return; loader.loading = false; loader.loaded = true; loader.page = data.page; loader.lastPage = data.last_page; loader.items = data.items; renderChoices(kind, data.items); status.textContent = data.total ? data.total + (kind === 'packages' ? ' experiencias para explorar.' : ' referencias disponibles.') : ''; form.querySelector(`[data-flow-${kind}-page]`).textContent = data.total ? `Página ${data.page} de ${data.last_page}` : ''; form.querySelector(`[data-flow-${kind}-prev]`).disabled = data.page <= 1; form.querySelector(`[data-flow-${kind}-next]`).disabled = data.page >= data.last_page; }
        catch (e) { if (sequence === loader.sequence) loader.loading = false; if (e.name !== 'AbortError' && sequence === loader.sequence) { status.textContent = 'No pudimos actualizar el contenido. Conservamos tus selecciones.'; retry.hidden = false; } }
    }
    for (const kind of ['packages', 'references', 'products']) {
        for (const [suffix, increment] of [['prev', -1], ['next', 1]]) form.querySelector(`[data-flow-${kind}-${suffix}]`).addEventListener('click', () => void loadChoices(kind, Math.max(1, loaders[kind].page + increment)));
        form.querySelector(`[data-flow-${kind}-retry]`).addEventListener('click', () => void loadChoices(kind, loaders[kind].page));
    }
    function choosePackage(p) { selectedPackage = p; rememberedPackage = p; packages.set(Number(p.package_id), p); set('organizer[package_id]', p.package_id); field('organizer[experience]').value = 'packages'; modeChanged(false); renderSelectedPackage(); if (loaders.packages.items) renderChoices('packages', loaders.packages.items); changed(); }
    function renderSelectedPackage() { const target = form.querySelector('[data-flow-selected-package]'); target.replaceChildren(); if (!selectedPackage) return; const box = node('div', undefined, 'flow-selected-package'); if (selectedPackage.cover) { const img = node('img'); img.src = selectedPackage.cover.image; img.alt = selectedPackage.cover.alt; img.width = 72; img.height = 64; box.append(img); } const text = node('div'); text.append(node('strong', selectedPackage.name), node('p', selectedPackage.price.label)); const remove = node('button', 'Cambiar', 'experience-text-button'); remove.type = 'button'; remove.addEventListener('click', () => go(1)); box.append(text, remove); target.append(box);
        const previous = selectedPackage.chosen_options || [];
        const variants = new Map();
        for (const o of selectedPackage.options || []) {
            const label = node('label'); const input = node('input'); input.name='organizer[package_option_keys][]';input.value=o.key;
            input.type=o.kind==='variant'?'radio':'checkbox';
            if(o.kind==='variant'){input.name='package_variant_'+o.group; if(!variants.has(o.group)){const group=node('fieldset');group.append(node('legend',o.group));variants.set(o.group,group);target.append(group);} }
            input.checked=previous.includes(o.key)||(o.kind==='addon'&&o.required);
            if(o.kind==='addon'&&o.required) input.required=true;
            label.append(input,document.createTextNode(o.name+(o.price_delta_cents!=null?' ('+money(o.price_delta_cents)+')':'')));
            if(o.description)label.append(node('small',o.description));
            (o.kind==='variant'?variants.get(o.group):target).append(label);
            input.addEventListener('change',()=>{syncPackageOptions();changed();});
        }
        syncPackageOptions();
    }
    function syncPackageOptions(){
        const target=form.querySelector('[data-flow-selected-package]'); target.querySelectorAll('[data-option-hidden]').forEach(e=>e.remove());
        const chosen=[...target.querySelectorAll('input:checked')].filter(e=>!e.hasAttribute('data-option-hidden')).map(e=>e.value);
        if(selectedPackage)selectedPackage.chosen_options=chosen;
        for(const input of target.querySelectorAll('input[type=radio]:checked')){const hidden=node('input');hidden.type='hidden';hidden.name='organizer[package_option_keys][]';hidden.value=input.value;hidden.dataset.optionHidden='';target.append(hidden);}
    }
    function modeChanged(restore = true) {
        const mode = value('organizer[experience]');
        form.querySelector('[data-flow-packages]').hidden = mode !== 'packages'; form.querySelector('[data-flow-custom]').hidden = mode !== 'custom'; form.querySelector('[data-flow-budget]').hidden = mode !== 'budget';
        if (mode !== 'packages') { rememberedPackage = selectedPackage || rememberedPackage; selectedPackage = null; set('organizer[package_id]', ''); }
        else if (restore && rememberedPackage) { selectedPackage = rememberedPackage; set('organizer[package_id]', selectedPackage.package_id); }
        form.querySelector('[data-flow-visual]').open = mode === 'custom';
        if (mode === 'packages' && step >= 1 && !loaders.packages.loaded) void loadChoices('packages');
        renderSelectedPackage(); if(mode) analytics('experience_mode_selected');
    }
    function syncReferences() { const target = form.querySelector('[data-selected-references]'); target.replaceChildren(); for (const [name,items] of [['visual_reference_ids',references],['product_reference_ids',productReferences]]) for (const id of items.keys()) { const input = node('input'); input.type = 'hidden'; input.name = 'organizer['+name+'][]'; input.value = id; target.append(input); } }
    function syncComparison() { const tools = form.querySelector('[data-flow-compare-tools]'); tools.hidden = !comparison.size; tools.querySelector('p').textContent = comparison.size + ' de 3 experiencias seleccionadas'; form.querySelector('[data-flow-compare]').disabled = comparison.size < 2; }
    form.querySelector('[data-flow-compare-clear]').addEventListener('click', () => { comparison.clear(); renderChoices('packages', loaders.packages.items); syncComparison(); });
    form.querySelector('[data-flow-compare]').addEventListener('click', async event => {
        openDialog('Compara tus experiencias', event.currentTarget); const query = new URLSearchParams; for (const id of comparison) query.append('compare[]', id); dialogBody.append(node('p', 'Preparando comparación…'));
        try { const data = await requestJson(form.dataset.compareUrl + '?' + query); dialogBody.innerHTML = data.comparison_html; for (const link of dialogBody.querySelectorAll('a')) { const url = new URL(link.href, location.origin); if (url.pathname === '/organiza-tu-evento' && url.searchParams.has('package')) { link.textContent = 'Elegir esta experiencia'; link.addEventListener('click', async e => { e.preventDefault(); await selectById(url.searchParams.get('package')); dialog.close(); }); } } if (!data.comparison_html.trim()) dialogBody.replaceChildren(node('p', 'La selección cambió. Revisa las experiencias disponibles.')); }
        catch { dialogBody.replaceChildren(node('p', 'No pudimos actualizar la comparación. Cierra esta ventana e inténtalo nuevamente.')); }
    });
    async function selectById(id) { try { let item = packages.get(Number(id)); if (!item) { const data = await requestJson(form.dataset.optionsUrl + '?' + new URLSearchParams({ kind: 'packages', package_id: id })); item = data.items[0]; } if (item) { choosePackage(item); return true; } showError('Esta experiencia dejó de estar disponible. Elige otra o pide una recomendación.'); } catch { showError('No pudimos consultar esta experiencia. Conservamos tus selecciones; puedes volver a intentar.'); } return false; }
    form.querySelector('[data-flow-all-packages]').addEventListener('click', event => { loaders.packages.all = !loaders.packages.all; event.currentTarget.textContent = loaders.packages.all ? 'Priorizar mi celebración' : 'Explorar otras experiencias'; void loadChoices('packages'); });
    const packageSearch = form.querySelector('[data-flow-package-search]'); packageSearch.addEventListener('input', () => { clearTimeout(packageTimer); packageTimer = setTimeout(() => void loadChoices('packages'), 300); }); packageSearch.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(packageTimer); void loadChoices('packages'); } });
    form.querySelector('[data-flow-product-visual]').addEventListener('toggle', () => {if(form.querySelector('[data-flow-product-visual]').open&&!loaders.products.loaded&&!loaders.products.loading)void loadChoices('products');});
    form.querySelector('[data-flow-visual]').addEventListener('toggle', () => { if (step === 2 && form.querySelector('[data-flow-visual]').open && !loaders.references.loaded && !loaders.references.loading) void loadChoices('references'); });
    form.querySelector('[data-flow-similar-remove]')?.addEventListener('click', () => { set('organizer[portfolio_id]', ''); form.querySelector('[data-flow-similar]').hidden = true; changed(); });

    function budgetAmount() {
        const input = form.querySelector('[data-flow-budget-amount]'); const raw = input.value.trim();
        if (!/^(?:\d{1,9}|\d{1,3}(?:,\d{3}){1,2})(?:\.\d{1,2})?$/.test(raw)) return null;
        const [whole, fraction = ''] = raw.replaceAll(',', '').split('.'); return whole + '.' + fraction.padEnd(2, '0');
    }
    function budgetChanged() { const choice = value('flow_budget_choice'), custom = form.querySelector('[data-flow-budget-custom]'); custom.hidden = choice !== 'custom'; const band = initial.configuration.budget_bands.find(b => b.id === choice); set('organizer[budget_band_id]', band?.id || ''); set('budget', band ? (Number(band.max_cents) / 100).toFixed(2) : choice === 'custom' ? budgetAmount() || '' : ''); changed(); }
    function dateChanged() { const pendingDate = field('organizer[date_pending]').checked; field('requested_date').disabled = pendingDate; field('requested_date').required = !pendingDate; if (pendingDate) set('requested_date', ''); }
    function scheduleEstimate() { estimateStale = Boolean(lastEstimate); updateSummary(); clearTimeout(estimateTimer); estimateController?.abort(); estimateSequence++; if (value('organizer[event_type_id]') && value('organizer[state_id]') && value('organizer[municipality_id]') && value('organizer[experience]')) estimateTimer = setTimeout(() => void estimate(), 400); }
    async function estimate() {
        estimateController?.abort(); estimateController = new AbortController(); const sequence = ++estimateSequence;
        const status = form.querySelector('[data-flow-estimate-status]'), retry = form.querySelector('[data-flow-estimate-retry]'); status.textContent = 'Calculando estimación…'; retry.hidden = true;
        const payload = { organizer: choicesData(), state: value('state'), municipality: value('municipality'), budget: value('budget') || null };
        try { const data = await requestJson(form.dataset.estimateUrl, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload), signal: estimateController.signal }); if (sequence !== estimateSequence) return; lastEstimate = data.data; estimateStale = false; status.textContent = 'Estimación actualizada. Sujeta a revisión profesional.'; updateSummary(); if (step === 4) review(); const target = form.querySelector('[data-flow-recommendations]'); target.replaceChildren(); if (value('organizer[experience]') === 'budget' && lastEstimate.recommended_packages.length) { target.append(node('h3', 'Experiencias que puedes explorar')); for (const p of lastEstimate.recommended_packages) { const button = node('button', p.name + ' · ' + (p.price_label || money(p.price_cents))); button.type = 'button'; button.addEventListener('click', () => void selectById(p.package_id)); target.append(button); } } }
        catch (e) { if (e.name !== 'AbortError' && sequence === estimateSequence) { estimateStale = Boolean(lastEstimate); status.textContent = lastEstimate ? 'Conservamos el cálculo anterior; los últimos cambios están pendientes de calcular.' : 'La estimación está pendiente. Puedes solicitar la revisión del equipo sin este cálculo.'; retry.hidden = false; updateSummary(); } }
    }
    form.querySelector('[data-flow-estimate-retry]').addEventListener('click', () => void estimate());
    function estimateLabel() { if (!lastEstimate || lastEstimate.known_total_cents <= 0) return 'Por determinar'; return (lastEstimate.complete ? 'Estimación: ' : 'Importe parcial: ') + money(lastEstimate.known_total_cents) + ' MXN'; }
    function selections() {
        const data = choicesData(), rows = [];
        const type = form.querySelector('[name="organizer[event_type_id]"]:checked'); if (type) rows.push(['Celebración', type.dataset.typeName, 0]);
        if (value('municipality') && value('state')) rows.push(['Ubicación', value('municipality') + ', ' + value('state'), 0]);
        if (value('requested_date')) rows.push(['Fecha tentativa', shortDate(value('requested_date')), 0]); else if (field('organizer[date_pending]').checked) rows.push(['Fecha', 'Por definir', 0]);
        if (data.experience) rows.push(['Experiencia', selectedPackage?.name || { packages: 'Por recomendar', custom: 'Personalizada', budget: 'Recomendación del equipo' }[data.experience], 1]);
        const preferences = [...data.colors, data.style, ...data.moment_choices, data.intensity].filter(Boolean); if (references.size + productReferences.size) preferences.push((references.size + productReferences.size) + ' referencias visuales'); if (data.lower_sound) preferences.push('Interés en menor impacto sonoro'); if (preferences.length) rows.push(['Preferencias', preferences.join(' · '), 2]);
        const services = [...form.querySelectorAll('[name="organizer[service_ids][]"]:checked')].map(e => e.dataset.serviceName); if (services.length) rows.push(['Servicios', services.join(' · '), 2]);
        if (value('budget')) rows.push(['Tu presupuesto', money(Math.round(Number(value('budget')) * 100)) + ' MXN' + (data.budget_flexible ? ' · Flexible' : ''), 2]); else if (value('flow_budget_choice') === 'unknown') rows.push(['Presupuesto', 'Por definir', 2]);
        return rows;
    }
    function updateSummary() {
        const target = form.querySelector('[data-flow-summary-items]'); target.replaceChildren();
        for (const [label, text, index] of selections()) { const row = node('div', undefined, 'flow-summary-row'), edit = node('button', 'Editar'); edit.type = 'button'; edit.setAttribute('aria-label', 'Editar ' + label.toLowerCase()); edit.addEventListener('click', () => go(index)); row.append(node('dt', label), node('dd', text), edit); target.append(row); }
        form.querySelector('[data-flow-type-label]').textContent = form.querySelector('[name="organizer[event_type_id]"]:checked') ? 'Evento seleccionado: ' + form.querySelector('[name="organizer[event_type_id]"]:checked').dataset.typeName : '';
        form.querySelector('[data-flow-summary-brief]').textContent = selectedPackage?.name || estimateLabel();
        form.querySelector('[data-flow-estimate-total]').textContent = estimateLabel();
        form.querySelector('[data-flow-estimate-state]').textContent = estimateStale ? 'Último cálculo válido; los cambios recientes están por confirmar.' : lastEstimate?.known_total_cents > 0 ? (lastEstimate.complete ? 'Importe comercial preliminar. No es una cotización definitiva.' : 'Algunos conceptos siguen sujetos a revisión.') : 'Nuestro equipo revisará los detalles de tu evento.';
        const lines = form.querySelector('[data-flow-estimate-lines]'); lines.replaceChildren(); if (lastEstimate) { for (const line of lastEstimate.lines) lines.append(node('li', line.name + ': ' + (line.amount_cents === null ? 'Por confirmar' : line.amount_cents === 0 ? 'Sin cargo comercial' : money(line.amount_cents)))); for (const text of lastEstimate.subject_to_review) lines.append(node('li', text + ' · por confirmar')); }
    }
    function review() {
        const target = form.querySelector('[data-flow-review]'); target.replaceChildren();
        for (const [title, index] of [['Tu celebración', 0], ['Tu experiencia', 1], ['Presupuesto y preferencias', 2], ['Contacto', 3]]) { const section = node('section', undefined, 'flow-review-section'), header = node('header'), edit = node('button', 'Editar'); edit.type = 'button'; edit.addEventListener('click', () => go(index)); header.append(node('h2', title), edit); section.append(header); for (const [label, text, group] of selections()) if (group === index || (index === 1 && group === 2 && label === 'Preferencias')) section.append(node('p', label + ': ' + text)); if (index === 1 && selectedPackage?.cover) { const img = node('img'); img.src = selectedPackage.cover.image; img.alt = selectedPackage.cover.alt; img.width = 640; img.height = 480; section.append(img); } if (index === 2) section.append(node('p', 'Estimación comercial: ' + estimateLabel())); if (index === 3) { section.append(node('p', value('name')), node('p', value('phone'))); if (value('email')) section.append(node('p', value('email'))); section.append(node('p', 'Contacto preferido: ' + { whatsapp: 'WhatsApp', phone: 'Llamada', email: 'Correo' }[value('organizer[preferred_contact]')])); } target.append(section); }
    }

    function pendingMeta() { return { uuid: value('request_id'), url: recoveryUrl, expires: Date.now() + 7200000 }; }
    function unlock() { for (const e of form.elements) e.disabled = false; dateChanged(); document.querySelector('#flow-municipality').disabled = !geo.municipality.items.length; syncComparison(); go(step, false); }
    function registered(data) {
        if (!data.confirmation?.folio || !data.url) throw Error('No se confirmó el registro de la solicitud.');
        complete = true; dirty = false; pending = null; storage.remove(draftKey); storage.remove(pendingKey); resume.hidden = true; pendingRecovery.hidden = true;
        form.hidden = true; const target = document.querySelector('[data-flow-confirmation]'); target.hidden = false; target.replaceChildren(node('h2', '¡Tu celebración está un paso más cerca!'), node('p', 'Tu solicitud quedó registrada.'), node('strong', data.confirmation.folio), node('p', data.confirmation.occasion + ' · ' + (data.confirmation.date || 'Fecha por definir') + ' · ' + data.confirmation.municipality), node('p', data.confirmation.status), node('p', 'Contacto registrado: ' + { whatsapp: 'WhatsApp', phone: 'Llamada', email: 'Correo' }[data.confirmation.preferred_contact]), node('p', 'Nuestro equipo revisará los detalles y continuará contigo por el medio que elegiste.'));
        const link = node('a', 'Consultar mi solicitud', 'web-button'); link.href = data.url; const gallery = node('a', 'Explorar la galería', 'experience-button-secondary'); gallery.href = '/galeria'; const home = node('a', 'Regresar al inicio', 'experience-link'); home.href = '/'; const again = node('a', 'Preparar otra propuesta', 'experience-link'); again.href = '/organiza-tu-evento'; target.append(link, gallery, home, again); history.replaceState(null, '', data.url); target.focus(); target.scrollIntoView({ block: 'start' }); analytics('request_submitted');
    }
    async function send() {
        if (busy || !pending) return; busy = true; clearErrors(); form.querySelector('[data-flow-submitting]').textContent = 'Registrando tu solicitud…'; form.querySelector('[data-flow-retry]').hidden = true;
        for (const e of form.elements) e.disabled = true;
        storage.set(pendingKey, pendingMeta());
        try { const data = await requestJson(form.getAttribute('action'), { method: 'POST', body: pending }); registered(data); }
        catch (e) { analytics('request_error'); if ([400, 401, 403, 409, 413, 419, 422, 429].includes(e.status)) { pending = null; busy = false; unlock(); if (e.status !== 409) storage.remove(pendingKey); showError(e.message, e.fields); } else { error.hidden = false; errorText.textContent = 'No pudimos confirmar el resultado. El envío se conserva: recupera el mismo envío para evitar duplicarlo.'; error.focus(); form.querySelector('[data-flow-retry]').disabled = false; form.querySelector('[data-flow-retry]').hidden = false; } }
        finally { busy = false; form.querySelector('[data-flow-submitting]').textContent = ''; }
    }
    form.addEventListener('submit', event => { event.preventDefault(); if (busy || complete) return; if (pending) { void send(); return; } if (step !== 4) { if (valid(step)) go(step + 1); return; } for (let i = 0; i < 4; i++) if (!valid(i)) return; pending = new FormData(form); void send(); });
    form.querySelector('[data-flow-retry]').addEventListener('click', () => void send());
    document.querySelector('[data-flow-check-result]').addEventListener('click', async () => { const status = document.querySelector('[data-flow-recovery-status]'); status.textContent = 'Consultando el resultado…'; try { const data = await requestJson(savedPending.url); if (data.state === 'registered') registered(data); else { status.textContent = data.message; document.querySelector('[data-flow-continue-same]').hidden = false; } } catch { status.textContent = 'No pudimos consultar el envío para esta sesión. Vuelve a intentar o contacta con el equipo antes de iniciar otra solicitud.'; } });
    document.querySelector('[data-flow-continue-same]').addEventListener('click', () => { set('request_id', savedPending.uuid); recoveryUrl = savedPending.url; pendingRecovery.hidden = true; showError('Continúa con la misma clave. Por privacidad tendrás que confirmar nuevamente los datos que no se guardan en el dispositivo.'); });
    next.addEventListener('click', () => { if (valid(step)) { clearErrors(); analytics('stage_completed'); go(step + 1); } });
    back.addEventListener('click', () => { clearErrors(); go(step - 1); });
    form.addEventListener('click', event => { const b = event.target.closest('[data-flow-go]'); if (b) go(Number(b.dataset.flowGo)); });
    form.addEventListener('change', event => { if (event.target.name === 'organizer[experience]') modeChanged(); if (event.target.name === 'organizer[date_pending]') dateChanged(); if (event.target.name === 'organizer[event_type_id]') { loaders.packages.loaded = false; if (!loaders.packages.all && step === 1) void loadChoices('packages'); analytics('event_type_selected'); } if (event.target.name === 'flow_budget_choice') budgetChanged(); if (event.target.name === 'organizer[preferred_contact]') field('email').required = value('organizer[preferred_contact]') === 'email'; changed(); });
    form.addEventListener('input', event => { if (event.target.matches('[data-flow-budget-amount]')) { set('budget', budgetAmount() || ''); } if (!event.target.matches('[data-flow-package-search],[role=combobox]')) changed(); });
    form.addEventListener('click', event => { if (event.target.closest('[data-experience-video]')) analytics('video_played'); });
    form.querySelector('[data-flow-more-types]')?.addEventListener('click', event => { form.querySelectorAll('[data-extra-type]').forEach(label => label.hidden = false); event.currentTarget.hidden = true; });
    const media = matchMedia('(min-width: 800px)'); const adjustSummary = () => summaryDetails.open = media.matches; adjustSummary(); media.addEventListener('change', adjustSummary);
    document.querySelector('[data-flow-recover]').addEventListener('click', async () => { if (!savedSelections) return; const d = savedSelections; if (form.querySelector(`[name="organizer[event_type_id]"][value="${CSS.escape(d.event_type_id)}"]`)) field('organizer[event_type_id]').value = d.event_type_id; if (['packages', 'custom', 'budget'].includes(d.experience)) field('organizer[experience]').value = d.experience; for (const color of form.querySelectorAll('[name="organizer[colors][]"][type=checkbox]')) color.checked = (d.colors || []).includes(color.value); if (field('organizer[style]')) field('organizer[style]').value = d.style || ''; field('organizer[intensity]').value = d.intensity || ''; try { if (d.package_id && d.experience === 'packages' && !await selectById(d.package_id)) return; if(selectedPackage){selectedPackage.chosen_options=d.package_option_keys||[];renderSelectedPackage();} if (Array.isArray(d.references) && d.references.length) { const query = new URLSearchParams({kind:'references'}); d.references.slice(0,12).forEach(id=>query.append('ids[]',id)); const response = await requestJson(form.dataset.optionsUrl+'?'+query); for(const reference of response.items) references.set(Number(reference.id),reference); syncReferences(); } if(Array.isArray(d.product_references)&&d.product_references.length){const query=new URLSearchParams({kind:'products'});d.product_references.slice(0,12).forEach(id=>query.append('ids[]',id));const response=await requestJson(form.dataset.optionsUrl+'?'+query);for(const reference of response.items)productReferences.set(Number(reference.id),reference);syncReferences();} modeChanged(); resume.hidden = true; changed(); } catch { showError('No pudimos recuperar las preferencias publicadas. Puedes volver a intentar o continuar seleccionándolas.'); } });
    document.querySelector('[data-flow-discard]').addEventListener('click', () => { storage.remove(draftKey); resume.hidden = true; });
    const leave = document.querySelector('[data-flow-leave]'); document.querySelector('[data-flow-stay]').addEventListener('click', () => leave.close()); document.querySelector('[data-flow-leave-confirm]').addEventListener('click', () => { dirty = false; location.assign(leaving); });
    document.addEventListener('click', event => { const link = event.target.closest('a'); if (!link || !dirty || complete || busy || pending || link.target === '_blank' || event.metaKey || event.ctrlKey || link.href.startsWith(location.href + '#')) return; if (link.dataset.experienceVideo) return; if (new URL(link.href).origin === location.origin) { event.preventDefault(); leaving = link.href; leave.showModal(); } });
    window.addEventListener('beforeunload', e => { if (!complete && (dirty || pending)) { e.preventDefault(); e.returnValue = ''; } });
    dateChanged(); modeChanged(); renderSelectedPackage(); if (value('organizer[budget_band_id]')) field('flow_budget_choice').value = value('organizer[budget_band_id]'); else if (value('budget')) { field('flow_budget_choice').value = 'custom'; form.querySelector('[data-flow-budget-custom]').hidden = false; } go(0, false); analytics('organizer_started');
}
