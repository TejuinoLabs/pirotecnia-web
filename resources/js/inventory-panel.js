import {inventoryWorkspace, stockCell} from './inventory-workspace.js';
import { catalogAdministration } from './catalog-administration.js';
import { productCatalogTable } from './product-catalog-table.js';
import { inventoryStockValue } from './inventory-stock.js';
import { productSearchEditor } from './product-search-admin.js';
import { formatInventoryQuantity } from './inventory-quantity.js';
import { catalogAutocomplete } from './catalog-autocomplete.js';
import { constraintEditor, filtersToConstraints, constraintsToFilters, describeConstraints } from './inventory-constraints.js';

const root = document.getElementById('inventory-panel');
if (root) {
    const config = JSON.parse(document.getElementById('inventory-config').textContent);
    const permissions = new Set(config.permissions);
    const base = root.dataset.base;
    const content = document.getElementById('inventory-content');
    const toolbar = document.getElementById('inventory-toolbar');
    const title = document.getElementById('inventory-title');
    const feedback = document.getElementById('inventory-feedback');
    const dialog = document.getElementById('inventory-dialog');
    const dialogContent = document.getElementById('inventory-dialog-content');
    const section = root.dataset.section;
    let productsSearch = null;
    let catalogWorkspace = null;
    let stockWorkspace = null;
    let dialogTrigger = null;
    const compactInventory = root.classList.contains('inventory-workspace');
    const isSettings = ['settings', 'commerce'].includes(root.dataset.area);
    const headerActions = document.getElementById('inventory-actions');
    const eventId = Number(root.dataset.event);
    const selectedCatalog = root.dataset.catalog;
    const selectedPackage = Number(root.dataset.package);
    const options = (key) => (config.catalogs[key] || []).map(x => [x.id, x.name]);
    const statuses = { in_transit:'En tránsito', released:'Reserva liberada', unavailable:'Pendiente de abastecimiento', delivered:'Mercancía entregada', none:'Sin requerimientos', recommended: 'Recomendado', compatible: 'Compatible', protected: 'Protegido', exception: 'Excepción', incompatible: 'No compatible', out_of_stock: 'Sin stock', specific_product: 'Producto específico', specification: 'Especificación', profile: 'Perfil', material: 'Material', equipment: 'Equipo', pending: 'Pendiente', reserved: 'Asignado', preparing: 'En preparación', ready: 'Listo', dispatched: 'Despachado', in_operation: 'En operación', awaiting_return: 'Por devolver', closed: 'Cerrado', critical: 'Déficit', warning: 'Cobertura ajustada', covered: 'Cubierto', draft: 'Borrador', ordered: 'Ordenada', partial: 'Parcial', received: 'Recibida', confirmed: 'Confirmado', completed: 'Completado', cancelled: 'Cancelado', picked: 'Surtido', allocated: 'Asignado', partially_covered: 'Asignación parcial', inactive: 'Inactivo', in_progress: 'En progreso' };
    const pretty = (value, key = '') => /^(quantity(?:_|$)|.*_quantity$|.*_stock$|future_demand$|balance$|minimum_stock$)/.test(key) && value != null ? formatInventoryQuantity(value) : value == null ? '—' : typeof value === 'object' ? JSON.stringify(value) : statuses[value] || String(value);
    const el = (tag, text, cls = '') => { const element = document.createElement(tag); if (text != null) element.textContent = text; element.className = cls; return element; };
    const msg = (text, error = false) => { feedback.textContent = text; feedback.classList.remove('hidden'); feedback.style.borderColor = error ? '#ef4444' : '#22c55e'; };
    const button = (label, action, parent = toolbar) => {
        const isPrimary = isSettings && parent === headerActions;
        const b = el('button', label, isPrimary
            ? 'inline-flex items-center justify-center gap-2 rounded-xl bg-secondary px-6 py-3 font-bold text-on-secondary shadow-lg shadow-secondary/20 transition-colors hover:bg-secondary-600 disabled:opacity-50'
            : 'inline-flex items-center justify-center gap-2 rounded-lg border border-primary-600/50 px-4 py-2 text-sm font-semibold text-primary-200 transition-colors hover:bg-primary-700/70 hover:text-secondary disabled:opacity-50');
        if(compactInventory)b.className='pc-button';
        b.type = 'button';
        if (!isSettings && !compactInventory) { b.style.minHeight = '64px'; b.style.fontSize = '1.125rem'; }
        if (isSettings) {
            const icon = isPrimary ? 'add_circle' : ({ Detalle: 'visibility', Editar: 'edit', Desactivar: 'block', 'Importar saldo inicial': 'move_to_inbox', Anterior: 'chevron_left', Siguiente: 'chevron_right' }[label]);
            if (icon) { const symbol = el('span', icon, 'material-symbols-outlined text-[20px]'); symbol.setAttribute('aria-hidden', 'true'); b.prepend(symbol); }
        }
        b.addEventListener('click', async () => { dialogTrigger=b.closest('details')?.querySelector('summary')||b;const menu=b.closest('details');if(menu)menu.open=false;b.disabled = true; try { await action(); } catch (e) { msg(e.message, true); } finally { b.disabled = false; } }); parent.append(b); return b;
    };
    const canButton = (permission, ...args) => permissions.has(permission) && button(...args);
    function rowOperations(parent, choices) {
        const allowed=choices.filter(([, ,permission])=>permissions.has(permission));if(!allowed.length)return;
        const menu=el('details',null,'pc-menu iw-row-menu');menu.append(el('summary','Más'));const list=el('div',null,'pc-popover iw-row-popover');menu.append(list);parent.append(menu);
        for(const [label,action]of allowed)button(label,action,list);
        menu.addEventListener('toggle',()=>{if(!menu.open)return;const r=menu.querySelector('summary').getBoundingClientRect();const width=list.getBoundingClientRect().width;list.style.left=Math.max(8,Math.min(innerWidth-width-8,r.right-width))+'px';list.style.top=Math.max(8,Math.min(innerHeight-list.offsetHeight-8,r.bottom+4))+'px';});
    }
    const createButton = (permission, label, action, parent = toolbar) => canButton(permission, isSettings ? root.dataset.createLabel || label : label, action, isSettings ? headerActions : parent);
    async function api(path, method = 'GET', payload, key) {
        const multipart = payload instanceof FormData;
        const response = await fetch(`${base}/${path}`, { method, credentials: 'same-origin', headers: { Accept: 'application/json', ...(!multipart ? { 'Content-Type': 'application/json' } : {}), 'X-CSRF-TOKEN': document.getElementById('inventory-csrf').value, ...(key ? { 'Idempotency-Key': key } : {}) }, ...(payload === undefined ? {} : { body: multipart ? payload : JSON.stringify(payload) }) });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) { const error = new Error([data.message || 'No fue posible completar la operación.', ...Object.values(data.errors || {}).flat()].join(' ')); error.status = response.status; error.definiteValidation = data.code === 'INVENTORY_COUNT_CONFLICT'; throw error; }
        return data;
    }
    function field(name, label, type = 'text', extra = {}) { return { name, label, type, ...extra }; }
    const select = (name, label, key, extra = {}) => field(name, label, 'select', { options: options(key), ...extra });
    function inputField(spec, values = {}) {
        if (['constraints', 'attribute-filters'].includes(spec.type)) {
            const filters = spec.type === 'attribute-filters';
            const stored = values[spec.name] ?? spec.value ?? (filters ? {} : []);
            const current = typeof stored === 'string' ? JSON.parse(stored) : stored;
            const editor = constraintEditor({ catalogs: config.catalogs, value: filters ? filtersToConstraints(current) : current, preferences: !filters, label: spec.label });
            return { spec, wrapper: editor.wrapper, read: () => filters ? constraintsToFilters(editor.read()) : editor.read() };
        }
        if (['allocation-conditions', 'allocation-actions', 'preferences'].includes(spec.type)) {
            const stored = values[spec.name] ?? spec.value ?? {};
            const current = typeof stored === 'string' ? JSON.parse(stored) : stored;
            const wrapper = el('fieldset', null, 'space-y-4 rounded-xl border border-primary-600 p-4 sm:col-span-2');
            wrapper.append(el('legend', spec.label, 'px-2 font-bold text-on-primary'));
            const specs = spec.type === 'allocation-conditions' ? [
                select('category_id', 'Categoría', 'categories', { optional: true }), select('product_id', 'Producto', 'products', { optional: true }),
                select('event_type_id', 'Tipo de evento', 'event_types', { optional: true }), select('package_id', 'Paquete', 'packages', { optional: true }),
                select('profile_id', 'Perfil de producto', 'product_profiles', { optional: true }), field('min_available', 'Existencias disponibles mínimas', 'number', { optional: true }),
                field('attributes', 'Características del producto', 'attribute-filters', { value: {} }),
            ] : spec.type === 'allocation-actions' ? [
                field('score_delta', 'Cambio de prioridad (positivo favorece, negativo reduce)', 'number', { optional: true, min: false }),
                field('exclude', 'Excluir los productos que cumplan estas condiciones', 'checkbox', { value: false }),
            ] : [
                field('prefer_effect_variety', 'Preferir variedad de efectos', 'checkbox', { value: false }),
                field('prefer_old_stock', 'Preferir existencias más antiguas', 'checkbox', { value: false }),
                field('value_is_hard_constraint', 'Exigir el valor de referencia y su tolerancia', 'checkbox', { value: true }),
            ];
            const fields = specs.map(child => inputField(child, current)); fields.forEach(child => wrapper.append(child.wrapper));
            return { spec, wrapper, read: () => ({ ...Object.fromEntries(Object.entries(current).filter(([key]) => !specs.some(child => child.name === key))), ...readFields(fields) }) };
        }
        if (spec.type === 'catalog-autocomplete') {
            return { spec, ...catalogAutocomplete({
                label: spec.label, name: spec.name, description: values.description || '', selectedId: values[spec.name],
                products: () => config.catalogs.products || [], roles: config.catalogs.product_roles || [],
                searchProducts: async query => {
                    const data=await api('products/search/options?'+new URLSearchParams({q:query}));
                    for(const product of data.data){const old=config.catalogs.products.find(p=>p.id===product.id);if(!old)config.catalogs.products.push(product);}
                    return data.data;
                },
                createProduct: async details => {
                    const product = await spec.createProduct(details, values);
                    const catalogProduct = { ...product, name: product.display_name || product.name };
                    const index = config.catalogs.products.findIndex(item => Number(item.id) === Number(product.id));
                    if (index >= 0) config.catalogs.products[index] = catalogProduct; else config.catalogs.products.push(catalogProduct);
                    return catalogProduct;
                },
            }) };
        }
        const wrapper = el('label', null, 'block space-y-2'); wrapper.append(el('span', spec.label, isSettings||compactInventory?'text-sm text-primary-200':'text-lg text-primary-200'));
        if (spec.type === 'attributes') {
            const children = (config.catalogs.attribute_definitions || []).map(def => {
                const type = def.data_type === 'number' ? 'number' : def.data_type === 'json' ? 'json' : def.data_type === 'boolean' ? 'select' : 'text';
                const fs = field(def.code, def.name, type, { optional: true, string: true, ...(type === 'select' ? { options: [['true', 'Sí'], ['false', 'No']] } : {}) });
                const child = inputField(fs, values[spec.name] || {}); child.definition = def; wrapper.append(child.wrapper); return child;
            });
            if (!children.length) wrapper.append(el('p', 'Define atributos en Catálogos para capturar sus valores.', 'text-sm text-primary-200'));
            return { wrapper, spec, children };
        }
        let input;
        if (spec.type === 'select' || spec.type === 'multiple') { input = el('select'); if (spec.type === 'multiple') input.multiple = true; if (spec.optional && spec.type !== 'multiple') { const op = el('option', 'Sin seleccionar'); op.value = ''; input.append(op); } for (const [value, label] of spec.options) { const op = el('option', label); op.value = value; input.append(op); } }
        else if (spec.type === 'json' || spec.type === 'textarea') { input = el('textarea'); input.rows = spec.type === 'json' ? 5 : 3; }
        else { input = el('input'); input.type = spec.type; if (spec.type === 'number') { input.step = spec.step || '0.001'; if (spec.min !== false) input.min = spec.min ?? '0'; } }
        if (spec.readonly) input.readOnly = true;
        input.name = spec.name; input.required = !spec.optional && spec.type !== 'checkbox';
        const current = values[spec.name] ?? spec.value;
        if (spec.type === 'multiple') { const selected = Array.isArray(current) ? current : JSON.parse(current || '[]'); [...input.options].forEach(op => { op.selected = selected.map(String).includes(op.value); }); }
        else if (spec.type === 'checkbox') input.checked = Boolean(current);
        else if (current != null) input.value = spec.type === 'json' ? (typeof current === 'string' ? current : JSON.stringify(current, null, 2)) : spec.type === 'number' ? formatInventoryQuantity(current) : current;
        input.className = spec.type === 'checkbox' ? 'ml-3 h-5 w-5 rounded border-primary-600 text-secondary focus:ring-secondary' : 'w-full rounded-xl border border-primary-600/50 bg-primary-700/70 px-4 py-3 text-sm text-on-primary outline-none transition focus:border-secondary focus:ring-1 focus:ring-secondary/30';
        if(!isSettings && !compactInventory && spec.type!=='checkbox'){input.style.minHeight='64px';input.style.fontSize='1.125rem';}
        wrapper.append(input); return { wrapper, input, spec };
    }
    function readFields(items) {
        const result = {};
        for (const item of items) {
            const { input, spec } = item;
            if (item.wrapper.hidden) continue;
            if (item.read) result[spec.name] = item.read();
            else if (spec.type === 'attributes') {
                result[spec.name] = {};
                for (const child of item.children) {
                    const values = readFields([child]);
                    if (Object.hasOwn(values, child.spec.name)) result[spec.name][child.spec.name] = child.definition.data_type === 'boolean' ? values[child.spec.name] === 'true' : values[child.spec.name];
                }
            }
            else if (spec.type === 'multiple') result[spec.name] = [...input.selectedOptions].map(op => Number(op.value));
            else if (spec.type === 'checkbox') result[spec.name] = input.checked;
            else if (input.value === '' && spec.optional) continue;
            else if (spec.type === 'json') { try { result[spec.name] = JSON.parse(input.value); } catch { throw new Error(`Revisa el formato de ${spec.label}.`); } }
            else if (spec.type === 'number' || spec.type === 'catalog-autocomplete' || spec.type === 'select' && !spec.string) result[spec.name] = Number(input.value);
            else result[spec.name] = input.value;
        }
        return result;
    }
    function form(label, specs, submit, values = {}, rows) {
        document.getElementById('inventory-dialog-title').textContent = label; dialogContent.replaceChildren();
        const f = el('form', null, 'space-y-5'); const grid = el('div', null, 'grid gap-4 sm:grid-cols-2'); const fields = specs.map(s => inputField(s, values)); fields.forEach(x => grid.append(x.wrapper)); f.append(grid);
        const updateVisibility = () => fields.forEach(item => {
            if (!item.spec.when) return;
            const [name, accepted] = item.spec.when;
            item.wrapper.hidden = !accepted.includes(fields.find(other => other.spec.name === name)?.input.value);
            if (item.input) item.input.disabled = item.wrapper.hidden;
        });
        fields.forEach(item => item.input?.addEventListener('change', updateVisibility)); updateVisibility();
        let collectRows = () => undefined;
        if (rows) {
            const group = el('div', null, 'space-y-4'); const rowFields = [];
            const addRow = (initial = {}) => { const card = el('div', null, 'rounded-xl border border-primary-600 p-4'); const rg = el('div', null, 'grid gap-3 sm:grid-cols-2'); const fs = rows.fields.map(s => inputField(s, initial)); fs.forEach(x => rg.append(x.wrapper));
                const productField = fs.find(x => x.spec.name === 'product_id');
                const priceField = fs.find(x => ['unit_price', 'unit_cost'].includes(x.spec.name));
                if (productField && priceField && !priceField.spec.readonly) {
                    const price = () => { const product = (config.catalogs.products || []).find(product => product.id === Number(productField.input.value)); priceField.input.value = formatInventoryQuantity(product?.[priceField.spec.name === 'unit_price' ? 'sale_price' : 'purchase_cost'] ?? 0); };
                    productField.input.addEventListener('change', price);
                    if (initial[priceField.spec.name] == null) price();
                }
                card.append(rg); const row = { card, fs }; rowFields.push(row); if (!rows.fixed) button('Quitar línea', () => { card.remove(); rowFields.splice(rowFields.indexOf(row), 1); }, card); group.append(card); };
            f.append(el('h3', rows.label || 'Conceptos', 'font-bold'), group);
            (rows.initial || [{}]).forEach(addRow); if (!rows.fixed) button('Agregar línea', () => addRow(), f);
            collectRows = () => rowFields.map(x => readFields(x.fs));
        }
        const errors = el('p', '', 'text-warning'); errors.setAttribute('role', 'alert'); f.append(errors);
        const save = el('button', 'Guardar', 'rounded-xl bg-secondary px-5 py-3 font-bold text-primary-900 disabled:opacity-50'); save.type = 'submit'; if(!isSettings&&!compactInventory){save.style.minHeight='64px';save.style.fontSize='1.25rem';} f.append(save);
        let key = crypto.randomUUID(), pending = null;
        const warn = e => { if (pending) { e.preventDefault(); e.returnValue = ''; } }; window.addEventListener('beforeunload', warn);
        dialog.addEventListener('cancel', e => { if (pending) e.preventDefault(); });
        f.addEventListener('submit', async e => { e.preventDefault(); save.disabled = true; try { pending ??= JSON.parse(JSON.stringify([readFields(fields), collectRows()])); dialog.dataset.pending = 'true'; f.querySelectorAll('input,select,textarea,button:not([type=submit])').forEach(input=>input.disabled=true); const result = await submit(pending[0], pending[1], key); pending = null; dialog.dataset.pending = '';  window.removeEventListener('beforeunload', warn); dialog.close(); msg('Operación guardada.'); if (result?.affected_events?.length) { msg('Conteo registrado. Eventos afectados: ' + result.affected_events.map(e => `#${e.event_id}: ${e.missing} unidades faltantes`).join(' · ')); await load(); return; } const record = result?.sale || result?.purchase; if (root.dataset.area === 'commerce' && record?.id) window.location.assign(`/panel/${section}/${record.id}`); else window.location.reload(); } catch (error) { if (error.status === 422 || error.definiteValidation) { pending = null; dialog.dataset.pending = ''; key = crypto.randomUUID(); f.querySelectorAll('input,select,textarea,button').forEach(input=>input.disabled=false); if(error.definiteValidation)f.dispatchEvent(new Event('inventory:validation')); } errors.textContent = error.message + (pending ? ' Vuelve a guardar para consultar o completar exactamente la misma operación.' : ''); } finally { save.disabled = Boolean(f.dataset.refreshing); } });
        if(section === 'products' && label === 'Editar artículo' && values.id && permissions.has('products.manage')) {
            const details = el('details'); details.append(el('summary','Nombres alternativos y búsqueda')); const host = el('div',null,'space-y-4'); details.append(host); let loaded = false;
            details.addEventListener('toggle', () => { if(details.open && !loaded) { loaded = true; productSearchEditor({api,host,productId:values.id}); } }); f.append(details);
        }
        dialogContent.append(f); dialog.showModal(); return f;
    }
    dialog.addEventListener('close',()=>{if(dialogTrigger?.isConnected)dialogTrigger.focus();dialogTrigger=null;});
    document.getElementById('inventory-dialog-close').addEventListener('click', () => { if (dialog.dataset.pending) { msg('Recupera la operación pendiente con Guardar antes de cerrar.',true); return; } dialog.close(); });
    function table(rows, columns, parent = content, actions, paginate = true) {
        if (paginate) {
            const area = el('div', null, 'space-y-4'); parent.append(area);
            const lastPage = Math.max(1, Math.ceil(rows.length / 15));
            const show = page => {
                area.replaceChildren(); table(rows.slice((page - 1) * 15, page * 15), columns, area, actions, false);
                const nav = el('nav', null, 'flex flex-wrap items-center gap-3'); nav.setAttribute('aria-label', 'Paginación del listado'); area.append(nav);
                const previous = button('Anterior', () => show(page - 1), nav); previous.disabled = page === 1;
                nav.append(el('span', `Página ${page} de ${lastPage} · ${rows.length} registros`, 'text-sm'));
                const next = button('Siguiente', () => show(page + 1), nav); next.disabled = page === lastPage;
            };
            show(1); return;
        }
        const wrap = el('div', null, compactInventory?'iw-table-scroll':'overflow-x-auto');if(compactInventory){wrap.tabIndex=0;wrap.setAttribute('role','region');wrap.setAttribute('aria-label',title.textContent);}
        const t = el('table', null, isSettings ? 'responsive-stack-table responsive-stack-table-dark w-full border-collapse text-left text-sm' : 'responsive-stack-table responsive-stack-table-dark w-full text-left text-lg');
        if(compactInventory){t.className='iw-data-table responsive-stack-table-dark';t.dataset.mobileCards='off';}
        const head = el('tr', null, isSettings ? 'bg-primary-700/70' : '');
        const headerClass = isSettings ? 'px-6 py-4 text-xs font-extrabold uppercase tracking-widest text-primary-200' : 'whitespace-nowrap border-b border-primary-600 p-3 text-primary-200';
        columns.forEach(([, label]) => {const th=el('th',label,headerClass);th.scope='col';head.append(th);});
        if (actions) head.append(el('th', 'Acciones', headerClass));
        const thead = el('thead'); thead.append(head); t.append(thead);
        const body = el('tbody', null, isSettings ? 'divide-y divide-primary-700/50' : '');
        for (const row of rows) {
            const tr = el('tr', null, isSettings ? 'transition-colors hover:bg-primary-700/35' : '');
            for (const [key, label] of columns) {
                const value = typeof key === 'function' ? key(row) : key === 'name' ? row.display_name || row.name : row[key];
                const td = el('td', null, isSettings ? 'px-6 py-5 text-primary-200' : 'border-b border-primary-700 p-3');
                td.dataset.label = label;
                if(key==='name')td.style.minWidth='180px';
                if (section === 'inventory' && key === 'name' && row.image_url) { const img = el('img'); img.src = row.image_url; img.alt = ''; img.loading = 'lazy'; img.width = 128; img.height = 128; img.className='h-32 w-32 rounded-xl object-contain'; img.addEventListener('error',()=>img.remove(),{once:true}); td.append(img,el('span',pretty(value),'block mt-2 text-xl font-semibold')); } else if (isSettings && key === 'active') {
                    const active = value === true || Number(value) === 1;
                    td.append(el('span', active ? 'Activo' : 'Inactivo', `inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-bold ${active ? 'border-secondary/20 bg-secondary/10 text-secondary' : 'border-warning/20 bg-warning/10 text-warning'}`));
                } else {
                    td.textContent = pretty(value, typeof key === 'string' ? key : '');
                    if (isSettings && key === 'name') td.classList.add('font-semibold', 'text-on-primary');
                }
                tr.append(td);
            }
            if (actions) {
                const td = el('td', null, isSettings ? 'px-6 py-4' : 'border-b border-primary-700 p-3'); td.dataset.label = 'Acciones';
                const group = el('div', null, compactInventory?'iw-row-controls':'flex flex-wrap items-center gap-2'); actions(row, group); td.append(group); tr.append(td);
            }
            body.append(tr);
        }
        t.append(body); wrap.append(t); parent.append(wrap);
        if (!rows.length) {
            const empty = el('div', null, isSettings ? 'm-6 rounded-2xl border border-primary-700/60 bg-primary-700/50 p-8 text-center' : 'py-4 text-primary-200');
            if (isSettings) { const icon = el('span', 'inventory_2', 'material-symbols-outlined text-5xl text-primary-200'); icon.setAttribute('aria-hidden', 'true'); empty.append(icon); }
            empty.append(el('p', 'Sin registros para esta consulta.', isSettings ? 'mt-4 text-lg font-bold text-on-primary' : ''));
            parent.append(empty);
        }
    }
    function paged(data, columns, parent, actions, path, isCurrent = () => true) {
        const area = el('div', null, 'space-y-4'); parent.append(area);
        const show = page => {
            area.replaceChildren(); table(page.data || [], columns, area, actions, false);
            const nav = el('nav', null, isSettings ? 'flex flex-wrap items-center justify-between gap-3 bg-primary-700/40 px-6 py-5' : 'mt-4 flex flex-wrap items-center gap-3'); nav.setAttribute('aria-label', 'Paginación del listado'); area.append(nav);
            const go = async number => {
                if (!isCurrent()) return;
                const [endpoint, query = ''] = path.split('?');
                const params = new URLSearchParams(query); params.set('page', number);
                const result = await api(`${endpoint}?${params}`);
                if (isCurrent()) show(result);
            };
            const previous = button('Anterior', () => go(page.current_page - 1), nav); previous.disabled = !page.prev_page_url;
            nav.append(el('span', `Página ${page.current_page || 1} de ${page.last_page || 1} · ${page.total || 0} registros`, 'px-3 py-2 text-sm'));
            const next = button('Siguiente', () => go(page.current_page + 1), nav); next.disabled = !page.next_page_url;
        };
        show(data);
    }
    const areaLabels = { polvorin: 'Polvorín', stand: 'Puestos', raw_material: 'Materia prima', external: 'Fuera de almacén' };
    const locationLabel = l => `${areaLabels[l.inventory_area] || areaLabels[l.type === 'stand' ? 'stand' : 'external']} · ${l.name}`;
    const storage = () => field('warehouse_location_id', 'Destino / origen del inventario', 'select', { options: (config.catalogs.inventory_locations || []).filter(l => ['warehouse', 'stand'].includes(l.type)).map(l => [l.id, locationLabel(l)]) });
    const warehouse = () => field('warehouse_location_id', 'Almacén', 'select', { options: (config.catalogs.inventory_locations || []).filter(x => x.type === 'warehouse').map(x => [x.id, x.name]) });
    const notes = () => field('notes', 'Notas', 'textarea', { optional: true });
    const productFields = () => [field('name', 'Nombre'), field('sku', 'SKU', 'text', { optional: true }), field('caliber', 'Calibre (pulgadas)', 'text', { optional: true }), select('product_role_id', 'Tipo de artículo', 'product_roles'), field('sales_group', 'Grupo de venta', 'select', {string:true,value:'unclassified',options:[['unclassified','Sin clasificar'],['toy','Juguetería pirotécnica'],['event','Eventos']]}), select('category_id', 'Categoría', 'categories', { optional: true }), field('unit', 'Unidad', 'text', { value: 'pz' }), field('reference_value', 'Valor de referencia', 'number', { optional: true }), field('purchase_cost', 'Costo', 'number', { optional: true }), field('sale_price', 'Precio Unidad', 'number', { optional: true }), ...[['package','Paquete'],['wholesale_package','Paquete mayoreo'],['distributor','Distribuidor']].flatMap(([key,label])=>[field('price_'+key,'Precio '+label,'number',{optional:true,min:0}),field('units_'+key,'Unidades sueltas por '+label,'number',{optional:true,min:1})]),field('inventory_pack_size','Unidades sueltas por paquete de inventario','number',{min:1,value:1}),field('open_unit_name','Nombre de la unidad suelta','text',{value:'unidad'}), field('minimum_stock', 'Mínimo', 'number', { value: 0 }), select('legacy_equipment_id', 'Equipo del catálogo anterior', 'equipments', { optional: true }), field('description', 'Descripción', 'textarea', { optional: true }), field('attributes', 'Atributos', 'attributes'), field('effects', 'Efectos', 'multiple', { options: options('effects'), optional: true }), field('colors', 'Colores', 'multiple', { options: options('colors'), optional: true }), ...(permissions.has('inventory.capture.regulated') ? [field('requires_document_review','Control documental para operaciones especiales (no bloquea el POS)','checkbox',{value:true})] : []), ...['active', 'tracks_inventory', 'is_consumable', 'is_returnable', 'is_sellable', 'is_event_usable'].map((name, i) => field(name, ['Activo', 'Controla inventario', 'Consumible', 'Retornable', 'Vendible', 'Usable en eventos'][i], 'checkbox', { value: name !== 'is_returnable' }))];
    async function inventoryCount(productId, locationId) {
        if (!(config.catalogs.products || []).some(p => p.tracks_inventory)) { msg('Agrega primero un producto o material que controle inventario en Catálogo → Productos.', true); return; }
        if (!(config.catalogs.inventory_locations || []).some(l => ['warehouse', 'stand'].includes(l.type))) { msg('Crea primero la ubicación de polvorín, puesto o materia prima en Configuración → Inventario → Ubicaciones.', true); return; }
        const f = form('Actualizar inventario físico', [field('product_id', 'Producto o material', 'select', { options: (config.catalogs.products || []).filter(p => p.tracks_inventory).map(p => [p.id, p.name]) }), field('location_id', 'Área y ubicación', 'select', { options: (config.catalogs.inventory_locations || []).filter(l => ['warehouse', 'stand'].includes(l.type)).map(l => [l.id, locationLabel(l)]) }), field('purpose', 'Motivo del conteo', 'select', { string: true, options: [['correction', 'Corrección por conteo físico'], ['initial', 'Carga inicial (sin movimientos anteriores)']] }), field('expected_quantity', 'Existencia actual en el sistema', 'number', { readonly: true }), field('quantity', 'Existencia real contada (paquetes cerrados si se fracciona)', 'number', { min: 0 }),field('loose_quantity','Sueltos contados (solo productos fraccionados)','number',{min:0,optional:true}), field('notes', 'Motivo u observaciones', 'textarea')], (data, _, key) => api('inventory/counts', 'POST', data, key), { product_id: productId, location_id: locationId });
        dialogContent.prepend(el('p','Cuenta la existencia real que tienes ahora, después de las ventas realizadas. Este conteo concilia las ventas pendientes sin restarlas otra vez.','mb-4 text-primary-200'));
        dialogContent.prepend(el('p', 'Captura la cantidad total que existe físicamente, incluida cero. Se registra únicamente la diferencia como ajuste en el Kardex, sin crear una compra.', 'mb-5 text-sm text-primary-200'));
        let revision = 0;
        const refresh = async (preserveCount = false) => {
            const current = ++revision; const save = f.querySelector('[type=submit]'); f.dataset.refreshing='true'; save.disabled = true;
            try {
                const data = await api(`inventory/balances/${f.elements.product_id.value}?location_id=${f.elements.location_id.value}`);
                if (current !== revision) return;
                f.elements.expected_quantity.value = formatInventoryQuantity(data.quantity); if(preserveCount!==true)f.elements.quantity.value = formatInventoryQuantity(data.quantity); f.dataset.refreshing=''; save.disabled = false;
            } catch (e) { if (current === revision) f.querySelector('[role=alert]').textContent = e.message; }
        };
        f.addEventListener('inventory:validation',()=>refresh(true));
        f.elements.product_id.addEventListener('change', refresh); f.elements.location_id.addEventListener('change', refresh); await refresh();
    }
    const link = (label, href, parent = toolbar) => { const a = el('a', label, 'inline-flex min-h-16 items-center rounded-xl border border-primary-600 px-4 py-3 text-lg font-semibold text-secondary'); if(compactInventory)a.className='pc-button';a.href = href; parent.append(a); return a; };
    function quickMovement(direction) {
        form(direction === 'in' ? 'Agregar mercancía' : 'Retirar mercancía', [select('product_id','Producto','products'), {...storage(), name:'location_id'}, field('quantity','Cantidad','number',{min:0.001}), field('reason','Motivo','select',{string:true,options:direction==='in'?[['restock','Reabastecimiento'],['authorized_entry','Otra entrada autorizada']]:[['authorized_exit','Salida autorizada'],...(permissions.has('inventory.adjust')?[['damage','Daño'],['loss','Extravío'],['waste','Merma']]:[])]}), field('reference','Referencia','text',{optional:true}), field('notes','Observaciones / motivo','textarea')], (d,_,key)=>api('inventory/quick-movements','POST',{...d,direction},key));
    }
    async function needs() {
        title.textContent='Necesidades de inventario';
        canButton('rules.manage','Prioridad y alertas',async()=>{const policy=(await api('inventory/supply-policy')).data;form('Política de abastecimiento',[field('priority','Prioridad','select',{string:true,options:[['date_created','Fecha del evento; después antigüedad'],['created_date','Antigüedad del registro; después fecha']]}),field('alert_days','Días de anticipación para alertas','number',{min:0,max:90})],(d,_,key)=>api('inventory/supply-policy','PUT',d,key),policy);},compactInventory?headerActions:toolbar);
        const fs=[inputField(field('days','Próximos días','select',{value:30,options:[7,15,30,60,90].map(n=>[n,n+' días'])})),inputField(field('from','Desde (opcional)','date',{optional:true})),inputField(field('to','Hasta (opcional)','date',{optional:true})),inputField({...storage(),name:'location_id',optional:true})];fs.forEach(f=>toolbar.append(f.wrapper));
        const download=link('Exportar CSV','#');
        const query=async()=>{const params=new URLSearchParams(readFields(fs));download.href=`${base}/inventory/needs/export?${params}`;const report=(await api(`inventory/needs?${params}`)).data;content.replaceChildren(el('p',`${report.from} — ${report.to}. Las compras y los traslados pendientes no cuentan como disponibles.`,'text-lg'));table(report.products,[['name','Producto'],[r=>inventoryStockValue(r,'physical_stock'),'Físico'],[r=>inventoryStockValue(r,'available_stock'),'Disponible'],['pending_demand','Demanda'],['missing','Faltante'],['suggested_restock','Reabastecer']],content,(r,td)=>{button('Detalle',()=>{recordDetails('Necesidades · '+(r.display_name||r.name),r,[['name','Producto'],['reserved_stock','Reservado'],['minimum_stock','Mínimo'],['next_event_date','Próximo evento'],['pending_demand','Demanda pendiente'],['suggested_restock','Reabastecer']]);for(const e of r.events||[])if(permissions.has('events.prepare'))link(`#${e.event_id} · ${e.missing} faltantes`,`/events/${e.event_id}/preparation`,dialogContent);},td);});if(report.unresolved_requirements.length){content.append(el('h3','Requerimientos por especificación pendientes de seleccionar','text-xl font-bold'));table(report.unresolved_requirements,[['event_id','Evento'],['name','Requerimiento'],['missing','Faltante']]);}};
        button('Consultar necesidades',query);await query();
    }
    async function transfers() {
        title.textContent='Transferencias entre ubicaciones';
        canButton('inventory.dispatch','Crear traslado',async()=>{const destinations=(await api('inventory/transfer-destinations')).data;form('Crear traslado (sin salida hasta enviar)',[{...storage(),name:'from_location_id'},field('to_location_id','Destino','select',{options:destinations.map(l=>[l.id,l.name])}),field('notes','Motivo del traslado','textarea')],(d,items,key)=>api('inventory/transfers','POST',{...d,items,request_id:key},key),{},{fields:[select('product_id','Producto','products'),field('quantity','Cantidad','number',{min:0.001})]});},compactInventory?headerActions:toolbar);
        const data=(await api('inventory/transfers')).data;
        // Keep server pagination and unwrap the shared data envelope on following pages.
        const show=async page=>{content.replaceChildren();table(page.data,[['id','Traslado'],[r=>options('inventory_locations').find(l=>l[0]===r.from_location_id)?.[1]||`#${r.from_location_id}`,'Origen'],[r=>options('inventory_locations').find(l=>l[0]===r.to_location_id)?.[1]||`#${r.to_location_id}`,'Destino'],['status','Estado'],['notes','Motivo']],content,(r,td)=>{button('Detalle',async()=>{const detail=(await api(`inventory/transfers/${r.id}`)).data;document.getElementById('inventory-dialog-title').textContent=`Traslado #${r.id}`;dialogContent.replaceChildren();table(detail.items,[['name','Producto'],['quantity','Cantidad'],['unit','Unidad']],dialogContent);dialog.showModal();},td);rowOperations(td,(r.status==='draft'?[['send','Confirmar envío','inventory.dispatch'],['cancel','Cancelar borrador','inventory.dispatch']]:r.status==='in_transit'?[['receive','Confirmar recepción física','inventory.return']]:[]).map(([action,label,permission])=>[label,async()=>{if(!confirm(`${label} del traslado #${r.id}?`))return;await api(`inventory/transfers/${r.id}/${action}`,'POST',{});await load();},permission]))});const nav=el('nav',null,'flex flex-wrap gap-3');content.append(nav);const go=async n=>show((await api(`inventory/transfers?page=${n}`)).data);button('Anterior',()=>go(page.current_page-1),nav).disabled=!page.prev_page_url;nav.append(el('span',`Página ${page.current_page} de ${page.last_page}`));button('Siguiente',()=>go(page.current_page+1),nav).disabled=!page.next_page_url;};await show(data);
    }
    function inspectStock(row, scope, trigger) {
        const labels={polvorin:'Polvorín',stand:'Puestos',raw_material:'Materia prima'};
        document.getElementById('inventory-dialog-title').textContent='Existencias · '+(row.display_name||row.name);
        const place=(config.catalogs.inventory_locations||[]).find(l=>String(l.id)===String(scope.location_id));
        dialogContent.replaceChildren(el('p',[labels[scope.inventory_area],place?.name||'Todas las ubicaciones del área',row.sku?'SKU: '+row.sku:'Sin SKU',row.unit||'Unidad sin configurar'].filter(Boolean).join(' · '),'text-sm text-primary-200'));
        const dl=el('dl',null,'iw-record-details');
        for(const [key,label]of [['physical_stock','Existencia física'],['reserved_stock','Reservado'],['available_stock','Disponible'],['shortage_stock','Faltante'],['minimum_stock','Mínimo'],['protected_stock','Protegido'],['pending_sale_stock','Ventas por conciliar'],['pending_commercial_stock','Entregas por conciliar'],['open_stock','Sueltos de paquetes abiertos'],['in_transit_stock','En tránsito'],['consigned_stock','En consignación'],['incoming_stock','Compra pendiente']]){
            const value=stockCell(row,key),box=el('div');box.append(el('dt',label),el('dd',value+(key==='open_stock'&&typeof row.open_stock==='number'?' '+(row.open_unit_name||'unidades'):'')));dl.append(box);
        }dialogContent.append(dl);dialogTrigger=trigger||document.activeElement;dialog.showModal();
    }
    async function inventory() {
        title.textContent = 'Existencias';
        stockWorkspace?.dispose();
        canButton('inventory.adjust', 'Actualizar inventario físico', () => inventoryCount(),headerActions);
        if (permissions.has('inventory.capture.receive') || permissions.has('inventory.adjust')) button('Agregar mercancía', () => quickMovement('in'),headerActions);
        canButton('inventory.dispatch', 'Retirar mercancía', () => quickMovement('out'),headerActions);
        stockWorkspace=await inventoryWorkspace({api,host:content,toolbar,catalogs:config.catalogs,userId:config.user_id,locationRequired:config.location_required===true,permissions,onInspect:inspectStock,
            onCount:(id,location)=>{dialogTrigger=document.activeElement;return inventoryCount(id,location||undefined);},
            onMinimum:(id,location)=>{dialogTrigger=document.activeElement;return form('Mínimo por ubicación',[{...storage(),name:'location_id'},field('minimum_stock','Stock mínimo','number',{min:0})],(d,_,key)=>api('inventory/minimums','PUT',{...d,product_id:id},key),{location_id:location});},
            onProduct:id=>{dialogTrigger=document.activeElement;return productDetail(id);}});
    }
    async function productDetail(id) {
        const product = await api(section==='products'?`products/catalog/${id}`:`products/${id}`);
        document.getElementById('inventory-dialog-title').textContent = product.display_name || product.name; dialogContent.replaceChildren();
        table([product], [['sku', 'SKU'], ['reference_value', 'Valor'], ['purchase_cost', 'Costo'], ['attributes', 'Atributos'], [r => r.effects.map(id => options('effects').find(x => x[0] === id)?.[1] || id).join(', '), 'Efectos'], [r => r.colors.map(id => options('colors').find(x => x[0] === id)?.[1] || id).join(', '), 'Colores']], dialogContent);
        if (section === 'products') if(permissions.has('products.manage'))link('Editar artículo',`/settings/products/${id}/edit`,dialogContent);
        if(section==='products'&&permissions.has('products.manage'))button('Administrar presentaciones',()=>{dialog.close();presentations(id);},dialogContent);
        button('Kardex', async () => { const ledger = await api(`inventory/movements?product_id=${id}`); paged(ledger, [['occurred_at', 'Fecha'], ['movement_type', 'Tipo'], ['origin', 'Origen'], ['destination', 'Destino'], ['quantity', 'Cantidad'], ['balance', 'Saldo total']], dialogContent, null, `inventory/movements?product_id=${id}`); }, dialogContent);
        dialog.showModal();
    }
    async function presentations(id){
        const data=await api(`products/${id}/presentations`);id=data.product_id||id;document.getElementById('inventory-dialog-title').textContent='Presentaciones · '+(data.name||id);dialogContent.replaceChildren();
        if(data.setup_required){dialogContent.append(el('p','Aplica primero la migración de consolidación para administrar presentaciones.'));dialog.showModal();return;}
        const specs=[field('name','Presentación (c/u, c/12...)'),field('sku','REF / SKU'),field('barcode','Código de barras','text',{optional:true}),field('qr_code','Contenido del QR registrado','text',{optional:true}),field('price','Precio','number',{optional:true,min:0}),field('cost','Costo','number',{optional:true,min:0}),field('unit','Unidad de inventario'),field('is_active','Presentación activa','checkbox',{value:true}),field('tracks_inventory','Controla inventario independiente','checkbox',{value:true})];
        const edit=p=>{dialog.close();form(p?'Editar presentación':'Nueva presentación',specs,d=>api(`products/${id}/presentations${p?'/'+p.id:''}`,p?'PUT':'POST',d),p||{});};
        button('Agregar presentación',()=>edit(null),dialogContent);dialogContent.append(el('p','Cada fila es una presentación real. Al crearla y dejarla activa queda disponible en el punto de venta, sin revisiones manuales. Paquete, Paquete mayoreo y Distribuidor son tarifas de esa presentación.','my-4 text-primary-200'));
        table(data.presentations,[['name','Presentación'],['sku','REF'],['price','Precio base'],[p=>p.is_active?'Sí':'No','Activa']],dialogContent,(p,td)=>{button('Editar',()=>edit(p),td);button('Historial',async()=>{const ledger=await api(`products/${id}/presentations/${p.id}/history`);dialogContent.replaceChildren();paged(ledger,[['occurred_at','Fecha'],['movement_type','Movimiento'],['quantity','Cantidad'],['reference','Referencia']],dialogContent);},td);});dialog.showModal();
    }
    async function products() {
        title.textContent = 'Catálogo de productos';
        catalogWorkspace?.dispose();
        productsSearch?.dispose();
        catalogWorkspace=await catalogAdministration({api,host:content,toolbar,permissions,base,mountProducts:async(host,bar)=>{
            if(permissions.has('products.manage')){const create=link('Nuevo producto','/settings/products/create',headerActions||bar);create.className='pc-button pc-primary pc-create';create.dataset.productListOnly='';}
            productsSearch=await productCatalogTable({api,host,toolbar:bar,permissions,userId:config.user_id,base,csrf:document.getElementById('inventory-csrf').value,onDetail:productDetail,onError:e=>msg(e.message,true)});return productsSearch;
        }});
        const productId = new URLSearchParams(location.search).get('product_id');
        if (productId && /^\d+$/.test(productId)) await productDetail(Number(productId));
    }
    function recordDetails(label, row, columns) {
        document.getElementById('inventory-dialog-title').textContent=label;
        dialogContent.replaceChildren();const dl=el('dl',null,'iw-record-details');
        for(const [key,title]of columns){const box=el('div');box.append(el('dt',title),el('dd',pretty(typeof key==='function'?key(row):row[key],typeof key==='string'?key:'')));dl.append(box);}
        dialogContent.append(dl);if(!dialogTrigger?.isConnected)dialogTrigger=document.activeElement;dialog.showModal();
    }
    async function kardex() {
        title.textContent = 'Kardex';
        const specs = [select('product_id', 'Producto', 'products', { optional: true }), select('category_id', 'Categoría', 'categories', { optional: true }), select('location_id', 'Ubicación', 'inventory_locations', { optional: true }), field('date_from', 'Desde', 'date', { optional: true }), field('date_to', 'Hasta', 'date', { optional: true }), field('movement_type', 'Movimiento', 'select', { optional: true, string: true, options: ['purchase_receipt', 'event_dispatch', 'event_return', 'adjustment_in', 'adjustment_out', 'correction', 'damage', 'loss', 'consumption', 'transfer', 'sale', 'stand_transfer', 'stand_return'].map(x => [x, x]) }), field('event_id', 'Evento', 'number', { optional: true }), field('purchase_id', 'Compra', 'number', { optional: true }), field('created_by', 'ID de usuario', 'number', { optional: true }), field('origin','Origen documental','select',{optional:true,string:true,options:[['sale','Venta'],['event','Evento'],['purchase','Compra'],['transfer','Traslado'],['count','Conteo físico'],['adjustment','Ajuste'],['commercial','Operación comercial'],['capture','Captura revisada'],['legacy','Apertura histórica']]}), field('sale_id','Venta #','number',{optional:true}),field('transfer_id','Traslado #','number',{optional:true}),field('commercial_operation_id','Operación comercial #','number',{optional:true})];
        const fs = specs.map(s => inputField(s));
        fs.filter(f=>['product_id','location_id'].includes(f.spec.name)).forEach(f=>toolbar.append(f.wrapper));
        const more=el('details',null,'pc-menu iw-secondary-filters');more.append(el('summary','Más filtros'));const fields=el('div',null,'pc-popover pc-filter-fields');fs.filter(f=>!['product_id','location_id'].includes(f.spec.name)).forEach(f=>fields.append(f.wrapper));more.append(fields);toolbar.append(more);
        const columns=[['occurred_at','Fecha'],['product_name','Producto'],['movement_type','Movimiento'],['origin','Origen'],['destination','Destino'],['quantity','Cantidad'],[r=>(r.balance_changes||[]).map(b=>`${b.location}: ${b.before} → ${b.after}`).join(' · '),'Antes → después'],['balance','Saldo'],['reference','Referencia'],['source_document','Documento de origen'],['actor','Usuario']];
        let generation=0;
        const query = async () => {const current=++generation;const params=new URLSearchParams(readFields(fs));const path=`inventory/movements?${params}`;content.setAttribute('aria-busy','true');try{const result=await api(path);if(current!==generation)return;content.replaceChildren();paged(result,columns.filter((_,i)=>[0,1,2,5,9].includes(i)),content,(r,td)=>{button('Detalle',()=>recordDetails('Movimiento #'+r.id,r,columns),td);canButton('inventory.adjust','Corregir',()=>form('Movimiento inverso',[field('reason','Motivo','textarea')],d=>api(`inventory/movements/${r.id}/reverse`,'POST',d)),td);},path,()=>current===generation);}finally{if(current===generation)content.setAttribute('aria-busy','false');}};
        button('Filtrar',async()=>{more.open=false;await query();});button('Exportar Kardex CSV',()=>{window.location.assign(`${base}/inventory/movements/export?${new URLSearchParams(readFields(fs))}`);},compactInventory?headerActions:toolbar);await query();
    }
    const currency = value => `$${Number(value || 0).toFixed(2)}`;
    const productName = id => options('products').find(([value]) => value === Number(id))?.[1] || `Producto #${id}`;
    const saleFields = () => [field('date', 'Fecha', 'date', { value: root.dataset.today }), field('client_name', 'Cliente'), field('client_phone', 'Teléfono', 'text', { optional: true }), field('client_email', 'Correo', 'email', { optional: true }), field('client_address', 'Dirección', 'text', { optional: true }), select('client_type_id', 'Tipo de cliente', 'client_types', { optional: true }), { ...storage(), optional: true }, field('status', 'Estado', 'select', { string: true, value: (config.catalogs.inventory_locations || []).some(l => ['warehouse', 'stand'].includes(l.type)) ? 'completed' : 'draft', options: [['draft', 'Borrador'], ['completed', 'Finalizada']] }), field('discount', 'Descuento ($)', 'number', { value: 0, step: '0.01' }), field('tax', 'Impuesto ($)', 'number', { value: 0, step: '0.01' }), notes()];
    const saleItemFields = () => [field('product_id', 'Producto o material', 'select', { options: (config.catalogs.products || []).filter(product => product.active && product.is_sellable).map(product => [product.id, product.name]) }), field('quantity', 'Cantidad', 'number', { min: 0.001, value: 1 }), field('unit_price', 'Precio unitario ($)', 'number', { step: '0.01' })];
    async function saleForm(id) {
        if (!id && !(config.catalogs.products || []).some(p => p.is_sellable)) { msg('Agrega primero un artículo vendible en Configuración → Productos.', true); return; }
        const data = id ? await api(`sales/${id}`) : null;
        if(data?.is_cashier){form(`Actualizar cliente de venta #${id}`,saleFields().filter(f=>['client_name','client_phone','client_email','client_address'].includes(f.name)).concat([field('client_permit','Permiso General','text',{optional:true})]),values=>api(`sales/${id}/customer`,'PUT',values),data.sale);return;}
        const fields = saleFields();
        if (data?.sale.status === 'completed') fields.find(field => field.name === 'status').options = [['completed', 'Finalizada']];
        form(id ? `Editar venta #${id}` : 'Nueva venta', fields, (values, items, key) => api(id ? `sales/${id}` : 'sales', id ? 'PUT' : 'POST', { ...values, items }, key), data?.sale || {}, { fields: saleItemFields(), initial: data?.items.map(item => ({ product_id: item.product_id, quantity: item.quantity, unit_price: item.unit_price })) });
    }
    async function saleDetail(id) {
        const data = await api(`sales/${id}`);
        document.getElementById('inventory-dialog-title').textContent = `Venta #${id}`; dialogContent.replaceChildren();
        table([data.sale], [['client_name', 'Cliente'], ['date', 'Fecha'], ['status', 'Estado'], [row => currency(row.total), 'Total']], dialogContent);
        table(data.items, [['product_name', 'Producto o material'], ['quantity', 'Cantidad'], ['unit', 'Unidad'], [row => currency(row.unit_price), 'Precio'], [row => currency(row.subtotal), 'Subtotal']], dialogContent);
        dialogContent.append(el('p', `Subtotal: ${currency(data.sale.subtotal)} · Descuento: ${currency(data.sale.discount)} · Impuesto: ${currency(data.sale.tax)} · Total: ${currency(data.sale.total)}`, 'py-4 font-semibold text-on-primary'));
        if(data.is_cashier){const link=el('a','Reimprimir / descargar PDF','inline-flex min-h-12 items-center text-secondary underline');link.href=`/inventory/operations/sales/${id}/receipt.pdf`;link.target='_blank';link.rel='noopener';dialogContent.append(link);}
        if (data.sale.notes) dialogContent.append(el('p', data.sale.notes, 'text-sm text-primary-200'));
        dialog.showModal();
    }
    async function checkoutHistoryPage(number) {
        document.getElementById('inventory-dialog-title').textContent='Operaciones generales de temporada';
        dialogContent.replaceChildren(el('p','Cargando comprobantes…'));if(!dialog.open)dialog.showModal();
        const page=(await api('sales/checkouts?page='+number)).data;if(!dialog.open)return;
        dialogContent.replaceChildren();table(page.data,[['folio','Folio'],['customer_name','Cliente'],[r=>currency(r.amount_cents/100),'Cobrado']],dialogContent,(r,cell)=>{const link=el('a','Reimprimir PDF','text-secondary underline');link.href=`/inventory/operations/sales/checkouts/${r.uuid}/receipt.pdf`;link.target='_blank';link.rel='noopener';cell.append(link);});
        const nav=el('nav',null,'flex flex-wrap gap-4');dialogContent.append(nav);
        const previous=button('Anterior',()=>checkoutHistoryPage(number-1),nav);previous.disabled=number<=1;
        const next=button('Siguiente',()=>checkoutHistoryPage(number+1),nav);next.disabled=number>=page.last_page;
    }
    async function sales() {
        title.textContent = 'Listado de ventas';
        createButton('sales.manage', 'Nueva venta', () => saleForm());
        button('Comprobantes de temporada y reparto por importes',()=>checkoutHistoryPage(1),toolbar);
        const filters = [inputField(field('q', 'Cliente', 'text', { optional: true })), inputField(field('status', 'Estado', 'select', { optional: true, string: true, options: [['draft', 'Borrador'], ['completed', 'Finalizada'], ['cancelled', 'Cancelada'], ['legacy', 'Registro anterior']] }))];
        filters.forEach(filter => toolbar.append(filter.wrapper));
        const show = async () => { content.replaceChildren(); const path = `sales?${new URLSearchParams(readFields(filters))}`;
            paged(await api(path), [['id', 'Folio'], ['client_name', 'Cliente'], ['date', 'Fecha'], ['status', 'Estado'], [row => currency(row.total), 'Total']], content, (row, actions) => {
                button('Detalle', () => saleDetail(row.id), actions);
                if (row.uses_operational_inventory && ['draft', 'completed'].includes(row.status)) {
                    canButton('sales.manage', 'Editar', () => saleForm(row.id), actions);
                    canButton('sales.manage', 'Cancelar', () => { form(`Cancelar venta #${row.id}`, [], (_, __, key) => api(`sales/${row.id}`, 'DELETE', {}, key)); dialogContent.prepend(el('p', 'Al cancelar una venta finalizada se reincorporan sus cantidades al almacén.', 'mb-5 text-sm text-primary-200')); }, actions);
                }
            }, path);
        };
        button('Filtrar', show); await show();
    }
    const purchaseFields = () => [field('purchase_date', 'Fecha', 'date', { value: root.dataset.today }), field('supplier_name', 'Proveedor', 'text', { optional: true }), field('expected_date', 'Fecha esperada', 'date', { optional: true }), field('status', 'Estado', 'select', { string: true, value: (config.catalogs.inventory_locations || []).some(l => ['warehouse', 'stand'].includes(l.type)) ? 'received' : 'ordered', options: [['received', 'Recibir ahora'], ['ordered', 'Pendiente de recibir'], ['draft', 'Borrador']] }), field('warehouse_location_id', 'Destino de la compra (polvorín, puesto o materia prima)', 'select', { options: (config.catalogs.inventory_locations || []).filter(location => ['warehouse', 'stand'].includes(location.type)).map(location => [location.id, locationLabel(location)]), optional: true }), field('tax', 'Impuesto ($)', 'number', { value: 0, step: '0.01' }), notes()];
    const purchaseItemFields = () => [select('product_id', 'Producto o material', 'products'), field('quantity', 'Cantidad', 'number', { min: 0.001, value: 1 }), field('unit_cost', 'Costo unitario ($)', 'number', { step: '0.01' })];
    async function purchaseForm(id) {
        if (!id && !(config.catalogs.products || []).length) { msg('Agrega primero un producto o material en Configuración → Productos.', true); return; }
        const data = id ? await api(`purchases/${id}`) : null;
        const received = data?.receipts.length > 0;
        let fields = purchaseFields();
        if (id) {
            fields = fields.filter(field => !received || !['warehouse_location_id', 'status'].includes(field.name));
            const status = fields.find(field => field.name === 'status'); if (status) status.options = [['ordered', 'Pendiente de recibir'], ['draft', 'Borrador']];
        }
        form(id ? `Editar compra #${id}` : 'Nueva compra', fields, (values, items, key) => api(id ? `purchases/${id}` : 'purchases', id ? 'PUT' : 'POST', { ...values, ...(items ? { items } : {}) }, key), data ? { ...data.purchase, purchase_date: data.purchase.date, notes: data.purchase.observations, warehouse_location_id: data.purchase.destination_location_id } : {}, received ? undefined : { fields: purchaseItemFields(), initial: data?.items.map(item => ({ product_id: item.product_id, quantity: item.quantity, unit_cost: item.unit_cost })) });
        if (received) dialogContent.prepend(el('p', 'Esta compra ya tiene recepciones. Los conceptos y cantidades se conservan; puedes editar sus datos generales.', 'mb-5 text-sm text-primary-200'));
    }
    async function purchaseDetail(id) {
        const data = await api(`purchases/${id}`);
        document.getElementById('inventory-dialog-title').textContent = `Compra #${id}`; dialogContent.replaceChildren();
        table([data.purchase], [['supplier_name', 'Proveedor'], ['date', 'Fecha'], ['status', 'Estado'], [row => currency(row.total), 'Total']], dialogContent);
        table(data.items, [[row => row.product_name || productName(row.product_id), 'Producto o material'], ['quantity', 'Cantidad comprada'], ['received_quantity', 'Recibido'], [row => currency(row.unit_cost), 'Costo'], [row => currency(Number(row.quantity) * Number(row.unit_cost)), 'Subtotal']], dialogContent);
        dialogContent.append(el('p', `Subtotal: ${currency(data.purchase.subtotal)} · Impuesto: ${currency(data.purchase.tax)} · Total: ${currency(data.purchase.total)}`, 'py-4 font-semibold text-on-primary'));
        if (data.purchase.observations) dialogContent.append(el('p', data.purchase.observations, 'text-sm text-primary-200'));
        dialog.showModal();
    }
    async function purchaseReceive(id) {
        const data = await api(`purchases/${id}`);
        form(`Recepción de compra #${id}`, [storage(), notes()], (values, items, key) => api(`purchases/${id}/receive`, 'POST', { ...values, items: items.filter(item => item.quantity > 0).map(item => ({ purchase_item_id: item.purchase_item_id, quantity: item.quantity })) }, key), {}, { fixed: true, initial: data.items.filter(item => Number(item.quantity) > Number(item.received_quantity)).map(item => ({ purchase_item_id: item.id, product_name: item.product_name || productName(item.product_id), quantity: Number(item.quantity) - Number(item.received_quantity) })), fields: [field('purchase_item_id', 'Línea', 'number', { readonly: true }), field('product_name', 'Producto o material', 'text', { readonly: true }), field('quantity', 'Cantidad recibida', 'number')] });
    }
    function purchaseDocumentUpload() {
        document.getElementById('inventory-dialog-title').textContent = 'Importar compra desde PDF';
        dialogContent.replaceChildren(el('p', 'Sube un presupuesto de venta con texto seleccionable (máximo 5 MB). Se extraerán fecha, cantidades y costos; completa el proveedor y relaciona cada concepto con tu catálogo.', 'mb-5 text-sm text-primary-200'));
        const upload = el('form', null, 'space-y-5');
        const label = el('label', 'Documento PDF', 'block space-y-2');
        const file = el('input'); file.type = 'file'; file.accept = 'application/pdf,.pdf'; file.required = true; label.append(file); upload.append(label);
        const error = el('p', '', 'text-warning'); error.setAttribute('role', 'alert'); upload.append(error);
        const submit = el('button', 'Leer documento', 'rounded-xl bg-secondary px-5 py-3 font-bold text-primary-900 disabled:opacity-50'); submit.type = 'submit'; upload.append(submit);
        upload.addEventListener('submit', async event => {
            event.preventDefault(); submit.disabled = true;
            try {
                if (file.files[0].size > 5 * 1024 * 1024) throw new Error('El PDF debe pesar como máximo 5 MB.');
                const payload = new FormData(); payload.append('document', file.files[0]);
                const data = await api('purchases/documents/preview', 'POST', payload);
                if (data.purchase_id) { dialog.close(); window.location.assign(`/panel/purchases/${data.purchase_id}`); return; }
                dialog.close();
                const fields = purchaseFields().filter(spec => !['purchase_date', 'tax', 'expected_date'].includes(spec.name)).map(spec => spec.name === 'supplier_name' ? { ...spec, optional: false } : spec);
                const status = fields.find(spec => spec.name === 'status'); status.value = 'ordered'; status.options = status.options.filter(([value]) => value !== 'received' || permissions.has('purchases.receive'));
                form('Registrar compra del documento', fields, (values, items) => api('purchases/documents/import', 'POST', { ...values, token: data.token, items: items.map(item => ({ product_id: item.product_id })) }), {}, {
                    fixed: true,
                    initial: data.items.map((item, line_index) => ({ ...item, line_index, product_id: item.product_id ?? '' })),
                    fields: [field('description', 'Concepto en el documento', 'text', { readonly: true }), field('product_id', 'Producto o material del catálogo', 'catalog-autocomplete', {
                        createProduct: (details, row) => api('purchases/documents/products', 'POST', { ...details, token: data.token, line_index: row.line_index }),
                    }), field('quantity', 'Cantidad', 'number', { readonly: true }), field('unit_cost', 'Costo unitario ($)', 'number', { readonly: true, step: '0.01' })],
                });
                dialogContent.prepend(el('p', `${data.document_type} · Fecha: ${data.purchase_date} · ${data.items.length} conceptos · Total: ${currency(data.total)}. ${data.warnings.join(' ')} Busca y selecciona cada producto; si no hay coincidencias, créalo aquí mismo.`, 'mb-5 text-sm text-primary-200'));
            } catch (e) { error.textContent = e.message; } finally { submit.disabled = false; }
        });
        dialogContent.append(upload); dialog.showModal();
    }
    async function purchases() {
        title.textContent = 'Listado de compras';
        createButton('purchases.create', 'Nueva compra', () => purchaseForm());
        canButton('purchases.create', 'Importar PDF', purchaseDocumentUpload, headerActions);
        const filters = [inputField(field('q', 'Proveedor', 'text', { optional: true })), inputField(field('status', 'Estado', 'select', { optional: true, string: true, options: [['draft', 'Borrador'], ['ordered', 'Pendiente'], ['partial', 'Recepción parcial'], ['received', 'Recibida'], ['cancelled', 'Cancelada']] }))];
        filters.forEach(filter => toolbar.append(filter.wrapper));
        const show = async () => { content.replaceChildren(); const path = `purchases?${new URLSearchParams(readFields(filters))}`;
            paged(await api(path), [['id', 'Folio'], ['supplier_name', 'Proveedor'], ['date', 'Fecha'], ['status', 'Estado'], [row => currency(row.total), 'Total']], content, (row, actions) => {
                button('Detalle', () => purchaseDetail(row.id), actions);
                if (!row.uses_operational_inventory) { actions.append(el('span', 'Compra anterior', 'text-xs text-primary-200')); return; }
                if (['draft', 'ordered', 'partial', 'received'].includes(row.status)) {
                    canButton('purchases.create', 'Editar', () => purchaseForm(row.id), actions);
                    canButton('purchases.create', 'Cancelar', () => { form(`Cancelar compra #${row.id}`, [], () => api(`purchases/${row.id}`, 'DELETE')); dialogContent.prepend(el('p', 'Las cantidades recibidas se conservan en inventario. La cancelación anula únicamente el saldo pendiente.', 'mb-5 text-sm text-primary-200')); }, actions);
                }
                if (['ordered', 'partial'].includes(row.status)) canButton('purchases.receive', 'Recibir', () => purchaseReceive(row.id), actions);
            }, path);
        };
        button('Filtrar', show); await show();
    }
    const definitions = {
        categories: ['Categorías', [field('name', 'Nombre'), field('code', 'Código')]],
        attributes: ['Atributos', [field('name', 'Nombre'), field('code', 'Código'), field('data_type', 'Tipo de dato', 'select', { string: true, options: [['number', 'Número'], ['string', 'Texto'], ['boolean', 'Sí/No'], ['json', 'Lista u objeto']] }), field('unit', 'Unidad', 'text', { optional: true })]],
        effects: ['Efectos', [field('name', 'Nombre'), field('code', 'Código')]], colors: ['Colores', [field('name', 'Nombre'), field('code', 'Código')]],
        locations: ['Ubicaciones', [field('name', 'Nombre'), field('code', 'Código'), field('type', 'Tipo', 'select', { string: true, options: [['warehouse', 'Almacén'], ['stand', 'Puesto'], ['technician', 'Técnico'], ['event', 'Evento'], ['damaged', 'Daños'], ['quarantine', 'Cuarentena'], ['returns', 'Devoluciones']] }), field('inventory_area', 'Área de inventario', 'select', { string: true, optional: true, options: [['polvorin', 'Polvorín'], ['stand', 'Puestos'], ['raw_material', 'Materia prima'], ['external', 'Ubicación externa (evento, técnico, daños)']] }), select('parent_id', 'Ubicación superior', 'inventory_locations', { optional: true }), select('legacy_inventory_id', 'Inventario anterior a importar', 'inventories', { optional: true })]],
        profiles: ['Perfiles', [field('name', 'Nombre'), select('category_id', 'Categoría', 'categories'), field('description', 'Descripción', 'textarea', { optional: true }), field('constraints', 'Condiciones del perfil', 'constraints', { value: [] })]],
        'inventory-protection-rules': ['Protección', [field('name', 'Nombre'), select('category_id', 'Categoría', 'categories', { optional: true }), select('product_id', 'Producto', 'products', { optional: true }), field('priority', 'Prioridad', 'number', { value: 0 }), field('action', 'Acción', 'select', { string: true, options: [['protect_stock', 'Proteger cantidad'], ['penalize', 'Penalizar prioridad'], ['exclude', 'Excluir'], ['prefer', 'Preferir']] }), field('attribute_filters', 'Características que deben cumplir los productos', 'attribute-filters', { value: {} }), field('protected_quantity', 'Cantidad protegida', 'number', { optional: true }), field('protected_percentage', 'Porcentaje protegido', 'number', { optional: true }), field('applicable_event_types', 'Aplica a eventos', 'multiple', { options: options('event_types'), optional: true }), field('excluded_event_types', 'Eventos exceptuados', 'multiple', { options: options('event_types'), optional: true }), field('message', 'Mensaje para almacén', 'textarea', { optional: true })]],
        'allocation-rules': ['Asignación', [field('name', 'Nombre'), field('priority', 'Prioridad', 'number', { value: 0 }), field('scope', 'Ámbito', 'select', { string: true, options: [['global', 'Todos los productos'], ['category', 'Por categoría'], ['event_type', 'Por tipo de evento'], ['package', 'Por paquete'], ['product_profile', 'Por perfil de producto']] }), field('condition_json', 'Cuándo aplicar esta regla', 'allocation-conditions', { value: {} }), field('action_json', 'Qué debe hacer la regla', 'allocation-actions', { value: { score_delta: 20 } })]],
    };
    async function catalogs(rulesOnly = false) {
        title.textContent = isSettings ? `Listado de ${(rulesOnly ? 'reglas de inventario' : definitions[selectedCatalog]?.[0] || 'catálogos').toLowerCase()}` : rulesOnly ? 'Reglas de inventario' : definitions[selectedCatalog]?.[0] || 'Catálogos';
        const picker = inputField(field('catalog', 'Catálogo', 'select', { string: true, options: Object.entries(definitions).filter(([k]) => rulesOnly ? k.endsWith('rules') : !k.endsWith('rules')).map(([k, v]) => [k, v[0]]) })); if (rulesOnly) toolbar.append(picker.wrapper);
        const show = async () => {
            content.replaceChildren(); headerActions?.replaceChildren(); const name = selectedCatalog || picker.input.value; const [label, specs] = definitions[name]; const path = name.endsWith('rules') ? name : `inventory/catalogs/${name}`;
            createButton('rules.manage', `Agregar ${label.toLowerCase()}`, () => form(label, specs, d => api(path, 'POST', d)), content);
            const catalogColumns = [['name', 'Nombre']];
            if (['categories', 'attributes', 'effects', 'colors', 'locations'].includes(name)) catalogColumns.push(['code', 'Código']);
            if (name === 'attributes') catalogColumns.push([r => ({ number: 'Número', string: 'Texto', boolean: 'Sí / No', json: 'Lista u objeto' }[r.data_type]), 'Tipo'], ['unit', 'Unidad']);
            if (name === 'locations') catalogColumns.push([r => areaLabels[r.inventory_area], 'Área'], [r => ({ warehouse: 'Almacén', stand: 'Puesto', technician: 'Técnico', event: 'Evento', damaged: 'Daños', quarantine: 'Cuarentena', returns: 'Devoluciones' }[r.type]), 'Tipo']);
            if (name === 'profiles') catalogColumns.push([r => options('categories').find(x => x[0] === r.category_id)?.[1], 'Categoría']);
            if (name.endsWith('rules')) catalogColumns.push(['priority', 'Prioridad']);
            catalogColumns.push(['active', 'Estado']);
            paged(await api(path), catalogColumns, content, (r, td) => {
                canButton('rules.manage', 'Editar', async () => { const record = await api(`${path}/${r.id}`); form(label, [...specs, field('active', 'Activo', 'checkbox')], d => api(`${path}/${r.id}`, 'PUT', d), record); }, td);
                canButton('rules.manage', 'Desactivar', () => form('Desactivar registro', [], () => api(`${path}/${r.id}`, 'DELETE')), td);
                if (name === 'locations' && r.legacy_inventory_id && !r.adopted_at) canButton('inventory.adjust', 'Importar saldo inicial', () => form('Importar existencias anteriores', [], () => api(`inventory/locations/${r.id}/adopt`, 'POST', {})), td);
            }, path);
        }; if (rulesOnly) button('Consultar reglas', show); await show();
    }
    async function requirements() {
        title.textContent = isSettings ? 'Listado de requerimientos' : 'Requerimientos de paquetes';
        const picker = inputField(select('package_id', 'Paquete', 'packages'), { package_id: selectedPackage || undefined }); if (!selectedPackage) toolbar.append(picker.wrapper);
        const show = async () => { content.replaceChildren(); headerActions?.replaceChildren(); const id = picker.input.value; if (!id) return; const data = await api(`packages/${id}`);
            createButton('packages.manage', 'Agregar requerimiento', () => form('Requerimiento de paquete', [field('requirement_type', 'Tipo', 'select', { string: true, options: [['profile', 'Usar un perfil de producto'], ['specification', 'Definir características para una categoría'], ['specific_product', 'Exigir un producto específico'], ['material', 'Material'], ['equipment', 'Equipo']] }), select('product_id', 'Producto o equipo inventariable', 'products', { when: ['requirement_type', ['specific_product', 'material', 'equipment']] }), select('category_id', 'Categoría', 'categories', { when: ['requirement_type', ['specification']] }), select('profile_id', 'Perfil de producto', 'product_profiles', { when: ['requirement_type', ['profile']] }), field('quantity', 'Cantidad', 'number', { min: 0.001 }), field('reference_value', 'Valor de referencia', 'number', { optional: true }), field('value_tolerance', 'Tolerancia de valor', 'number', { optional: true }), field('allow_substitution', 'Permite sustitución', 'checkbox', { value: true }), field('metadata', 'Preferencias de selección', 'preferences', { value: {} }), field('constraints', 'Condiciones adicionales', 'constraints', { value: [] })], d => api(`packages/${id}/requirements`, 'POST', d)), content);
            table(data.requirements, [['id', 'ID'], ['requirement_type', 'Tipo'], ['quantity', 'Cantidad'], ['reference_value', 'Valor'], ['value_tolerance', 'Tolerancia'], [r => describeConstraints(r.constraints, config.catalogs), 'Condiciones']]);
        }; if (!selectedPackage) button('Abrir paquete', show); await show();
    }
    async function events() {
        title.textContent = 'Preparación de eventos';
        paged(await api('event-preparations'), [['id', 'Evento'], ['client_name', 'Cliente'], ['event_date', 'Fecha'], [r=>r.inventory_supply?.label,'Abastecimiento'], [r=>`${r.inventory_supply?.percent??0}%`,'Porcentaje'], [r=>r.inventory_supply?.missing,'Faltante'], ['logistics_status', 'Logística']], content, (r, td) => { const link = el('a', 'Preparar', 'text-secondary underline'); link.href = `/events/${r.id}/preparation`; td.append(link); }, 'event-preparations');
    }
    async function preparation() {
        const path = `events/${eventId}`; const data = await api(`${path}/preparation`); title.textContent = `Evento #${eventId} · ${data.event.client_name} · ${pretty(data.event.logistics_status)}`;
        if (permissions.has('mobile.protocol.manage')) { const link = el('a', 'Revisar / actualizar seguimiento técnico', 'rounded-xl bg-primary-700 px-4 py-3 font-semibold hover:bg-primary-600'); link.href = `/settings/events/${eventId}/protocol-upgrade`; toolbar.append(link); }
        const operationalLabels = { not_started: 'Sin iniciar', arrived: 'Llegada registrada', installed: 'Instalación terminada', detonated: 'Detonación registrada', finished: 'Evento finalizado' };
        content.append(el('p', `Avance técnico: ${operationalLabels[data.event.operational_status] || 'Sin iniciar'}`, 'text-primary-200'));
        const supply=data.supply || (await api(`${path}/inventory-supply`)).data;
        const indicator=el('p',`${supply.label} · ${supply.percent}% abastecido · ${supply.missing} faltantes`,'rounded-xl border p-4 text-xl font-bold');indicator.style.borderColor={green:'#22c55e',yellow:'#eab308',red:'#ef4444',blue:'#60a5fa',gray:'#9ca3af'}[supply.color];content.append(indicator);
        table(supply.requirements,[['name','Producto'],['required','Requerido'],['reserved','Reservado'],['delivered','Entregado'],['missing','Faltante']],content,(r,td)=>canButton('events.manage','Cambiar cantidad',()=>form('Cambiar requerimiento',[field('quantity','Cantidad requerida total','number',{min:0}),field('reason','Motivo','textarea')],(d,_,key)=>api(`${path}/inventory-requirements/${r.requirement_id}`,'PATCH',d,key),{quantity:r.required}),td));
        for(const warning of supply.warnings)content.append(el('p',warning.message,'text-warning'));
        canButton('events.manage','Reservar / cambiar almacén',()=>form('Reservar mercancía real',[{...storage(),name:'location_id'}],d=>api(`${path}/inventory-sync`,'POST',d)));
        canButton('events.manage','Agregar producto',()=>form('Agregar requerimiento',[select('product_id','Producto','products'),field('quantity','Cantidad requerida','number',{min:0.001})],(d,_,key)=>api(`${path}/inventory-requirements`,'POST',d,key)));
        if (!data.requirements.length) canButton('events.prepare', 'Importar requerimientos del evento', async () => { await api(`${path}/requirements/snapshot`, 'POST', {}); await load(); });
        canButton('events.prepare', 'Iniciar preparación', async () => { await api(`${path}/preparation/start`, 'POST', {}); await load(); });
        canButton('events.prepare', 'Crear picking', () => form('Picking', [warehouse()], (d,_,key) => api(`${path}/pickings`, 'POST', d,key)));
        canButton('events.prepare', 'Marcar preparación lista', async () => { await api(`${path}/preparation/complete`, 'POST', {}); await load(); });
        table(data.requirements, [[r => r.snapshot.product_name || r.snapshot.profile_name || r.snapshot.category_name || `#${r.id}`, 'Requerimiento'], ['requirement_type', 'Tipo'], ['quantity_required', 'Requerido'], ['quantity_allocated', 'Asignado'], ['status', 'Estado'], [r => describeConstraints(r.constraints, config.catalogs), 'Condiciones']], content, (r, td) => {
            button('Candidatos y asignación', () => candidates(r, path), td);
        });
        content.append(el('h3', 'Asignaciones', 'text-lg font-bold'));
        table(data.allocations, [['id', 'ID'], ['product_id', 'Producto'], ['quantity', 'Cantidad'], ['status', 'Estado']], content, (r, td) => { if (r.status === 'reserved') canButton('events.prepare', 'Sustituir', () => form('Sustitución', [select('product_id', 'Nuevo producto', 'products'), field('reason', 'Motivo', 'textarea'), field('override_reason', 'Motivo de uso protegido', 'textarea', { optional: true })], d => api(`requirement-allocations/${r.id}/replace`, 'POST', d)), td); });
        for (const picking of data.pickings) {
            const result = await api(`${path}/pickings/${picking.id}`); const box = el('div', null, 'space-y-3 rounded-xl border border-primary-600 p-4'); content.append(box); box.append(el('h3', `Picking #${picking.id} · ${pretty(picking.status)}`, 'font-bold'));
            table(result.items, [['id', 'Línea'], ['product_id', 'Producto'], ['quantity_required', 'Requerido'], ['quantity_picked', 'Surtido'], ['status', 'Estado']], box, (r, td) => { if (r.status !== 'confirmed' && picking.status === 'in_progress') canButton('events.prepare', 'Confirmar surtido', async () => { await api(`${path}/pickings/${picking.id}/items/${r.id}/confirm`, 'POST', { quantity_picked: Number(r.quantity_required) }); await load(); }, td); });
            if (picking.status === 'in_progress') canButton('events.prepare', 'Completar picking', async () => { await api(`${path}/pickings/${picking.id}/complete`, 'POST', {}); await load(); }, box);
            if (picking.status === 'completed' && !data.dispatches.some(d => d.picking_id === picking.id)) canButton('inventory.dispatch', 'Crear salida', () => form('Entrega a técnico', [select('technician_id', 'Técnico asignado al evento', 'technicians'), notes()], (d,_,key) => api(`${path}/dispatches`, 'POST', { ...d, picking_id: picking.id },key)), box);
        }
        for (const dispatch of data.dispatches) {
            const result = await api(`event-dispatches/${dispatch.id}`); const box = el('div', null, 'space-y-3 rounded-xl border border-primary-600 p-4'); content.append(box); box.append(el('h3', `Salida #${dispatch.id} · ${pretty(dispatch.status)}`, 'font-bold'));
            table(result.items, [['id', 'Línea'], ['product_id', 'Producto'], ['quantity', 'Cantidad entregada'], ['is_returnable', 'Retornable']], box);
            if(['draft','prepared'].includes(dispatch.status)) canButton('inventory.dispatch','Identificar series o activos',()=>form('Identificar una serie o código por unidad',result.items.map(i=>field(`series_${i.id}`,`${productName(i.product_id)} · ${i.quantity} unidades (una serie por línea)`,'textarea',{optional:true})),(d,_,key)=>api(`event-dispatches/${dispatch.id}/identity`,'PUT',{expected_version:dispatch.version,items:result.items.filter(i=>d[`series_${i.id}`]?.trim()).map(i=>({dispatch_item_id:i.id,serial_numbers:d[`series_${i.id}`].split(/[,\n]/).map(v=>v.trim()).filter(Boolean)}))},key)),box);
            if (['draft', 'prepared'].includes(dispatch.status)) canButton('inventory.dispatch', 'Confirmar salida física', () => form('Confirmar salida de almacén', [], (_, __, key) => api(`event-dispatches/${dispatch.id}/confirm`, 'POST', {}, key)), box);
            if (['confirmed', 'received'].includes(dispatch.status) && !data.returns.some(r => r.event_dispatch_id === dispatch.id)) canButton('inventory.return', 'Registrar conciliación', () => form('Devolución y consumo', [warehouse(), select('damaged_location_id', 'Ubicación de daños', 'inventory_locations', { optional: true }), notes()], (d, items, key) => api(`${path}/returns`, 'POST', { ...d, event_dispatch_id: dispatch.id, items }, key), {}, { fixed: true, initial: result.items.map(i => ({ dispatch_item_id: i.id, serial_number:i.serial_number, quantity_returned: 0, quantity_consumed: 0, quantity_damaged: 0, quantity_lost: 0 })), fields: [field('dispatch_item_id', 'Línea despachada', 'number',{readonly:true}), field('serial_number','Serie de la unidad','text',{optional:true,readonly:true}), ...['returned', 'consumed', 'damaged', 'lost'].map((f, i) => field(`quantity_${f}`, ['Devuelto', 'Consumido', 'Dañado', 'Perdido'][i], 'number', { value: 0 }))] }), box);
        }
        canButton('inventory.departure.issue','Emitir pase de salida',async()=>{const team=(await api(`${path}/inventory-team`)).data;form('Emitir pase después de recepción verificada',[field('technician_id','Técnico asignado','select',{options:team.map(t=>[t.id,t.name])}),field('expires_at','Vigencia hasta','datetime-local')],(d,_,key)=>api(`${path}/departure-passes`,'POST',{...d,expires_at:new Date(d.expires_at).toISOString(),dispatches:data.dispatches.filter(x=>x.technician_id===d.technician_id&&x.status!=='cancelled').map(x=>({id:x.id,version:x.version}))},key));});
        for(const pass of data.departure_passes||[]){const box=el('div',null,'rounded-xl border border-primary-600 p-4');content.append(box);box.append(el('p',`Pase ${pass.folio} · Vigencia: ${pass.expires_at} · ${pass.revoked_at?'Revocado':'Emitido (se revalida al consultar)'}`,'text-lg'));if(!pass.revoked_at)canButton('inventory.departure.revoke','Revocar pase',()=>form('Revocar pase',[field('reason','Motivo','textarea')],(d,_,key)=>api(`${path}/departure-passes/${pass.id}/revoke`,'POST',{...d,expected_version:pass.version},key)),box);}
        for (const ret of data.returns) if (ret.status === 'draft') canButton('inventory.return', `Confirmar devolución #${ret.id}`, () => form('Confirmar devolución', [], (_, __, key) => api(`event-returns/${ret.id}/confirm`, 'POST', {}, key)), content);
    }
    async function candidates(requirement, eventPath) {
        const location = (config.catalogs.inventory_locations || []).find(x => x.type === 'warehouse')?.id;
        document.getElementById('inventory-dialog-title').textContent = `Candidatos para requerimiento #${requirement.id}`; dialogContent.replaceChildren();
        const picker = inputField(warehouse(), { warehouse_location_id: location }); dialogContent.append(picker.wrapper);
        const area = el('div', null, 'mt-4 space-y-4'); dialogContent.append(area);
        const show = async () => { area.replaceChildren(); const result = await api(`${eventPath}/requirements/${requirement.id}/candidates?location_id=${picker.input.value}&include_protected=true`);
            table(result.candidates, [['name', 'Producto'], ['sku', 'SKU'], ['physical_stock', 'Físico'], ['reserved_stock', 'Reservado'], ['protected_stock', 'Protegido'], [r=>inventoryStockValue(r,'available_stock'), 'Disponible'], ['reference_value', 'Valor'], ['score', 'Score'], ['status', 'Estado'], ['reasons', 'Razones']], area, (r, td) => {
                if (r.compatible && r.physical_stock > 0) canButton('events.prepare', 'Asignar', () => { dialog.close(); form('Asignación física', [field('quantity', 'Cantidad', 'number', { min: 0.001 }), field('override_reason', 'Motivo para usar protegido (requiere permiso)', 'textarea', { optional: true })], d => api(`${eventPath}/requirements/${requirement.id}/allocations`, 'POST', { warehouse_location_id: Number(picker.input.value), allocations: [{ product_id: r.product_id, quantity: d.quantity }], ...(d.override_reason ? { override_reason: d.override_reason } : {}) })); }, td);
            });
        }; button('Consultar almacén', show, dialogContent); dialog.showModal(); if (location) await show();
    }
    async function audit() { title.textContent = 'Auditoría'; paged(await api('inventory/audit'), [['created_at','Fecha'],['actor_id','Actor'],['action','Acción'],['entity_type','Entidad'],['entity_id','ID']], content, (r,td)=>button('Detalle',()=>recordDetails('Auditoría #'+r.id,r,[['created_at','Fecha'],['actor_id','Actor'],['action','Acción'],['entity_type','Entidad'],['entity_id','ID'],['old_values','Antes'],['new_values','Después']]),td), 'inventory/audit'); }
    async function load() {
        stockWorkspace?.dispose();stockWorkspace=null;content.replaceChildren();toolbar.replaceChildren();if(compactInventory)headerActions?.replaceChildren(); content.setAttribute('aria-busy', 'true');
        try { await ({ inventory, summary:async()=>{title.textContent='Resumen de inventario';}, needs, transfers, products, kardex, purchases, sales, catalogs, requirements, events, preparation, rules: () => catalogs(true), audit }[section] || inventory)(); }
        catch (e) { title.textContent = 'No fue posible cargar el módulo'; msg(e.message, true); }
        finally { content.setAttribute('aria-busy', 'false');const menu=root.querySelector('[data-inventory-operations]');if(menu)menu.hidden=!headerActions?.childElementCount; }
        if (['sales', 'purchases'].includes(section) && root.dataset.action) {
            const action = root.dataset.action; root.dataset.action = '';
            const id = Number(root.dataset.record);
            try {
                if (action === 'show') await (section === 'sales' ? saleDetail(id) : purchaseDetail(id));
                else if (permissions.has(section === 'sales' ? 'sales.manage' : 'purchases.create')) await (section === 'sales' ? saleForm(action === 'edit' ? id : undefined) : purchaseForm(action === 'edit' ? id : undefined));
                else msg('No tienes permiso para esta operación.', true);
            } catch (error) { msg(error.message, true); }
        }
    }
    if(compactInventory){
        root.addEventListener('keydown',event=>{if(event.defaultPrevented||event.key!=='Escape')return;const menu=root.querySelector('details.pc-menu[open]');if(menu){event.preventDefault();menu.open=false;menu.querySelector('summary').focus();}});
        document.addEventListener('click',event=>{for(const menu of root.querySelectorAll('details.pc-menu[open]'))if(!menu.contains(event.target))menu.open=false;});
    }
    load();
}
