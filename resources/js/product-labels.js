const root = document.querySelector('[data-label-workspace]');
if (root) {
    const initial = JSON.parse(root.querySelector('[data-bootstrap]').textContent);
    const $ = selector => root.querySelector(selector);
    const node = (tag, text, className) => {
        const element = document.createElement(tag);
        if (text !== undefined) element.textContent = text;
        if (className) element.className = className;
        return element;
    };
    const form = $('[data-configuration]'), paper = $('[data-paper]'), status = $('[data-status]');
    const templateSelect = $('[data-template]'), storageKey = `psr:label-printing:v1:${initial.user_id}`;
    const fields = () => [...form.querySelectorAll('[name]')];
    let config = {...initial.defaults}, templates = initial.templates, queue = new Map();
    let page = 0, plan = null, lastValid = null, version = 0, readyVersion = -1, fieldErrors = {};
    let previewController, searchController, timer, searchPage = 1, searchPages = 1, searchTerm = '';
    let saving = false, outputPending = false, templateMode = 'create';
    try {
        const saved = JSON.parse(localStorage.getItem(storageKey) || 'null');
        if (saved && typeof saved === 'object') for (const key of Object.keys(config)) if (Object.hasOwn(saved, key)) config[key] = saved[key];
    } catch { /* Defaults remain usable if browser storage is unavailable. */ }

    const safeMessage = value => typeof value === 'string' && !/validation\.[\w.]+/.test(value) ? value : 'Revisa los valores indicados y vuelve a intentarlo.';
    const showError = message => { $('[data-error]').textContent = safeMessage(message); $('[data-error]').hidden = !message; };
    const payload = () => ({configuration: {...config}, items: [...queue.values()].map(row => ({key: row.key, copies: row.copies})), page});
    const normalizeKey = key => key.startsWith('configuration.') ? key.slice(14) : key;
    const selectable = row => (!row.identifier_format || row.identifier_format === config.format) && row.selectable !== false && !row.issues?.some(issue => issue.severity === 'error');
    const unavailable = row => row.unavailable_reason || row.issues?.filter(issue => issue.severity === 'error').map(issue => issue.message).join(' ') || 'Falta un identificador compatible. Revisa la ficha; el sistema no creará ni reemplazará códigos.';

    function permitted(key) {
        const range = initial.schema.ranges[key];
        return range ? ` Valores permitidos: ${range[0]}–${range[1]}.` : key === 'copies' ? ' Indica un entero entre 1 y 500.' : '';
    }
    async function failure(response) {
        const data = await response.json().catch(() => ({}));
        const error = Error(response.status >= 500 ? 'No fue posible completar la operación. Intenta de nuevo o solicita revisión al administrador.' : safeMessage(data.message || 'No se pudo completar la operación.'));
        error.status = response.status;
        error.errors = Object.fromEntries(Object.entries(data.errors || {}).map(([key, messages]) => [normalizeKey(key), [].concat(messages).map(message => /validation\./.test(message) ? `Revisa ${initial.schema.labels[normalizeKey(key)] || 'el campo indicado'}.${permitted(normalizeKey(key))}` : safeMessage(message))]));
        return error;
    }
    async function request(path, method = 'GET', body, signal) {
        const response = await fetch(initial.base + path, {method, signal, headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': initial.csrf}, ...(body ? {body: JSON.stringify(body)} : {})});
        if (!response.ok) throw await failure(response);
        return response.status === 204 ? null : response.json();
    }
    function remember() {
        try { localStorage.setItem(storageKey, JSON.stringify(config)); } catch { /* Printing remains available without browser persistence. */ }
    }
    function syncFullPreview() {
        $('[data-full-paper]').innerHTML = paper.querySelector('svg')?.outerHTML || '';
        $('[data-full-preview-state]').textContent = $('[data-preview-state]').textContent;
        $('[data-full-preview-measures]').textContent = [...$('[data-summary]').children].map(element => element.textContent).join(' · ');
        $('[data-preview-expand]').disabled = !paper.querySelector('svg');
    }
    function previewState(message) {
        $('[data-preview-state]').textContent = message;
        paper.dataset.stale = String(!!lastValid && readyVersion !== version);
        syncFullPreview();
    }
    function outputState(reason) {
        const enabled = !!plan?.printable && readyVersion === version && !outputPending;
        for (const selector of ['[data-print]', '[data-pdf]']) $(selector).disabled = !enabled;
        $('[data-output-reason]').textContent = reason || (enabled ? 'Lista para imprimir o descargar PDF a tamaño real (100%).' : 'Revisa la configuración y la selección antes de imprimir.');
    }
    function setErrors(errors) {
        fieldErrors = errors;
        for (const element of root.querySelectorAll('[data-field-error]')) element.textContent = (errors[element.dataset.fieldError] || []).join(' ');
        for (const input of fields()) input.setAttribute('aria-invalid', String(!!errors[input.name]?.length));
        $('[data-copies]').setAttribute('aria-invalid', String(!!errors.copies?.length));
        [...queue.values()].forEach((row, index) => {
            const input = [...root.querySelectorAll('[data-queue-key]')].find(element => element.dataset.queueKey === row.key);
            if (!input) return;
            const messages = errors[`items.${index}.copies`] || [];
            input.setAttribute('aria-invalid', String(messages.length > 0));
            document.getElementById(input.getAttribute('aria-describedby')).textContent = messages.join(' ');
        });
        const configuration = Object.keys(errors).filter(key => key in initial.defaults);
        const others = Object.keys(errors).filter(key => !(key in initial.defaults));
        const summary = $('[data-validation-summary]'); summary.replaceChildren();
        if (configuration.length) summary.append(node('strong', `Configuración: revisa ${configuration.length} campo${configuration.length === 1 ? '' : 's'}.`));
        if (others.length) summary.append(node('p', 'Selección: revisa las presentaciones o sus cantidades.'));
        const list = node('ul');
        for (const key of configuration.slice(0, 4)) {
            const item = node('li'), link = node('a', initial.schema.labels[key]);
            link.href = `#lp-${key}`;
            link.onclick = event => { event.preventDefault(); $('[data-advanced]').open = true; document.getElementById(`lp-${key}`)?.focus(); };
            item.append(link); list.append(item);
        }
        if (configuration.length > 4) list.append(node('li', `Y ${configuration.length - 4} campos más; consulta los mensajes debajo de cada entrada.`));
        if (list.childElementCount) summary.append(list);
        for (const key of others) for (const message of errors[key]) summary.append(node('p', safeMessage(message)));
        const advanced = configuration.filter(key => initial.schema.ranges[key]);
        $('[data-advanced-errors]').textContent = advanced.length ? `· ${advanced.length} campos por revisar` : '';
        if (advanced.length) $('[data-advanced]').open = true;
        for (const element of root.querySelectorAll('[data-custom-paper]')) element.hidden = !['custom', 'roll'].includes(config.paper) && !errors[element.dataset.field]?.length;
    }
    function localErrors() {
        const errors = {};
        for (const [key, [min, max]] of Object.entries(initial.schema.ranges)) {
            const value = config[key];
            if (value === '' || !Number.isFinite(Number(value)) || Number(value) < min || Number(value) > max) errors[key] = [`${initial.schema.labels[key]}: indica un número entre ${min} y ${max}.`];
        }
        for (const [key, values] of Object.entries({paper: ['letter', 'a4', 'custom', 'roll'], format: ['code39', 'code128', 'qr', 'both'], dpi: [203, 300, 600], orientation: ['portrait', 'landscape'], mode: ['external', 'internal', 'barcode']})) if (!values.includes(key === 'dpi' ? Number(config[key]) : config[key])) errors[key] = [`Revisa ${initial.schema.labels[key]} y selecciona una opción de la lista.`];
        if (!Number.isInteger(config.copies) || config.copies < 1 || config.copies > 500) errors.copies = ['Copias por presentación: indica un entero entre 1 y 500.'];
        [...queue.values()].forEach((row, index) => { if (!Number.isInteger(row.copies) || row.copies < 1 || row.copies > 500) errors[`items.${index}.copies`] = [`${row.name} · ${row.presentation}: indica entre 1 y 500 copias enteras.`]; });
        if (!Object.keys(errors).length) {
            let [width, height] = config.paper === 'letter' ? [215.9, 279.4] : config.paper === 'a4' ? [210, 297] : [config.paper_width, config.paper_height];
            if (config.orientation === 'landscape') [width, height] = [height, width];
            if (width - config.margin_left - config.margin_right < config.label_width) for (const key of ['label_width', 'margin_left', 'margin_right']) errors[key] = ['Combinación incompatible: la etiqueta no cabe en el ancho del papel con estos márgenes. Revisa las medidas, el papel o la orientación.'];
            if (height - config.margin_top - config.margin_bottom < config.label_height) for (const key of ['label_height', 'margin_top', 'margin_bottom']) errors[key] = ['Combinación incompatible: la etiqueta no cabe en el alto del papel con estos márgenes. Revisa las medidas, el papel o la orientación.'];
        }
        return errors;
    }
    function syncQrPreset() {
        $('[data-qr-preset]').value = config.format === 'qr' && config.label_width === config.label_height && config.label_width === config.qr_size && [10,15,20,25,30].includes(config.qr_size) ? String(config.qr_size) : 'custom';
    }
    function writeFields() {
        syncQrPreset();
        for (const input of fields()) { if (input.type === 'checkbox') input.checked = Boolean(config[input.name]); else input.value = config[input.name]; }
        $('[data-copies]').value = config.copies;
        for (const element of root.querySelectorAll('[data-custom-paper]')) element.hidden = !['custom', 'roll'].includes(config.paper);
    }
    const currentTemplate = () => templates.find(template => `user:${template.id}` === templateSelect.value);
    const selectedTemplate = () => currentTemplate() || initial.presets.find(template => `preset:${template.id}` === templateSelect.value);
    function templateState() {
        const baseline = {...initial.defaults, ...selectedTemplate()?.configuration};
        const dirty = Object.keys(baseline).some(key => baseline[key] !== config[key]);
        $('[data-template-state]').textContent = dirty ? 'Configuración personalizada. Los cambios no modifican la plantilla guardada.' : 'Se están usando los valores guardados de esta plantilla.';
    }
    function changed() {
        version++; readyVersion = -1; plan = null; page = 0;
        clearTimeout(timer); previewController?.abort(); paper.removeAttribute('aria-busy'); showError('');
        $('[data-issues]').replaceChildren();
        const errors = localErrors(); setErrors(errors); templateState(); pages();
        status.textContent = Object.keys(errors).length ? 'Hay campos por corregir; la vista previa anterior se conserva como referencia.' : queue.size ? 'Actualizando la vista previa…' : 'Selecciona presentaciones válidas para comenzar.';
        previewState(lastValid ? 'Última vista válida. La configuración o selección actual todavía no está verificada.' : 'Vista previa pendiente de una configuración y selección válidas.');
        outputState(Object.keys(errors).length ? 'Impresión y PDF no disponibles: corrige los campos de configuración o las copias señaladas.' : queue.size ? 'Impresión y PDF no disponibles mientras se actualiza la vista previa.' : 'Selección vacía: agrega al menos una presentación válida.');
        if (!Object.keys(errors).length) timer = setTimeout(preview, 250);
    }
    function renderQueue() {
        for (const check of root.querySelectorAll('[data-selection-key]')) check.checked = queue.has(check.dataset.selectionKey);
        const host = $('[data-queue]'); host.replaceChildren(); $('[data-queue-count]').textContent = String(queue.size);
        if (!queue.size) host.append(node('p', 'No hay presentaciones seleccionadas.'));
        [...queue.values()].forEach((row, index) => {
            const box = node('article', undefined, 'lp-queue-row');
            box.append(node('strong', row.name), node('span', row.presentation), node('code', ` · ${row.code || 'Sin código o referencia'}`));
            if (row.identifier_format && row.identifier_format !== config.format) box.append(node('small', 'Validando el identificador con el formato seleccionado en la vista previa.'));
            else if (!selectable(row)) box.append(node('p', `Selección por revisar: ${unavailable(row)}`, 'lp-alert'));
            else box.append(node('small', 'Identificador existente; las medidas se validan en la vista previa.'));
            const controls = node('div', undefined, 'lp-row'), label = node('label', 'Copias'), input = node('input');
            input.type = 'number'; input.min = '1'; input.max = '500'; input.step = '1'; input.value = row.copies; input.dataset.queueKey = row.key;
            input.setAttribute('aria-label', `Copias de ${row.name} · ${row.presentation}`);
            const message = node('p', '', 'lp-field-error'); message.id = `lp-copy-error-${index}`; input.setAttribute('aria-describedby', message.id);
            input.oninput = () => { row.copies = input.value === '' ? '' : Number(input.value); changed(); };
            label.append(input, message);
            const remove = node('button', 'Quitar', 'lp-remove'); remove.type = 'button'; remove.setAttribute('aria-label', `Quitar ${row.name} · ${row.presentation}`);
            remove.onclick = () => { queue.delete(row.key); renderQueue(); changed(); };
            controls.append(label, remove); box.append(controls); host.append(box);
        });
    }
    function add(rows) {
        const allowed = rows.filter(selectable);
        for (const row of allowed) if (!queue.has(row.key)) queue.set(row.key, {...row, copies: config.copies});
        renderQueue(); changed();
        if (allowed.length !== rows.length) showError('Algunas presentaciones no se agregaron porque requieren corregir su identificador. Consulta el motivo junto a cada una.');
    }
    function displayValid(data) {
        lastValid = data; paper.innerHTML = data.svg;
        const layout = data.layout, summary = $('[data-summary]'); summary.replaceChildren();
        for (const text of [`${{code39: 'Code 39', code128: 'Code 128', qr: 'QR', both: 'Code 128 y QR'}[data.configuration.format]} · ${data.configuration.dpi} DPI`, {external: 'Identificación exterior', internal: 'Identificación interior', barcode: 'Solo código'}[data.configuration.mode], `${layout.total_labels} etiquetas`, `${layout.labels_per_page} por página`, `${layout.pages} páginas`, `${layout.columns} columnas × ${layout.rows} filas`, `${data.configuration.label_width} × ${data.configuration.label_height} mm por etiqueta`, `${layout.paper_width} × ${layout.paper_height} mm de papel`, `Guía exterior: ${Number(layout.guide_height).toFixed(2)} mm`]) summary.append(node('span', text));
        $('[data-legend]').textContent = {external: 'La identificación queda sobre el rectángulo de corte.', internal: 'La identificación queda dentro del rectángulo de corte.', barcode: 'Se muestra el código y su valor legible si está activado.'}[data.configuration.mode] + ' Escala de pantalla adaptable; impresión a tamaño real (100%).';
        $('[data-page-label]').textContent = `Página ${page + 1} de ${layout.pages}`;
    }
    function pages() {
        $('[data-page-prev]').disabled = !plan || page === 0;
        $('[data-page-next]').disabled = !plan || page + 1 >= plan.layout.pages;
    }
    async function preview() {
        const mine = version; previewController?.abort(); const controller = new AbortController(); previewController = controller;
        if (!queue.size) {
            plan = null; lastValid = null; paper.replaceChildren(node('p', 'Selecciona una presentación válida para ver las etiquetas.'));
            $('[data-summary]').replaceChildren(); $('[data-page-label]').textContent = 'Página 0 de 0'; pages(); previewState('Sin selección para la vista previa.'); outputState('Selección vacía: agrega al menos una presentación válida.'); return;
        }
        paper.setAttribute('aria-busy', 'true'); status.textContent = 'Validando medidas, identificadores y distribución…';
        try {
            const data = await request('/preview', 'POST', payload(), controller.signal);
            if (mine !== version) return;
            const errors = {}, selection = [];
            $('[data-issues]').replaceChildren();
            for (const issue of data.issues) {
                if (issue.severity === 'error' && issue.category === 'configuration') for (const key of issue.fields) (errors[key] ||= []).push(`${issue.name}: ${issue.message}`);
                else {
                    const message = node('p', `${issue.category === 'configuration' ? 'Configuración' : 'Selección'} · ${issue.name}: ${issue.message}`, 'lp-alert'); message.dataset.severity = issue.severity; $('[data-issues]').append(message);
                    if (issue.severity === 'error') selection.push(issue);
                }
            }
            setErrors(errors);
            if (data.printable) {
                plan = data; readyVersion = mine; page = data.page; displayValid(data); remember();
                previewState('Vista previa actualizada: corresponde a la configuración y selección actuales.'); outputState(); status.textContent = 'Lista para imprimir a tamaño real (100%).';
            } else {
                plan = null; readyVersion = -1;
                previewState(lastValid ? 'Última vista válida. No representa los cambios pendientes; corrige los errores antes de imprimir.' : 'Sin vista previa válida: corrige la configuración o selección.');
                outputState(selection.length ? 'Selección inválida: retira o corrige las presentaciones indicadas. Imprimir y descargar PDF permanecen bloqueados.' : 'Configuración incompatible con las etiquetas seleccionadas: revisa los campos señalados. Imprimir y descargar PDF permanecen bloqueados.');
                status.textContent = 'Hay errores pendientes de revisión.';
            }
            pages();
        } catch (error) {
            if (error.name === 'AbortError' || mine !== version) return;
            plan = null; readyVersion = -1; setErrors(error.errors || {});
            if (!Object.keys(error.errors || {}).length) showError(error.message);
            previewState(lastValid ? 'Última vista válida. La configuración o selección actual no se pudo validar.' : 'Sin vista previa válida. Corrige los datos señalados.');
            outputState(Object.keys(error.errors || {}).some(key => key in initial.defaults) ? 'Configuración inválida: corrige los campos señalados. Imprimir y descargar PDF están bloqueados.' : 'Selección sin validar: revisa las presentaciones, cantidades o el mensaje de la solicitud. Ambas salidas están bloqueadas.'); pages();
        } finally { if (mine === version) paper.removeAttribute('aria-busy'); }
    }
    async function search() {
        searchController?.abort(); const controller = new AbortController(); searchController = controller;
        const host = $('[data-search-results]'); host.setAttribute('aria-busy', 'true');
        try {
            const data = await request(`/search?q=${encodeURIComponent(searchTerm)}&page=${searchPage}&format=${encodeURIComponent(config.format)}`, 'GET', undefined, controller.signal);
            if (controller !== searchController) return;
            host.replaceChildren(); searchPage = data.page; searchPages = data.pages;
            for (const product of data.products) {
                const card = node('article', undefined, 'lp-result'); card.append(node('strong', product.name));
                const all = node('button', 'Agregar presentaciones válidas'); all.type = 'button'; all.disabled = !product.presentations.some(selectable); all.onclick = () => add(product.presentations.filter(selectable)); card.append(all);
                product.presentations.forEach((row, index) => {
                    const label = node('label'), check = node('input'), reason = node('p', selectable(row) ? 'Identificador existente compatible con el formato seleccionado.' : `No disponible: ${unavailable(row)}`, selectable(row) ? 'lp-selection-valid' : 'lp-selection-error');
                    reason.id = `lp-selection-${product.id}-${index}`; check.type = 'checkbox'; check.dataset.selectionKey = row.key; check.checked = queue.has(row.key); check.disabled = !selectable(row);
                    check.setAttribute('aria-label', `Seleccionar ${product.name} · ${row.presentation}`); check.setAttribute('aria-describedby', reason.id);
                    check.onchange = () => { if (check.checked) add([row]); else { queue.delete(row.key); renderQueue(); changed(); } };
                    label.append(check, node('span', row.presentation)); card.append(label, node('code', row.code || 'Sin código o referencia'), reason);
                }); host.append(card);
            }
            if (!data.products.length) host.append(node('p', 'No hay productos para esta búsqueda.'));
            $('[data-search-page]').textContent = `Página ${searchPage} de ${searchPages} · ${data.total} productos`;
            $('[data-search-prev]').disabled = searchPage <= 1; $('[data-search-next]').disabled = searchPage >= searchPages;
        } catch (error) { if (error.name !== 'AbortError') showError(error.message); }
        finally { if (controller === searchController) host.removeAttribute('aria-busy'); }
    }

    function renderTemplates(selected = templateSelect.value) {
        templateSelect.replaceChildren();
        for (const [label, rows, prefix] of [['Plantillas iniciales', initial.presets, 'preset'], ['Mis plantillas', templates, 'user']]) {
            const group = node('optgroup'); group.label = label;
            for (const row of rows) { const option = node('option', row.name); option.value = `${prefix}:${row.id}`; group.append(option); } templateSelect.append(group);
        }
        templateSelect.value = selected || 'preset:compact'; if (!templateSelect.value) templateSelect.value = 'preset:compact';
        $('[data-template-delete]').disabled = !currentTemplate(); $('[data-template-update]').hidden = !currentTemplate(); templateState();
    }
    function openTemplate(mode) {
        if (Object.keys(fieldErrors).some(key => key in initial.defaults)) { showError('Corrige los campos de configuración antes de guardar una plantilla.'); return; }
        templateMode = mode;
        $('[data-template-name]').value = mode === 'update' ? currentTemplate().name : mode === 'copy' ? `${selectedTemplate()?.name || 'Mi diseño'} (copia)` : '';
        document.getElementById('lp-template-title').textContent = mode === 'update' ? `Actualizar «${currentTemplate().name}»` : 'Guardar una plantilla nueva';
        $('[data-overwrite-control]').hidden = mode !== 'update'; $('[data-overwrite-confirm]').checked = false; $('[data-overwrite-confirm]').required = mode === 'update';
        $('[data-template-name]').setAttribute('aria-invalid', 'false'); $('[data-template-error]').textContent = '';
        $('[data-template-dialog]').showModal(); $('[data-template-name]').focus();
    }
    $('[data-template-save]').onclick = () => openTemplate('create'); $('[data-template-copy]').onclick = () => openTemplate('copy'); $('[data-template-update]').onclick = () => openTemplate('update');
    $('[data-template-cancel]').onclick = () => $('[data-template-dialog]').close();
    $('[data-template-name]').oninput = () => { $('[data-template-error]').textContent = ''; $('[data-template-name]').setAttribute('aria-invalid', 'false'); };
    $('[data-template-form]').onsubmit = async event => {
        event.preventDefault(); if (saving) return;
        if (templateMode === 'update' && !$('[data-overwrite-confirm]').checked) { $('[data-template-error]').textContent = 'Confirma que quieres actualizar esta plantilla; también puedes guardarla como nueva.'; return; }
        saving = true; const button = event.submitter || $('[data-template-form] button[type=submit]'); button.disabled = true;
        try {
            const existing = templateMode === 'update' ? currentTemplate() : null;
            const data = await request('/templates' + (existing ? `/${existing.id}` : ''), existing ? 'PUT' : 'POST', {name: $('[data-template-name]').value.trim(), configuration: config, ...(existing ? {revision: existing.revision} : {})});
            templates = templates.filter(template => template.id !== data.template.id); templates.push(data.template); renderTemplates(`user:${data.template.id}`);
            $('[data-template-dialog]').close(); status.textContent = 'Plantilla personal guardada. Las demás plantillas conservan sus valores.';
        } catch (error) {
            if (error.errors?.name) $('[data-template-name]').setAttribute('aria-invalid', 'true');
            $('[data-template-error]').textContent = Object.values(error.errors || {}).flat().join(' ') || error.message;
            const configErrors = Object.fromEntries(Object.entries(error.errors || {}).filter(([key]) => key in initial.defaults)); if (Object.keys(configErrors).length) setErrors(configErrors);
        } finally { saving = false; button.disabled = false; }
    };
    templateSelect.onchange = () => { config = {...initial.defaults, ...selectedTemplate().configuration}; writeFields(); void search(); $('[data-template-update]').hidden = !currentTemplate(); $('[data-template-delete]').disabled = !currentTemplate(); changed(); };
    $('[data-template-restore]').onclick = () => { config = {...initial.defaults, ...selectedTemplate().configuration}; writeFields(); void search(); changed(); status.textContent = 'Valores de la plantilla restaurados en pantalla. No se modificó ninguna plantilla guardada.'; };
    $('[data-template-delete]').onclick = async () => {
        const current = currentTemplate(); if (!current || !confirm(`¿Eliminar la plantilla personal «${current.name}»?`)) return;
        try { await request(`/templates/${current.id}`, 'DELETE', {revision: current.revision}); templates = templates.filter(template => template.id !== current.id); renderTemplates('preset:custom'); status.textContent = 'Plantilla eliminada. La configuración actual sigue en pantalla.'; }
        catch (error) { showError(error.message); }
    };
    $('[data-qr-preset]').onchange = () => {
        const size = $('[data-qr-preset]').value;
        if (size === 'custom') { $('[data-advanced]').open = true; return; }
        templateSelect.value = `preset:qr-${size}`; templateSelect.onchange();
    };
    form.onsubmit = event => event.preventDefault();
    for (const input of fields()) input.addEventListener('input', () => { config[input.name] = input.type === 'checkbox' ? input.checked : (input.type === 'number' || input.name === 'dpi') ? (input.value === '' ? '' : Number(input.value)) : input.value; writeCustomVisibility(); syncQrPreset(); changed(); if (input.name === 'format') { renderQueue(); void search(); } });
    function writeCustomVisibility() { for (const element of root.querySelectorAll('[data-custom-paper]')) element.hidden = !['custom', 'roll'].includes(config.paper); }
    $('[data-copies]').addEventListener('input',()=>{config.copies=$('[data-copies]').value===''?'':Number($('[data-copies]').value);changed();});
    $('[data-overwrite-confirm]').onchange=()=>{$('[data-template-error]').textContent='';};
    $('[data-apply-copies]').onclick = () => { config.copies = $('[data-copies]').value === '' ? '' : Number($('[data-copies]').value); if (!Number.isInteger(config.copies) || config.copies < 1 || config.copies > 500) { changed(); return; } for (const row of queue.values()) row.copies = config.copies; renderQueue(); changed(); };
    $('[data-clear]').onclick = () => { queue.clear(); renderQueue(); changed(); };
    for (const [selector, delta] of [['[data-page-prev]', -1], ['[data-page-next]', 1]]) $(selector).onclick = () => { if (!plan) return; page += delta; readyVersion = -1; outputState('Actualizando la página de vista previa.'); void preview(); };
    $('[data-search-form]').onsubmit = event => { event.preventDefault(); searchTerm = $('[data-search]').value.trim(); searchPage = 1; void search(); };
    $('[data-search-prev]').onclick = () => { searchPage--; void search(); }; $('[data-search-next]').onclick = () => { searchPage++; void search(); };
    $('[data-preview-expand]').onclick = () => { syncFullPreview(); $('[data-preview-dialog]').showModal(); $('[data-preview-close]').focus(); };
    $('[data-preview-close]').onclick = () => $('[data-preview-dialog]').close();
    $('[data-preview-dialog]').addEventListener('close', () => $('[data-preview-expand]').focus());

    async function output(kind) {
        if (!plan?.printable || readyVersion !== version || outputPending) return;
        const currentVersion = version, fingerprint = plan.fingerprint;
        const popup = kind === 'print' ? window.open('', '_blank') : null;
        if (kind === 'print' && !popup) { showError('Permite abrir el documento en una pestaña nueva.'); return; }
        outputPending = true; outputState('Generando el documento con las medidas verificadas…');
        try {
            const response = await fetch(initial.base + '/' + kind, {method: 'POST', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': initial.csrf}, body: JSON.stringify({...payload(), expected_fingerprint: fingerprint})});
            if (!response.ok) throw await failure(response);
            if (kind === 'pdf') {
                const url = URL.createObjectURL(await response.blob()), link = node('a'); link.href = url; link.download = 'etiquetas.pdf'; link.click(); setTimeout(() => URL.revokeObjectURL(url), 60000);
            } else {
                const html = await response.text(); popup.addEventListener('load', () => popup.document.fonts.ready.then(() => { popup.focus(); popup.print(); }), {once: true}); popup.document.open(); popup.document.write(html); popup.document.close();
            }
            status.textContent = 'Documento generado. Imprime a tamaño real (100%), sin ajustar al papel.';
        } catch (error) {
            popup?.close(); showError(error.message);
            if (currentVersion === version) { plan = null; readyVersion = -1; setErrors(error.errors || {}); previewState('Última vista válida. La salida no pudo validarse; actualiza la configuración o selección.'); }
        } finally { outputPending = false; outputState(); }
    }
    $('[data-print]').onclick = () => void output('print'); $('[data-pdf]').onclick = () => void output('pdf');
    window.addEventListener('beforeunload', event => { if (saving) { event.preventDefault(); event.returnValue = ''; } });
    paper.replaceChildren(node('p','Validando la selección y las medidas actuales…'));
    writeFields(); renderTemplates();
    for (const row of initial.rows) queue.set(row.key, {...row, copies: config.copies});
    renderQueue(); changed(); void search();
}
