const root = document.getElementById('product-csv');
if (root) {
    const base = root.dataset.base, form = document.getElementById('product-csv-form');
    const report = document.getElementById('product-csv-preview'), message = document.getElementById('product-csv-message');
    const confirm = document.getElementById('product-csv-confirm'), exportButton = document.getElementById('product-csv-export');
    const storageKey = `products.csv.pending.${root.dataset.user}`;
    const recovery = document.getElementById('product-csv-recover');
    let preview = null, busy = false, uncertain = false;
    const remember = id => { try { if(id)sessionStorage.setItem(storageKey,id);else sessionStorage.removeItem(storageKey); } catch { throw new Error('No se pudo guardar la referencia de recuperación en esta pestaña. Habilita el almacenamiento del navegador y vuelve a intentar.'); } };
    const el = (tag, text, cls = '') => { const n = document.createElement(tag); n.className = cls; if (text != null) n.textContent = text; return n; };
    const notify = (text, error = false) => { message.textContent = text; message.classList.remove('hidden'); message.setAttribute('role', error ? 'alert' : 'status'); };
    function controls() { form.querySelectorAll('input,select,button').forEach(n => n.disabled = busy || uncertain); confirm.disabled = busy || !preview?.valid; recovery.disabled=busy; recovery.classList.toggle('hidden',!uncertain); }
    async function api(path, options = {}) {
        const response = await fetch(`${base}${path}`, { credentials: 'same-origin', ...options, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.getElementById('product-csv-csrf').value, ...options.headers } });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) { const error = new Error([data.message || 'No fue posible completar la operación.', ...Object.values(data.errors || {}).flat()].join(' ')); error.status = response.status; error.code = data.code; throw error; }
        return data.data;
    }
    function result(data) {
        preview = null; uncertain = false; remember(null); confirm.classList.add('hidden');
        notify(`Importación confirmada: ${data.created} referencias creadas, ${data.updated} actualizadas. ${data.movement_ids.length} ajustes físicos registrados. No se duplicaron referencias.`);
        report.classList.add('hidden'); if(data.affected_events?.length)notify(message.textContent+' Eventos afectados: '+data.affected_events.map(e=>`#${e.event_id}: ${e.missing} faltantes`).join(' · ')); controls();
    }
    function render(data) {
        if (data.confirmed) { result(data.result); return; }
        preview = data; report.replaceChildren(); report.classList.remove('hidden');
        const s = data.summary;
        report.append(el('h2', `${s.variants} referencias · ${s.groups} grupos`, 'text-2xl font-bold'), el('p', `${s.creates} nuevas · ${s.updates} actualizaciones · ${s.stock_changes} conteos físicos · ${s.minimum_changes} mínimos`, 'text-lg'));
        for (const warning of s.warnings) report.append(el('p', warning, 'text-lg text-primary-200'));
        if (data.error_count) {
            const box = el('div', null, 'space-y-3'); box.setAttribute('role', 'alert'); box.append(el('h3', data.repair_required ? 'Consolidación pendiente del catálogo' : `${data.error_count} errores: el archivo no se importará`, 'text-xl font-bold text-warning'));
            for (const error of data.errors) box.append(el('p', `Fila ${error.row}: ${error.message}`)); report.append(box);
        }
        report.append(el('p', 'Se muestran hasta 50 referencias. La confirmación aplica todas las filas válidas del archivo en una sola transacción.', 'text-primary-200'));
        const wrap = el('div', null, 'overflow-x-auto'), table = el('table', null, 'responsive-stack-table responsive-stack-table-dark w-full text-left text-lg');
        const labels = ['Fila', 'REF', 'Producto / variante', 'Acción', 'Precio', 'Inventario', 'Saldo del archivo'];
        const head = el('thead'), tr = el('tr'); for (const label of labels) tr.append(el('th', label, 'p-3')); head.append(tr); table.append(head);
        const body = el('tbody');
        for (const row of data.rows) { const line = el('tr'); const values = [row.row, row.ref, row.name, row.action === 'create' ? 'Crear' : 'Actualizar', row.price ?? 'Conservar', row.tracks_inventory ? 'Y' : 'N', row.stock ?? 'Vacío: conservar']; values.forEach((v, i) => { const td = el('td', `${v}`, 'border-t border-primary-600 p-3'); td.dataset.label = labels[i]; line.append(td); }); body.append(line); }
        table.append(body); wrap.append(table); report.append(wrap);
        confirm.classList.toggle('hidden', !data.valid); controls();
    }
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (busy || uncertain) return;
        const file = form.elements.file.files[0]; if (!file) return;
        if (file.size > 5 * 1024 * 1024) { notify('El CSV debe pesar como máximo 5 MB.', true); return; }
        const body = new FormData(form); body.set('apply_stock', form.elements.apply_stock?.checked ? '1' : '0');
        busy = true; controls();
        try { const data = await api('/preview', { method: 'POST', body }); render(data); if (data.id) remember(data.id); else sessionStorage.removeItem(storageKey); notify(data.valid ? 'Revisa las referencias y confirma para aplicar los cambios.' : (data.repair_required ? 'El catálogo requiere una consolidación previa. Conserva el archivo; no necesitas corregir sus filas.' : 'Corrige los errores y vuelve a cargar el archivo.'), !data.valid); }
        catch (e) { notify(e.message, true); }
        finally { busy = false; controls(); }
    });
    form.addEventListener('change', () => { if (!busy && !uncertain) { preview = null; confirm.classList.add('hidden'); report.classList.add('hidden'); remember(null); } });
    confirm.addEventListener('click', async () => {
        if (busy || !preview?.valid) return;
        busy = true; uncertain = true; controls();
        try { remember(preview.id); result(await api(`/imports/${preview.id}/confirm`, { method: 'POST' })); }
        catch (e) { if (e.status === 422 || e.code === 'CSV_PREVIEW_STALE') { uncertain = false; preview = null; confirm.classList.add('hidden'); remember(null); } notify(e.message + (uncertain ? ' Usa Confirmar nuevamente para recuperar la misma importación; no vuelvas a cargar el archivo.' : ' Genera otra vista previa.'), true); }
        finally { busy = false; controls(); }
    });
    exportButton.addEventListener('click', async () => {
        if (busy || uncertain) return; busy = true; controls();
        try {
            const params = new URLSearchParams(); if (form.elements.location_id.value) params.set('location_id', form.elements.location_id.value);
            const response = await fetch(`${base}/export?${params}`, { credentials: 'same-origin', headers: { Accept: 'text/csv' } });
            if (!response.ok) { const data = await response.json(); throw new Error(data.message || 'No se pudo exportar el catálogo.'); }
            const url = URL.createObjectURL(await response.blob()), a = el('a'); a.href = url; a.download = 'export_items.csv'; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); notify('Catálogo exportado con las 21 columnas del formato solicitado.');
        } catch (e) { notify(e.message, true); } finally { busy = false; controls(); }
    });
    window.addEventListener('beforeunload', event => { if (uncertain) { event.preventDefault(); event.returnValue = ''; } });
    async function recover() {
        let id;try{id=sessionStorage.getItem(storageKey);}catch{notify('No se pudo consultar la recuperación local.',true);return;}if(!id||busy)return;
        busy=true;uncertain=true;controls();
        try{const data=await api(`/imports/${encodeURIComponent(id)}`);if(!data.confirmed&&!data.valid){uncertain=false;remember(null);notify('La vista previa caducó. Carga nuevamente el archivo.',true);}else if(!data.confirmed){uncertain=false;if(data.options){form.elements.product_role_id.value=data.options.product_role_id;form.elements.location_id.value=data.options.location_id??'';if(form.elements.apply_stock)form.elements.apply_stock.checked=data.options.apply_stock;}}render(data);}
        catch(e){notify(e.message+' Conservamos la referencia para recuperar esta misma importación.',true);}
        finally{busy=false;controls();}
    }
    recovery.addEventListener('click',recover);recover();
}
