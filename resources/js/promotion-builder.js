const fields = {
    completed_eligible_purchases: ['Compras elegibles', 'number'],
    completed_eligible_online_purchases: ['Compras elegibles en línea', 'number'],
    account_status: ['Tipo de cuenta', 'account'],
    customer_type: ['Tipo de cliente', 'number'],
    relationship_date: ['Inicio de la relación comercial', 'date'],
    registration_date: ['Fecha de registro', 'date'],
    last_eligible_purchase: ['Última compra elegible', 'date'],
    promotion_redemptions: ['Beneficios utilizados', 'number'],
    customer_id: ['Cliente específico', 'number'],
    groups: ['Grupo de clientes', 'text'],
};
const operators = {eq:'Igual a', ne:'Distinto de', gt:'Mayor que', gte:'Mayor o igual', lt:'Menor que', lte:'Menor o igual', between:'Entre', contains:'Contiene', in:'En la lista', not_in:'Fuera de la lista'};
const periodFields = ['completed_eligible_purchases', 'completed_eligible_online_purchases', 'promotion_redemptions'];
let controlId = 0;
function element(tag, text) {
    const el = document.createElement(tag);
    if (text) el.textContent = text;
    return el;
}
function control(tag, label, value, choices) {
    const wrapper = element('label');
    wrapper.className = 'promo-field';
    wrapper.append(element('span', label));
    const input = element(tag);
    input.className = 'promo-input';
    input.id = 'promo-control-' + (++controlId);
    wrapper.htmlFor = input.id;
    input.setAttribute('aria-label', label);
    if (choices) for (const [v, t] of Object.entries(choices)) {
        const option = element('option', t);
        option.value = v;
        input.append(option);
    }
    input.value = value ?? '';
    wrapper.append(input);
    return [wrapper, input];
}
function help(wrapper, text) {
    const note = element('small', text);
    note.id = 'promo-help-' + (++controlId);
    wrapper.append(note);
    wrapper.querySelectorAll('input,select').forEach(input => input.setAttribute('aria-describedby', note.id));
}
function button(label, action, extra = '') {
    const b = element('button', label);
    b.type = 'button';
    b.className = 'pc-button ' + extra;
    b.addEventListener('click', action);
    return b;
}
for (const root of document.querySelectorAll('[data-rule-builder]')) {
    let tree = null;
    try { tree = JSON.parse(root.dataset.initial || 'null'); } catch {}
    const hidden = root.parentElement.querySelector('input[name="conditions"]');
    const nodeIds = new WeakMap();
    const nodeId = node => { if (!nodeIds.has(node)) nodeIds.set(node, 'node-' + (++controlId)); return nodeIds.get(node); };
    const update = () => { hidden.value = tree ? JSON.stringify(tree) : ''; root.querySelector('.promo-builder-error')?.remove(); };
    const leaf = () => ({field:'completed_eligible_online_purchases', operator:'eq', value:0});
    const valid = node => !!node && (!node.rules || (node.rules.length > 0 && node.rules.every(valid)));
    function draw(focusNode = null, selector = 'select,input,button') {
        root.replaceChildren();
        if (!tree) {
            const empty = element('div');
            empty.className = 'promo-rule-empty';
            empty.append(element('p', root.dataset.required ? 'Define las condiciones que deben cumplir los clientes de este segmento.' : 'Sin condiciones adicionales. Se aplicarán los demás requisitos de la promoción.'));
            empty.append(button('Agregar condiciones', () => { const first = leaf(); tree = {operator:'AND', rules:[first]}; draw(first); }));
            root.append(empty);
        } else root.append(group(tree, () => { tree = null; draw(); root.querySelector('button')?.focus(); }));
        update();
        if (focusNode) root.querySelector('[data-rule-id="' + nodeId(focusNode) + '"]')?.querySelector(selector)?.focus({preventScroll:true});
    }
    function group(node, remove, depth = 0) {
        const box = element('fieldset');
        box.className = 'promo-rule-group';
        box.dataset.ruleId = nodeId(node);
        box.append(element('legend', depth ? 'Subgrupo de condiciones' : 'Condiciones del segmento'));
        const header = element('div'); header.className = 'promo-rule-header';
        const [wrapper, input] = control('select', 'Los clientes deben cumplir', node.operator, {AND:'Todas las condiciones', OR:'Al menos una condición'});
        const description = element('p', node.operator === 'AND' ? 'Cada condición de este grupo debe cumplirse.' : 'Basta con que se cumpla una de las condiciones de este grupo.');
        input.addEventListener('change', () => { node.operator = input.value; description.textContent = node.operator === 'AND' ? 'Cada condición de este grupo debe cumplirse.' : 'Basta con que se cumpla una de las condiciones de este grupo.'; update(); });
        header.append(wrapper, description); box.append(header);
        const children = element('div'); children.className = 'promo-rule-children';
        for (const child of node.rules) {
            const del = () => { node.rules.splice(node.rules.indexOf(child), 1); draw(node); };
            children.append(child.rules ? group(child, del, depth + 1) : row(child, del));
        }
        if (!node.rules.length) { const message = element('p', 'Agrega al menos una condición a este grupo.'); message.className = 'promo-rule-empty-message'; children.append(message); }
        box.append(children);
        const actions = element('div'); actions.className = 'promo-rule-actions';
        actions.append(button('Agregar condición', () => { const next = leaf(); node.rules.push(next); draw(next); }), button('Agregar grupo', () => { const next = {operator:'OR', rules:[leaf()]}; node.rules.push(next); draw(next); }), button('Quitar grupo', remove, 'promo-rule-remove'));
        box.append(actions); return box;
    }
    function row(node, remove) {
        const box = element('div'); box.className = 'promo-rule-row'; box.dataset.ruleId = nodeId(node);
        const [fw, field] = control('select', 'Campo', node.field, Object.fromEntries(Object.entries(fields).map(([key, value]) => [key, value[0]])));
        const type = fields[node.field]?.[1] || 'number';
        const allowed = type === 'text' ? ['contains'] : type === 'account' ? ['eq','ne','in','not_in'] : Object.keys(operators).filter(key => key !== 'contains');
        const [ow, operator] = control('select', 'Comparación', node.operator, Object.fromEntries(allowed.map(key => [key, operators[key]])));
        field.addEventListener('change', () => {
            node.field = field.value;
            const next = fields[node.field][1];
            node.operator = next === 'text' ? 'contains' : 'eq';
            node.value = next === 'number' ? 0 : next === 'account' ? 'guest' : '';
            if (!periodFields.includes(node.field)) delete node.period_days;
            draw(node);
        });
        operator.addEventListener('change', () => {
            node.operator = operator.value;
            const single = Array.isArray(node.value) ? node.value[0] : node.value;
            node.value = operator.value === 'between' ? [single, single] : ['in','not_in'].includes(operator.value) ? [single] : single;
            draw(node, '.promo-value-control');
        });
        const valueWrapper = element('div'); valueWrapper.className = 'promo-field';
        valueWrapper.append(element('span', node.operator === 'between' ? 'Rango de valores' : ['in','not_in'].includes(node.operator) ? 'Valores permitidos' : 'Valor'));
        const value = (initial, label, onChange) => {
            const [wrapper, input] = control(type === 'account' ? 'select' : 'input', label, initial, type === 'account' ? {guest:'Invitado', registered:'Registrado'} : null);
            input.classList.add('promo-value-control');
            input.required = true;
            if (type !== 'account') {
                input.type = ['in','not_in'].includes(node.operator) ? 'text' : type === 'number' ? 'number' : type === 'date' ? 'date' : 'text';
                if (input.type === 'number') { input.min = '0'; input.step = '1'; input.inputMode = 'numeric'; }
            }
            input.addEventListener(type === 'account' ? 'change' : 'input', () => { onChange(input.value); update(); });
            return wrapper;
        };
        const cast = raw => type === 'number' ? (raw === '' ? null : Number(raw)) : raw.trim();
        if (node.operator === 'between') {
            const range = element('div'); range.className = 'promo-value-range';
            range.append(value(node.value[0], 'Desde', raw => node.value[0] = cast(raw)), value(node.value[1], 'Hasta', raw => node.value[1] = cast(raw))); valueWrapper.append(range);
        } else if (type === 'account' && ['in','not_in'].includes(node.operator)) {
            const [wrapper, input] = control('select', 'Tipos de cuenta', null, {guest:'Invitado', registered:'Registrado'});
            input.multiple = true; input.required = true; input.classList.add('promo-value-control');
            for (const option of input.options) option.selected = node.value.includes(option.value);
            input.addEventListener('change', () => { node.value = [...input.selectedOptions].map(option => option.value); update(); }); valueWrapper.append(wrapper);
        } else {
            const list = ['in','not_in'].includes(node.operator);
            const wrapper = value(Array.isArray(node.value) ? node.value.join(', ') : node.value, list ? 'Valores' : type === 'account' ? 'Tipo de cuenta' : type === 'date' ? 'Fecha' : type === 'number' ? 'Cantidad o referencia' : 'Nombre del grupo', raw => { node.value = list ? raw.split(',').map(cast) : cast(raw); });
            // The outer label is enough for a single value; keep the input's accessible name.
            wrapper.querySelector('span').remove(); valueWrapper.append(wrapper);
            if (list) help(valueWrapper, type === 'date' ? 'Separa las fechas con comas: 2026-12-01, 2026-12-15.' : 'Separa los valores con comas. Ejemplo: 1, 2, 3.');
            else if (node.field === 'customer_id' || node.field === 'customer_type') help(valueWrapper, 'Indica la referencia numérica registrada en el sistema.');
        }
        const [pw, period] = control('input', 'Período en días', node.period_days);
        period.type = 'number'; period.min = '1'; period.max = '36500'; period.inputMode = 'numeric'; period.placeholder = 'Todo el historial';
        const supportsPeriod = periodFields.includes(node.field); pw.hidden = !supportsPeriod; period.disabled = !supportsPeriod; box.dataset.period = String(supportsPeriod);
        if (supportsPeriod) help(pw, 'Opcional. Déjalo vacío para usar todo el historial.');
        period.addEventListener('input', () => { if (period.value) node.period_days = Number(period.value); else delete node.period_days; update(); });
        const removeButton = button('Quitar', remove, 'promo-rule-remove'); removeButton.setAttribute('aria-label', 'Quitar condición: ' + fields[node.field][0]);
        box.append(fw, ow, valueWrapper, pw, removeButton); return box;
    }
    root.closest('form')?.addEventListener('submit', event => {
        if ((root.dataset.required && !tree) || (tree && !valid(tree))) {
            event.preventDefault(); update(); const error = element('p', 'Agrega al menos una condición en cada grupo antes de guardar.'); error.className = 'promo-builder-error'; error.setAttribute('role','alert'); root.append(error); root.querySelector('button')?.focus();
        }
    });
    draw();
}
const money=n=>new Intl.NumberFormat('es-MX',{style:'currency',currency:'MXN'}).format(n/100);
for(const form of document.querySelectorAll('[data-promotion-simulator]'))form.addEventListener('submit',async e=>{e.preventDefault();const out=form.querySelector('[data-simulation-result]'),b=form.querySelector('button');b.disabled=true;out.textContent='Evaluando…';try{const response=await fetch(form.action,{method:'POST',body:new FormData(form),headers:{Accept:'application/json'},credentials:'same-origin'});const result=await response.json();if(!response.ok)throw Error(Object.values(result.errors||{}).flat().join(' ')||result.message||'No se pudo evaluar.');out.replaceChildren(element('p','Ahorro estimado: '+money(result.discount_cents)));function trace(node,target){const li=element('li',(node.passed?'Cumple: ':'No cumple: ')+node.label);li.dataset.passed=String(node.passed);if(node.children){const list=element('ul');node.children.forEach(n=>trace(n,list));li.append(list);}target.append(li);}for(const explanation of result.explanations){out.append(element('p',explanation.name+': '+explanation.reason));const ul=element('ul');trace(explanation.conditions,ul);out.append(ul);}for(const promotion of result.promotions)out.append(element('p',promotion.cost_cents===null?'Rentabilidad no calculable: falta el costo de adquisición. El descuento se calcula sobre el precio de venta.':'Margen estimado después del beneficio: '+money(promotion.eligible_subtotal_cents-promotion.discount_cents-promotion.cost_cents)));}catch(error){out.textContent=error.message;}finally{b.disabled=false;}});

const fieldErrors=JSON.parse(document.getElementById('promotion-field-errors')?.textContent||'{}');
for(const [field,messages]of Object.entries(fieldErrors)){
 const name=field.split('.').reduce((s,p,i)=>i?s+'['+p+']':p,'');
 const alias={'configuration.discount_value':'discount_display','configuration.minimum_subtotal_cents':'minimum_display','configuration.maximum_discount_cents':'maximum_display','configuration.minimum_margin_bps':'margin_display'};
 const input=document.getElementsByName(alias[field]||name)[0]||document.getElementsByName(name+'[]')[0];if(!input)continue;
 const error=element('p',messages.join(' '));error.id='promotion-error-'+field.replaceAll('.','-');error.setAttribute('role','alert');input.setAttribute('aria-invalid','true');input.setAttribute('aria-describedby',error.id);input.parentElement.append(error);
 input.addEventListener('input',()=>{input.removeAttribute('aria-invalid');input.removeAttribute('aria-describedby');error.remove();},{once:true});
}

import('./promotion-workspace.js');
