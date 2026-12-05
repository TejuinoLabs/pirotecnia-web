const style = 'rounded-lg border border-primary-600 bg-primary-900 px-3 py-2 text-on-primary';
const node = (tag, text) => { const n = document.createElement(tag); if (text != null) n.textContent = text; return n; };
function control(parent, label, type = 'text') {
    const wrapper = node('label', label); wrapper.className = 'block space-y-2';
    const input = node('input'); input.type = type; input.className = type === 'checkbox' ? 'mr-2 h-5 w-5' : style + ' w-full'; input.maxLength = 255;
    wrapper.append(input); parent.append(wrapper); return input;
}
function action(parent, label, callback) {
    const b = node('button', label); b.type = 'button'; b.className = style + ' m-1';
    b.addEventListener('click', async () => { b.disabled = true; try { await callback(); } finally { b.disabled = false; } });
    parent.append(b); return b;
}
function feedback(parent) { const p = node('p'); p.setAttribute('role', 'status'); parent.append(p); return p; }
function terms(parent, label, initial) {
    const box = node('fieldset'); box.className = 'space-y-2'; box.append(node('legend', label)); parent.append(box);
    let values = [...initial]; const chips = node('div'); box.append(chips);
    const input = control(box, 'Nuevo término');
    const render = () => {
        chips.replaceChildren();
        for (const value of values) {
            const chip = node('span'); chip.className = 'inline-flex items-center m-1';
            action(chip, value, () => { input.value = value; values = values.filter(v => v !== value); render(); input.focus(); }).setAttribute('aria-label', 'Editar ' + value);
            action(chip, '×', () => { values = values.filter(v => v !== value); render(); }).setAttribute('aria-label', 'Eliminar ' + value);
            chips.append(chip);
        }
    };
    const add = () => { const value = input.value.trim(); if (value && !values.includes(value)) values.push(value); input.value = ''; render(); input.focus(); };
    action(box, 'Agregar término', add);
    input.addEventListener('keydown', e => { if(e.key === 'Enter') { e.preventDefault(); add(); } }); render();
    return () => [...values, ...(input.value.trim() ? [input.value.trim()] : [])];
}
function choose(parent, label, options) {
    const wrapper = node('label', label), select = node('select'); select.className = style + ' w-full';
    for (const [value, text] of options) { const option = node('option', text); option.value = value; select.append(option); }
    wrapper.append(select); parent.append(wrapper); return select;
}

export async function productSearchEditor({api, host, productId}) {
    host.addEventListener('keydown',event=>{if(event.key==='Enter')event.preventDefault();});
    host.replaceChildren(node('p', 'Cargando nombres alternativos…'));
    try {
        let [saved, familyData] = await Promise.all([api(`products/${productId}/search-terms`), api('products/search/families')]);
        productId = saved.product_id;
        host.replaceChildren();
        host.append(node('p', 'Estos términos localizan el mismo producto. No crean artículos ni cambian precios o inventario.'));
        const aliases = terms(host, 'Nombres alternativos', saved.aliases);
        const keywords = terms(host, 'Palabras clave', saved.keywords);
        const families = node('fieldset'); families.append(node('legend', 'Familias')); host.append(families);
        const filter = control(families, 'Buscar familia', 'search'), list = node('div'); families.append(list);
        const selected = new Set(saved.family_ids.map(Number));
        const render = () => {
            list.replaceChildren();
            for(const f of familyData.data.filter(f => f.name.toLocaleLowerCase().includes(filter.value.toLocaleLowerCase()))) {
                const label = node('label', f.name + (f.active ? '' : ' (inactiva)')); label.className = 'block py-2';
                const check = node('input'); check.type = 'checkbox'; check.checked = selected.has(f.id);
                check.addEventListener('change', () => check.checked ? selected.add(f.id) : selected.delete(f.id)); label.prepend(check); list.append(label);
            }
        };
        filter.addEventListener('input', render); render();
        const familyName = control(host, 'Crear familia');
        const status = feedback(host);
        action(host, 'Crear y asignar familia', async () => {
            try {
                const f = await api('products/search/families', 'POST', {name:familyName.value, aliases:[], active:true});
                familyData.data.push(f); selected.add(f.id); familyName.value = ''; render(); status.textContent = 'Familia creada. Guarda los términos para asignarla.';
            } catch(e) { status.textContent = e.message; }
        });
        action(host, 'Guardar nombres alternativos y búsqueda', async () => {
            try { saved = await api(`products/${productId}/search-terms`, 'PUT', {aliases:aliases(), keywords:keywords(), family_ids:[...selected]}); status.textContent = 'Términos guardados. Disponibles en los buscadores.'; }
            catch(e) { status.textContent = e.message; }
        });
    } catch(e) { host.replaceChildren(node('p', e.message)); }
}

