const cents = (text, signed = false) => {
    const value = String(text ?? '').trim();
    if (!(signed ? /^-?\d{1,10}(\.\d{1,2})?$/ : /^\d{1,10}(\.\d{1,2})?$/).test(value)) return null;
    const [whole, fraction = ''] = value.replace('-', '').split('.');
    const result = BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
    return value.startsWith('-') ? -result : result;
};
const decimal = value => `${value < 0n ? '-' : ''}${(value < 0n ? -value : value) / 100n}.${String((value < 0n ? -value : value) % 100n).padStart(2, '0')}`;
const money = value => value === null ? 'Por determinar' : '$' + decimal(value).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + ' MXN';
const text = (tag, value) => { const node = document.createElement(tag); node.textContent = value; return node; };
function initializeTechnicianPayments() {
    document.querySelectorAll('[data-technician-workspace]').forEach(root => {
        if (root.dataset.initialized) return;
        root.dataset.initialized = 'true';
        const period = root.querySelector('[data-period]');
        period?.addEventListener('change', () => {
            const custom = period.value === 'custom', fields = root.querySelector('[data-custom-dates]');
            fields.hidden = !custom; fields.querySelectorAll('input').forEach(i => { i.disabled = !custom; });
        });
        const editDialog = root.querySelector('[data-agreement-dialog]');
        root.querySelectorAll('[data-edit-agreement]').forEach(button => button.addEventListener('click', () => {
            const a = JSON.parse(button.dataset.editAgreement), form = editDialog.querySelector('form');
            form.action = `${form.dataset.configureRoot}/${a.employee_id}/${a.event_id}`;
            form.elements.version.value = a.version;
            for (const key of ['base','bonus','allowance','adjustment','cancellation']) form.elements[key].value = a[key + '_cents'] === null ? '' : decimal(BigInt(a[key + '_cents']));
            form.elements.notes.value = a.notes ?? '';
            editDialog.querySelector('[data-agreement-event]').textContent = `Evento #${a.event_id} · ${a.employee_name}. Los pagos existentes se conservan.`;
            editDialog.showModal();
        }));
        root.querySelector('[data-close-agreement]')?.addEventListener('click', () => editDialog.close());
        const choices = [...root.querySelectorAll('[data-event-choice]')], toolbar = root.querySelector('[data-event-toolbar]');
        choices.forEach(input => input.addEventListener('change', () => {
            const selected = choices.filter(i => i.checked); toolbar.hidden = !selected.length;
            toolbar.querySelector('[data-event-count]').textContent = `${selected.length} asignaciones seleccionadas`;
        }));
        root.querySelectorAll('[data-selected-action]').forEach(button => button.addEventListener('click', () => {
            if (button.dataset.selectedAction === 'clear') { choices.forEach(i => { i.checked = false; }); toolbar.hidden = true; return; }
            const selected = choices.filter(i => i.checked).map(i => i.value.split(':'));
            if (new Set(selected.map(i => i[1])).size !== 1) { toolbar.querySelector('[data-selection-error]').textContent = 'Selecciona asignaciones de un mismo técnico.'; return; }
            const url = new URL(location.href); url.searchParams.set('view', button.dataset.selectedAction); url.searchParams.set('employee_id', selected[0][1]); url.searchParams.set('picks', selected.map(i => i[0]).join(',')); url.searchParams.delete('page'); url.searchParams.delete('status'); location.href = url.href;
        }));
        const confirmDialog = root.querySelector('[data-financial-confirm]');
        root.querySelectorAll('[data-financial-form]').forEach(form => {
            const rows = [...form.querySelectorAll('[data-operation-row]')];
            const chosen = () => rows.filter(row => row.querySelector('[data-operation-choice]').checked && !row.querySelector('[data-operation-choice]').disabled);
            const update = () => {
                const selected = chosen(), review = form.querySelector('[data-review-status]')?.value;
                let total = 0n, invalid = false;
                rows.forEach(row => {
                    const active = selected.includes(row), amount = row.querySelector('[data-row-amount]'), paid = row.querySelector('[data-row-paid]');
                    row.querySelectorAll('[data-row-field]').forEach(i => i.disabled = !active);
                    if (['no_agreement','not_applicable'].includes(review)) { amount.disabled = true; if (paid) paid.disabled = true; }
                    if (review === 'pending' && paid) paid.disabled = true;
                    if (!active) { amount.setCustomValidity(''); return; }
                    const value = amount.disabled || amount.value === '' ? null : cents(amount.value);
                    const needsAmount = form.dataset.operation !== 'reconcile' || ['pending','partial_history'].includes(review);
                    const bad = !amount.disabled && (value === null && (needsAmount || amount.value !== '') || value !== null && (form.dataset.operation === 'payment' && (value <= 0n || value > BigInt(row.dataset.balance))));
                    amount.setCustomValidity(bad ? 'Revisa el importe. Usa hasta dos decimales y no superes el saldo disponible.' : '');
                    amount.classList.toggle('tw-invalid', bad); amount.setAttribute('aria-invalid', String(bad)); invalid ||= bad;
                    if (value !== null) total += value;
                    if (paid && !paid.disabled) {
                        const paidValue = paid.value === '' ? null : cents(paid.value);
                        const paidInvalid = paid.value !== '' && paidValue === null || review === 'partial_history' && (paidValue === null || value === null || paidValue <= 0n || paidValue >= value) || review === 'paid_history' && paidValue !== null && value !== null && paidValue !== value;
                        paid.setCustomValidity(paidInvalid ? 'Indica un importe histórico compatible con el total acordado.' : ''); paid.classList.toggle('tw-invalid', paidInvalid); invalid ||= paidInvalid;
                    }
                });
                const date = form.querySelector('[data-history-date]'); if (date) date.disabled = !['paid_history','partial_history'].includes(review) || !!form.querySelector('[data-date-unknown]')?.checked;
                const output = form.querySelector('[data-operation-total]');
                if (output) output.textContent = `${selected.length} evento(s) · ${form.dataset.operation === 'payment' ? 'A pagar' : 'Remuneraciones conocidas'}: ${money(total)}${invalid ? ' · Revisa los importes.' : ''}`;
                const submit = form.querySelector('[data-operation-submit]'); if (submit) submit.disabled = !selected.length || invalid;
            };
            form.addEventListener('input', update); form.addEventListener('change', update);
            form.querySelector('[data-check-all]')?.addEventListener('click', () => { rows.forEach(r => { const c = r.querySelector('[data-operation-choice]'); if (!c.disabled) c.checked = true; }); update(); });
            form.querySelector('[data-uncheck-all]')?.addEventListener('click', () => { rows.forEach(r => r.querySelector('[data-operation-choice]').checked = false); update(); });
            form.querySelector('[data-apply-base]')?.addEventListener('click', () => {
                const base = form.querySelector('[data-common-base]').value;
                if (cents(base) === null) { form.querySelector('[data-operation-feedback]').textContent = 'Escribe un importe válido antes de aplicarlo.'; return; }
                chosen().forEach(r => r.querySelector('[data-row-amount]').value = base); update();
            });
            form.querySelector('[data-distribute]')?.addEventListener('click', () => {
                let remaining = cents(form.querySelector('[data-batch-amount]').value);
                const selected = chosen().sort((a,b) => a.dataset.date.localeCompare(b.dataset.date) || Number(a.dataset.folio)-Number(b.dataset.folio));
                const limit = selected.reduce((n,r) => n+BigInt(r.dataset.balance),0n);
                const feedback = form.querySelector('[data-operation-feedback]');
                if (remaining === null || remaining <= 0n || remaining > limit) { feedback.textContent = 'El pago parcial debe ser mayor que cero y no superar los saldos seleccionados.'; return; }
                selected.forEach(r => { const balance = BigInt(r.dataset.balance), amount = remaining < balance ? remaining : balance; r.querySelector('[data-row-amount]').value = decimal(amount); r.querySelector('[data-operation-choice]').checked = amount > 0n; remaining -= amount; });
                feedback.textContent = 'Distribución actualizada. Puedes ajustar cada importe antes de confirmar.'; update();
            });
            form.addEventListener('submit', event => {
                if (form.dataset.confirmed === 'true') return;
                event.preventDefault(); update();
                if (!form.reportValidity()) return;
                const preview = confirmDialog.querySelector('[data-confirm-preview]'); preview.replaceChildren();
                if (rows.length) {
                    const table = document.createElement('table'); table.className = 'tw-table'; const head = document.createElement('tr'); ['Evento','Antes','Después / pago','Pago histórico'].forEach(v => head.append(text('th',v))); table.append(head);
                    chosen().forEach(row => {
                        const tr = document.createElement('tr'), a = row.querySelector('[data-row-amount]'), p = row.querySelector('[data-row-paid]');
                        for (const value of [`#${row.dataset.folio} · ${row.dataset.name}`, row.dataset.old === '' ? 'Por determinar' : money(BigInt(row.dataset.old)), a.disabled || a.value === '' ? 'Por determinar' : money(cents(a.value)), p && !p.disabled && p.value !== '' ? money(cents(p.value)) : '—']) tr.append(text('td',value));
                        table.append(tr);
                    }); preview.append(table);
                    preview.append(text('p',form.querySelector('[data-operation-total]').textContent));
                } else {
                    if (form.dataset.operation === 'rate' && !form.elements.base.value) preview.append(text('p','Quitar la tarifa sugerida. No cambiarán los acuerdos existentes.'));
                    const detail = new FormData(form); for (const key of ['base','bonus','allowance','adjustment','cancellation','reason']) if (detail.get(key)) preview.append(text('p',`${{base:'Remuneración',bonus:'Bonos',allowance:'Viáticos',adjustment:'Ajuste',cancellation:'Acuerdo por cancelación',reason:'Motivo'}[key]}: ${key === 'reason' ? detail.get(key) : money(cents(detail.get(key),true))}`));
                }
                const historical = form.dataset.operation === 'reconcile';
                confirmDialog.querySelector('[data-confirm-explanation]').textContent = historical ? `Resultado: ${form.querySelector('[data-review-status]').selectedOptions[0].textContent}. Fecha real del pago: ${form.elements.historical_paid_on.disabled || !form.elements.historical_paid_on.value ? 'desconocida / no aplica' : form.elements.historical_paid_on.value}. No se registrará una salida de dinero actual.` : form.dataset.operation === 'payment' ? 'Se registrará un solo pago con la distribución mostrada. Confirma únicamente dinero realmente entregado.' : form.dataset.operation === 'configure' ? 'Los importes quedarán acordados para estas asignaciones. Solo los eventos cuya realización esté confirmada generan un saldo pendiente. Los históricos sin realización confirmada todavía requieren conciliación. No se registra ningún pago.' : 'Los movimientos existentes se conservarán en el historial.';
                confirmDialog.showModal();
                const close = () => {
                    if (confirmDialog.returnValue !== 'confirm') return;
                    form.dataset.confirmed = 'true'; const button = form.querySelector('[data-operation-submit]'); if (button) { button.disabled = true; button.textContent = 'Guardando…'; }
                    // Native submit avoids a second confirmation; the server rechecks permissions, versions and balances.
                    HTMLFormElement.prototype.submit.call(form);
                };
                confirmDialog.addEventListener('close', close, {once:true});
            });
            if (form.hasAttribute('data-select-all')) rows.forEach(r => { const c = r.querySelector('[data-operation-choice]'); if (!c.disabled) c.checked = true; });
            update();
        });
    });
}
document.addEventListener('DOMContentLoaded', initializeTechnicianPayments);
document.addEventListener('livewire:navigated', initializeTechnicianPayments);
