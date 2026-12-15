// Presentation only: form names, requests and persisted configuration stay unchanged.
const workspace = document.querySelector('[data-promotion-workspace]');
const text = (tag, content) => { const node = document.createElement(tag); node.textContent = content; return node; };
const labelFor = (form, name) => {
    const input = form.elements.namedItem(name);
    return input?.tagName === 'SELECT' ? input.selectedOptions[0]?.textContent : input?.value || 'Sin especificar';
};
export function describeRules(node) {
    if (!node) return 'Sin condiciones adicionales.';
    if (node.rules) return (node.operator === 'AND' ? 'Todas: ' : 'Cualquiera: ') + node.rules.map(child => '(' + describeRules(child) + ')').join(node.operator === 'AND' ? ' y ' : ' o ');
    const names = {completed_eligible_purchases:'Compras elegibles',completed_eligible_online_purchases:'Compras en línea',account_status:'Tipo de cuenta',customer_type:'Tipo de cliente',relationship_date:'Relación comercial desde',registration_date:'Fecha de registro',last_eligible_purchase:'Última compra elegible',promotion_redemptions:'Beneficios utilizados',customer_id:'Cliente',groups:'Grupo'};
    const operators = {eq:'es',ne:'es distinto de',gt:'es mayor que',gte:'es al menos',lt:'es menor que',lte:'es como máximo',between:'está entre',contains:'incluye',in:'está en',not_in:'no está en'};
    const value = v => v === 'guest' ? 'Invitado' : v === 'registered' ? 'Registrado' : String(v ?? '');
    return `${names[node.field] || 'Condición'} ${operators[node.operator] || ''} ${Array.isArray(node.value) ? node.value.map(value).join(node.operator === 'between' ? ' y ' : ', ') : value(node.value)}${node.period_days ? ' en los últimos ' + node.period_days + ' días' : ''}`;
}
if (workspace) {
    workspace.querySelector('.promo-navigation [aria-current]')?.scrollIntoView({block:'nearest',inline:'center'});
    for (const node of workspace.querySelectorAll('[data-rule-description]')) {
        try { node.textContent = describeRules(JSON.parse(node.dataset.rules)); } catch { node.textContent = 'Consulta las condiciones guardadas al configurar una promoción.'; }
    }
    for (const root of workspace.querySelectorAll('[data-rule-builder]')) {
        const summary = text('p', ''); summary.className = 'promo-rule-summary'; summary.setAttribute('aria-live', 'polite'); root.after(summary);
        const refresh = () => { try { summary.textContent = describeRules(JSON.parse(root.parentElement.querySelector('[name=conditions]').value || 'null')); } catch {} };
        root.addEventListener('input', refresh); root.addEventListener('change', refresh); new MutationObserver(refresh).observe(root, {childList:true,subtree:true}); refresh();
    }
    const customer = workspace.querySelector('[data-promotion-simulator] [name=client_id]');
    customer?.addEventListener('change',()=>{workspace.querySelector('[data-selected-customer]').textContent=customer.value ? 'Cliente de prueba: '+customer.selectedOptions[0].textContent : 'Prueba para un visitante sin identidad verificada.';});
    const search = workspace.querySelector('[data-promotion-search]'), state = workspace.querySelector('[data-promotion-state]');
    const filter = () => {
        let visible = 0;
        for (const row of workspace.querySelectorAll('[data-promotion-row]')) {
            row.hidden = !row.dataset.name.toLocaleLowerCase('es').includes(search.value.toLocaleLowerCase('es')) || (!!state.value && state.value !== row.dataset.state);
            if (!row.hidden) visible++;
        }
        workspace.querySelector('[data-promotion-no-results]').hidden = visible > 0;
    };
    search?.addEventListener('input', filter); state?.addEventListener('change', filter);
    // Search the already-authorized option set without creating new data sources.
    for (const select of workspace.querySelectorAll('select[name=client_id],select[name=product_id]')) {
        const parent=select.closest('label');
        if(parent){
            const label=parent.querySelector('span')?.textContent || [...parent.childNodes].filter(node=>node.nodeType===3).map(node=>node.textContent).join(' ').trim();
            select.setAttribute('aria-label',label);
            const wrapper=document.createElement('div'); wrapper.className=parent.className+' promo-field'; parent.replaceWith(wrapper); wrapper.append(...parent.childNodes);
        }
        const input = document.createElement('input'); input.type = 'search'; input.placeholder = 'Filtrar opciones disponibles'; input.setAttribute('aria-label', select.name === 'client_id' ? 'Filtrar clientes disponibles' : 'Filtrar artículos disponibles');
        select.before(input);
        const note = text('small', ''); note.setAttribute('aria-live','polite'); select.after(note);
        const options = [...select.options].map(option=>option.cloneNode(true));
        input.addEventListener('input', () => {
            const chosen = select.value;
            const query = input.value.toLocaleLowerCase('es'); let count = 0;
            const matches = options.filter(option=>!option.value || option.value===chosen || option.textContent.toLocaleLowerCase('es').includes(query));
            count = options.filter(option=>option.value && option.textContent.toLocaleLowerCase('es').includes(query)).length;
            select.replaceChildren(...matches.map(option=>option.cloneNode(true))); select.value=chosen;
            note.textContent = count ? `${count} opciones coinciden. Abre el selector para elegir.` : 'No hay coincidencias en las opciones cargadas.';
        });
    }
    workspace.querySelectorAll('.promo-customer-search').forEach(form => form.addEventListener('submit', () => { const button = form.querySelector('button'); button.textContent = 'Buscando…'; button.setAttribute('aria-busy','true'); }));
}
const form = document.querySelector('[data-promotion-editor]');
if (form) {
    const panels = [...form.querySelectorAll('[data-editor-panel]')], steps = [...form.querySelectorAll('[data-editor-step]')];
    const prev = form.querySelector('[data-editor-prev]'), next = form.querySelector('[data-editor-next]'), save = form.querySelector('[data-editor-save]');
    let current = 0, dirty = false;
    const application = form.elements.namedItem('configuration[automatic]');
    const promotionCode = form.elements.namedItem('configuration[code]');
    function updateApplication() {
        const manual = application.value === '0';
        promotionCode.required = manual;
        promotionCode.setAttribute('aria-required',String(manual));
        form.querySelector('[data-promotion-code-label]').textContent = manual ? 'Código obligatorio' : 'Código (opcional)';
        const saved = form.querySelector('[data-saved-application]');
        const pending = saved && saved.dataset.savedApplication !== application.value;
        form.querySelector('[data-promotion-application-help]').textContent = (manual ? 'El descuento solo se aplicará si el cliente introduce el código correcto.' : 'El descuento se aplicará sin pedir código cuando se cumplan las condiciones.') + (pending ? ' Este cambio aún no está guardado.' : '');
    }
    application.addEventListener('change',updateApplication); updateApplication();

    const checked = name => [...form.querySelectorAll(`input[name="${name}"]:checked`)].map(input => input.closest('label').textContent.trim());
    function review() {
        const summary = form.querySelector('[data-promotion-summary]'); summary.replaceChildren();
        const pairs = [ ['Nombre interno',labelFor(form,'name')], ['Participantes',labelFor(form,'configuration[account_requirement]')], ['Segmentos',checked('configuration[segment_ids][]').join(', ') || 'Sin segmentos adicionales'], ['Condiciones',describeRules(JSON.parse(form.elements.namedItem('conditions').value || 'null'))], ['Beneficio',labelFor(form,'discount_display') + (form.elements.namedItem('configuration[discount_type]').value === 'percent' ? '% de descuento' : ' MXN de descuento')], ['Compra mínima',labelFor(form,'minimum_display')+' MXN'], ['Artículos',checked('configuration[product_ids][]').join(', ') || 'Sin artículos seleccionados'], ['Vigencia',(form.elements.namedItem('starts_at').value || 'Sin inicio')+' → '+(form.elements.namedItem('ends_at').value || 'Sin vencimiento')], ['Canales',checked('configuration[channels][]').join(', ') || 'Sin canal'], ['Publicación',labelFor(form,'publication_state')], ['Ubicaciones',checked('configuration[placements][]').join(', ') || 'Sin ubicaciones'] ];
        pairs.splice(5,0,['Activación del descuento',application.value === '0' ? 'Solo mediante código' : 'Automática, sin código'],['Código requerido',application.value === '0' ? (promotionCode.value || 'Falta capturar el código') : 'No se requiere']);
        for (const [label,value] of pairs) summary.append(text('dt',label),text('dd',value));
        form.querySelector('[data-preview-title]').textContent = form.elements.namedItem('configuration[title]').value || 'Título de tu promoción';
        form.querySelector('[data-preview-description]').textContent = form.elements.namedItem('configuration[description]').value || 'La descripción aparecerá aquí.';
        form.querySelector('[data-preview-discount]').textContent = pairs[4][1];
        const image = form.querySelector('[data-preview-image]'), source = form.elements.namedItem('configuration[image]').value;
        image.hidden = !/^\/sitio\/medios\/\d+$/.test(source); if (!image.hidden) image.src = source;
    }
    function show(index, focus = true) {
        form.dataset.editorReady='true';
        current = Math.max(0, Math.min(panels.length-1,index));
        panels.forEach((panel,i) => panel.hidden = i !== current);
        steps.forEach((step,i) => { if (i === current) step.setAttribute('aria-current','step'); else step.removeAttribute('aria-current'); });
        prev.hidden = form.dataset.editing === 'true' || current === 0; next.hidden = form.dataset.editing === 'true' || current === panels.length-1; save.hidden = form.dataset.editing !== 'true' && current !== panels.length-1;
        form.querySelector('[data-step-label]').textContent = `${form.dataset.editing === 'true' ? 'Sección' : 'Paso'} ${current+1} de ${panels.length} · ${steps[current].textContent.trim().replace(/^\d+/, '')}`;
        const navigation=form.querySelector('.promo-stepper'); navigation.scrollLeft=steps[current].offsetLeft-navigation.offsetLeft-12;
        if (current === panels.length-1) review();
        if (focus) { const title = panels[current].querySelector('h2'); title.tabIndex = -1; title.focus({preventScroll:true}); title.scrollIntoView({block:'start',behavior:'instant'}); }
    }
    function validatePanel() {
        for (const input of panels[current].querySelectorAll('input,select,textarea')) if (!input.checkValidity()) { input.closest('details')?.setAttribute('open',''); input.reportValidity(); return false; }
        return true;
    }
    next.addEventListener('click', () => { if (validatePanel()) show(current+1); }); prev.addEventListener('click', () => show(current-1));
    steps.forEach((step,i) => step.addEventListener('click', () => { if (form.dataset.editing === 'true' || i <= current || validatePanel()) show(i); }));
    form.addEventListener('invalid', event => { const panel = event.target.closest('[data-editor-panel]'); if (panel) show(panels.indexOf(panel),false); event.target.closest('details')?.setAttribute('open',''); },true);
    form.addEventListener('input', () => { dirty = true; }); form.addEventListener('change', () => { dirty = true; });
    form.addEventListener('submit', event => { if (event.defaultPrevented) return; dirty = false; });
    window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    const productSearch = form.querySelector('[data-product-filter]');
    const filterProducts = () => {
        let selected = 0;
        for (const option of form.querySelectorAll('[data-product-option]')) { option.hidden = !option.textContent.toLocaleLowerCase('es').includes(productSearch.value.toLocaleLowerCase('es')); if (option.querySelector('input').checked) selected++; }
        form.querySelector('[data-product-count]').textContent = `${selected} artículos seleccionados`;
    };
    let productTimer, productRequest, productGeneration = 0;
    productSearch.addEventListener('input',()=>{
        filterProducts(); clearTimeout(productTimer); productRequest?.abort(); const generation=++productGeneration;
        productTimer=setTimeout(async()=>{
            productRequest=new AbortController(); const list=form.querySelector('.promo-product-options'), count=form.querySelector('[data-product-count]');
            list.setAttribute('aria-busy','true'); count.textContent='Buscando artículos…';
            try {
                const url=new URL(location.href); url.searchParams.set('q',productSearch.value); url.searchParams.set('products_page','1');
                const response=await fetch(url,{credentials:'same-origin',signal:productRequest.signal,headers:{Accept:'text/html'}});
                if(!response.ok)throw Error('No se pudo buscar.');
                const documentResult=new DOMParser().parseFromString(await response.text(),'text/html');
                if(generation!==productGeneration)return;
                const incoming=documentResult.querySelector('.promo-product-options'); if(!incoming)throw Error('No se pudo buscar.');
                const chosen=new Map([...list.querySelectorAll('[data-product-option]')].filter(label=>label.querySelector('input').checked).map(label=>[label.querySelector('input').value,label.cloneNode(true)]));
                const nodes=[...incoming.querySelectorAll('[data-product-option]')].map(label=>document.importNode(label,true));
                for(const label of nodes){const input=label.querySelector('input'); input.checked=chosen.has(input.value); chosen.delete(input.value);}
                list.replaceChildren(...nodes,...chosen.values()); filterProducts();
                if(!nodes.length)count.textContent+=' · Sin coincidencias. Las selecciones anteriores se conservan.';
            } catch(error){if(generation===productGeneration&&error.name!=='AbortError')count.textContent='No se pudo buscar. Tus selecciones se conservan; vuelve a escribir para intentarlo.';}
            finally{if(generation===productGeneration)list.removeAttribute('aria-busy');}
        },300);
    });
    form.addEventListener('change',filterProducts); filterProducts();
    show(0,false);
    const invalid = form.querySelector('[aria-invalid=true]'); if (invalid) { const panel = invalid.closest('[data-editor-panel]'); if (panel) show(panels.indexOf(panel),false); invalid.closest('details')?.setAttribute('open',''); }
}