export async function productSearchManager({api, host, selectedIds = [], products = [], exportUrl}) {
    host.replaceChildren(node('p', 'Cargando familias…'));
    try {
        let families = (await api('products/search/families')).data;
        host.replaceChildren();
        const status = feedback(host);
        let bulkFamily;
        const familyList = node('section'); host.append(familyList);
        const familyForm = node('section'); host.append(familyForm);
        const edit = family => {
            familyForm.replaceChildren(node('h3', family ? 'Editar familia' : 'Nueva familia'));
            const name = control(familyForm, 'Nombre'); name.value = family?.name || '';
            const aliases = terms(familyForm, 'Alias de familia', family?.aliases || []);
            const active = control(familyForm, 'Familia activa', 'checkbox'); active.checked = family?.active ?? true;
            action(familyForm, 'Guardar familia', async () => {
                try {
                    await api('products/search/families' + (family ? `/${family.id}` : ''), family ? 'PUT' : 'POST', {name:name.value, aliases:aliases(), active:active.checked});
                    families = (await api('products/search/families')).data; renderFamilies(); familyForm.replaceChildren();
                    if(bulkFamily){const selected=bulkFamily.value;bulkFamily.replaceChildren();for(const f of [{id:'',name:'Selecciona una familia'},...families]){const option=node('option',f.name);option.value=f.id;bulkFamily.append(option);}bulkFamily.value=selected;}
                    await loadMisses();status.textContent = 'Familia guardada.';
                } catch(e) { status.textContent = e.message; }
            });
        };
        const renderFamilies = () => {
            familyList.replaceChildren(node('h3', 'Familias y nombres alternativos'));
            action(familyList, 'Crear familia', () => edit(null));
            const filter = control(familyList, 'Buscar familia', 'search'), list = node('div'); familyList.append(list);
            const render = () => {
                list.replaceChildren();
                for(const f of families.filter(f => (f.name+' '+f.aliases.join(' ')).toLocaleLowerCase().includes(filter.value.toLocaleLowerCase()))) action(list, `${f.name}${f.active?'':' (inactiva)'} · ${f.aliases.join(', ')}`, () => edit(f));
            };
            filter.addEventListener('input', render); render();
        }; renderFamilies();
        const bulk = node('section'); bulk.append(node('h3', `Asignación masiva · ${selectedIds.length} productos seleccionados`)); host.append(bulk);
        const family = choose(bulk, 'Familia', [['','Selecciona una familia'], ...families.map(f => [f.id, f.name])]);
        bulkFamily = family;
        for(const [label,remove] of [['Asignar familia',false],['Quitar familia',true]]) action(bulk, label, async () => {
            try { await api('products/search/assign', 'POST', {product_ids:selectedIds, family_id:Number(family.value), remove}); status.textContent = 'Asignación guardada.'; }
            catch(e) { status.textContent = e.message; }
        }).disabled = selectedIds.length === 0;
        const transfer = node('section'); transfer.append(node('h3', 'CSV de términos de búsqueda')); host.append(transfer);
        const download = node('a', 'Descargar CSV / plantilla'); download.href = exportUrl; download.className = style; transfer.append(download);
        transfer.append(node('p', 'Columnas: product_id, sku, aliases, families, keywords. Las tres últimas usan listas JSON. La importación añade términos; conserva precios, stock y términos existentes.'));
        const file = control(transfer, 'Archivo CSV', 'file'); file.accept = '.csv,text/csv';
        action(transfer, 'Importar términos', async () => {
            if(!file.files.length) { status.textContent = 'Selecciona el CSV.'; return; }
            const body = new FormData(); body.append('file', file.files[0]);
            try { const r = await api('products/search/import', 'POST', body); status.textContent = `${r.imported_rows} filas importadas.`; }
            catch(e) { status.textContent = e.message; }
        });
        const misses = node('section'); host.append(misses);
        const loadMisses = async (page = 1) => {
            try {
                const data = await api(`products/search/misses?page=${page}`); misses.replaceChildren(node('h3','Búsquedas sin resultados'));
                if(!data.data.length) misses.append(node('p', 'Sin términos pendientes.'));
                for(const miss of data.data) {
                    const row = node('section'); row.className = 'my-4 space-y-2'; row.append(node('p', `${miss.term} · ${miss.search_count} búsquedas · ${miss.last_searched_at}`));
                    const target = choose(row, 'Asociar como', [['alias','Alias de producto'],['keyword','Palabra clave'],['family','Alias de familia']]);
                    const query = control(row, 'Buscar producto por nombre', 'search');
                    const product = choose(row, 'Producto', [['','Selecciona un producto'], ...products.map(p => [p.id, p.name])]);
                    query.addEventListener('input', () => { for(const option of product.options) option.hidden = !!option.value && !option.textContent.toLocaleLowerCase().includes(query.value.toLocaleLowerCase()); });
                    const familyTarget = choose(row, 'Familia', [['','Selecciona una familia'],...families.map(f=>[f.id,f.name])]);
                    const update = () => { product.parentElement.hidden = target.value === 'family'; query.parentElement.hidden = target.value === 'family'; familyTarget.parentElement.hidden = target.value !== 'family'; }; target.addEventListener('change',update); update();
                    action(row, 'Asociar término revisado', async () => {
                        try { await api(`products/search/misses/${miss.id}/resolve`, 'POST', {target:target.value, ...(target.value === 'family' ? {family_id:Number(familyTarget.value)} : {product_id:Number(product.value)})}); status.textContent = 'Término asociado.'; await loadMisses(page); }
                        catch(e) { status.textContent = e.message; }
                    }); misses.append(row);
                }
                if(data.prev_page_url) action(misses, 'Anterior', () => loadMisses(page-1));
                if(data.next_page_url) action(misses, 'Siguiente', () => loadMisses(page+1));
            } catch(e) { status.textContent = e.message; }
        }; await loadMisses();
    } catch(e) { host.replaceChildren(node('p',e.message)); }
}

// The legacy product edit page shares the same editor and authorized API.
for (const host of document.querySelectorAll('[data-product-search-editor]')) {
    const api = async (path, method = 'GET', body) => {
        const response = await fetch(host.dataset.searchBase+'/'+path, {method, credentials:'same-origin', headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':host.dataset.searchCsrf}, ...(body ? {body:JSON.stringify(body)} : {})});
        const data = await response.json();
        if(!response.ok) throw new Error([data.message,...Object.values(data.errors||{}).flat()].filter(Boolean).join(' '));
        return data;
    };
    productSearchEditor({api,host,productId:Number(host.dataset.productSearchEditor)});
}
