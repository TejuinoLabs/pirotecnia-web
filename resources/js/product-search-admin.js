const style = 'rounded-lg border border-primary-600 bg-primary-900 px-3 py-2 text-on-primary';
const node = (tag, text) => { const n = document.createElement(tag); if (text != null) n.textContent = text; return n; };
function control(parent, label, type = 'text') {
    const wrapper = node('label', label); wrapper.className = 'block space-y-2';
    const input = node('input'); input.type = type; input.className = type === 'checkbox' ? 'mr-2 h-5 w-5' : style + ' w-full'; input.maxLength = 255;
    wrapper.append(input); parent.append(wrapper); return input;
}
function action(parent, label, callback) {
    const b = node('button', label); b.type = 'button'; b.className = style + ' m-1';
    b.addEventListener('click', async event => { b.disabled = true; try { await callback(event); } finally { b.disabled = false; } });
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
            action(chip, value, () => { input.value = value; values = values.filter(v => v !== value); render(); input.focus(); box.dispatchEvent(new Event('input',{bubbles:true})); }).setAttribute('aria-label', 'Editar ' + value);
            action(chip, '×', () => { values = values.filter(v => v !== value); render(); box.dispatchEvent(new Event('input',{bubbles:true})); }).setAttribute('aria-label', 'Eliminar ' + value);
            chips.append(chip);
        }
    };
    const add = () => { const value = input.value.trim(); if (value && !values.includes(value)) values.push(value); input.value = ''; render(); input.focus(); box.dispatchEvent(new Event('input',{bubbles:true})); };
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

export {node, control, action, feedback, terms, choose};
