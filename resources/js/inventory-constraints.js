const operatorLabels = {
    '=': 'Es igual a', '!=': 'Es diferente de', '>': 'Es mayor que', '>=': 'Es al menos',
    '<': 'Es menor que', '<=': 'Es como máximo', between: 'Está entre',
    in: 'Es uno de estos valores', not_in: 'No es ninguno de estos valores', contains: 'Incluye',
};

export function ruleAttributes(catalogs = {}) {
    const attributes = new Map([
        ['shots', { code: 'shots', name: 'Disparos', data_type: 'number' }],
        ['caliber', { code: 'caliber', name: 'Calibre (pulgadas)', data_type: 'number' }],
        ['angle', { code: 'angle', name: 'Ángulo (grados)', data_type: 'number' }],
        ['duration', { code: 'duration', name: 'Duración', data_type: 'number' }],
        ['shape', { code: 'shape', name: 'Forma', data_type: 'string' }],
        ['reference_value', { code: 'reference_value', name: 'Valor de referencia', data_type: 'number' }],
    ]);
    for (const definition of catalogs.attribute_definitions || []) attributes.set(definition.code, definition);
    attributes.set('colors', { code: 'colors', name: 'Color', data_type: 'catalog', options: catalogs.colors || [] });
    attributes.set('effects', { code: 'effects', name: 'Efecto', data_type: 'catalog', options: catalogs.effects || [] });
    return [...attributes.values()];
}

export function ruleScalar(value, definition) {
    if (value === '' || value == null || typeof value === 'string' && !value.trim()) throw new Error(`Escribe un valor para ${definition.name}.`);
    if (definition.data_type === 'number' || definition.data_type === 'catalog') {
        const number = Number(value);
        if (!Number.isFinite(number)) throw new Error(`El valor de ${definition.name} debe ser un número.`);
        return number;
    }
    if (definition.data_type === 'boolean') {
        if (![true, false, 'true', 'false'].includes(value)) throw new Error(`Selecciona Sí o No para ${definition.name}.`);
        return value === true || value === 'true';
    }
    return String(value).trim();
}

export function filtersToConstraints(filters = {}) {
    return Object.entries(filters).map(([attribute_code, filter]) => filter && typeof filter === 'object' && !Array.isArray(filter) && 'operator' in filter
        ? { attribute_code, ...filter, is_hard_constraint: true }
        : { attribute_code, operator: '=', value: filter, is_hard_constraint: true });
}

export function constraintsToFilters(constraints) {
    const filters = {};
    for (const constraint of constraints) {
        if (Object.hasOwn(filters, constraint.attribute_code)) throw new Error('En los filtros usa una sola condición por característica. Para un rango elige “Está entre”.');
        filters[constraint.attribute_code] = { operator: constraint.operator, value: constraint.value };
    }
    return filters;
}

export function describeConstraints(constraints, catalogs = {}) {
    const definitions = ruleAttributes(catalogs);
    return (constraints || []).map(constraint => {
        const definition = definitions.find(item => item.code === constraint.attribute_code);
        const label = value => definition?.data_type === 'catalog'
            ? definition.options.find(option => Number(option.id) === Number(value))?.name || `Opción ${value}`
            : typeof value === 'boolean' ? value ? 'Sí' : 'No' : value != null && typeof value === 'object' ? 'valor estructurado' : String(value);
        const value = Array.isArray(constraint.value) ? constraint.value.map(label).join(constraint.operator === 'between' ? ' y ' : ', ') : label(constraint.value);
        return `${definition?.name || constraint.attribute_code} ${operatorLabels[constraint.operator]?.toLocaleLowerCase('es') || constraint.operator} ${value}${constraint.is_hard_constraint === false ? ' (preferencia)' : ''}`;
    }).join(' · ') || 'Sin condiciones adicionales';
}

const inputClass = 'w-full rounded-xl border border-primary-600/50 bg-primary-700/70 px-4 py-3 text-sm text-on-primary outline-none focus:border-secondary focus:ring-1 focus:ring-secondary/30';
const make = (tag, text, className = '') => {
    const node = document.createElement(tag); node.className = className;
    if (text != null) node.textContent = text;
    return node;
};
const action = (text, callback) => {
    const button = make('button', text, 'rounded-lg border border-primary-600/50 px-4 py-2 text-sm text-primary-200 hover:text-secondary');
    button.type = 'button'; button.addEventListener('click', callback); return button;
};
function control(label, input) {
    const wrapper = make('label', null, 'block space-y-2 text-sm text-primary-200'); wrapper.append(make('span', label), input); return wrapper;
}
function select(entries, current) {
    const input = make('select', null, inputClass);
    for (const [value, label] of entries) { const option = make('option', label); option.value = value; input.append(option); }
    if (current != null) input.value = String(current);
    input.required = true;
    return input;
}
function scalarInput(definition, current) {
    if (definition.data_type === 'json') definition = { ...definition, data_type: typeof current === 'number' ? 'number' : typeof current === 'boolean' ? 'boolean' : 'string' };
    const typed = input => { input.ruleDefinition = definition; return input; };
    if (definition.data_type === 'catalog') {
        const entries = [['', 'Selecciona una opción'], ...definition.options.map(option => [option.id, option.name])];
        if (current != null && !entries.some(([id]) => String(id) === String(current))) entries.push([current, `Opción anterior #${current}`]);
        return typed(select(entries, current));
    }
    if (definition.data_type === 'boolean') return typed(select([['true', 'Sí'], ['false', 'No']], current ?? true));
    const input = make('input', null, inputClass); input.type = definition.data_type === 'number' ? 'number' : 'text';
    if (input.type === 'number') input.step = 'any';
    input.required = true;
    if (current != null) input.value = String(current);
    return typed(input);
}

export function constraintEditor({ catalogs = {}, value = [], preferences = true, label = 'Condiciones del perfil' } = {}) {
    const wrapper = make('div', null, 'space-y-4 sm:col-span-2');
    wrapper.append(make('h3', label, 'font-bold text-on-primary'), make('p', preferences
        ? 'Agrega una condición por característica. Las obligatorias deben cumplirse; las preferencias ayudan a recomendar productos.'
        : 'Solo se aplicará a los productos que cumplan todas estas condiciones. Sin condiciones, aplica a todos los productos seleccionados.', 'text-sm text-primary-200'));
    const group = make('div', null, 'space-y-3'); wrapper.append(group);
    const definitions = ruleAttributes(catalogs);
    const rows = [];
    function add(initial = {}) {
        const card = make('fieldset', null, 'space-y-3 rounded-xl border border-primary-600 p-4');
        card.append(make('legend', 'Condición', 'px-2 text-sm font-semibold text-primary-200'));
        const grid = make('div', null, 'grid gap-3 sm:grid-cols-2');
        const choices = [...definitions];
        if (initial.attribute_code && !choices.some(def => def.code === initial.attribute_code)) {
            const sample = Array.isArray(initial.value) ? initial.value[0] : initial.value;
            choices.push({ code: initial.attribute_code, name: initial.attribute_code, data_type: typeof sample === 'number' ? 'number' : typeof sample === 'boolean' ? 'boolean' : 'string' });
        }
        const attribute = select(choices.map(def => [def.code, def.name]), initial.attribute_code);
        const operator = select(Object.entries(operatorLabels), initial.operator || '=');
        grid.append(control('Característica', attribute), control('Condición', operator)); card.append(grid);
        const values = make('div', null, 'space-y-3'); card.append(values);
        let readValue;
        function renderValue(current) {
            values.replaceChildren();
            const definition = choices.find(def => def.code === attribute.value);
            // Keep uncommon structured constraints intact; never stringify them into a text input.
            if (current != null && typeof current === 'object' && (!Array.isArray(current) || current.some(item => item != null && typeof item === 'object'))) {
                values.append(make('p', 'Esta condición tiene un valor personalizado que se conservará. Para reemplazarlo, quita la condición y agrega una nueva.', 'text-sm text-primary-200'));
                readValue = () => current;
                return;
            }
            if (['between', 'in', 'not_in'].includes(operator.value) || operator.value === '=' && (Array.isArray(current) || definition.data_type === 'catalog')) {
                const inputs = [];
                const fixed = operator.value === 'between';
                const addValue = (entry, index) => {
                    const line = make('div', null, 'flex items-end gap-2');
                    const input = scalarInput(definition, entry); inputs.push({ input, line });
                    line.append(control(fixed ? index === 0 ? 'Desde' : 'Hasta' : 'Valor permitido', input));
                    if (!fixed) line.append(action('Quitar valor', () => { inputs.splice(inputs.findIndex(row => row.input === input), 1); line.remove(); }));
                    values.append(line);
                };
                (fixed ? [current?.[0], current?.[1]] : Array.isArray(current) && current.length ? current : [undefined]).forEach(addValue);
                if (!fixed) values.append(action('Agregar valor', () => addValue()));
                readValue = () => {
                    if (!inputs.length) throw new Error('Agrega al menos un valor a la condición.');
                    const entries = inputs.map(({ input }) => ruleScalar(input.value, input.ruleDefinition || definition));
                    if (fixed && entries[0] > entries[1]) throw new Error('El valor Desde debe ser menor o igual que Hasta.');
                    return entries;
                };
            } else {
                const input = scalarInput(definition, current); values.append(control('Valor', input));
                readValue = () => ruleScalar(input.value, input.ruleDefinition || definition);
            }
        }
        function updateOperators(currentOperator, currentValue) {
            const definition = choices.find(def => def.code === attribute.value);
            const available = definition.data_type === 'catalog' ? ['contains', '=']
                : definition.data_type === 'boolean' ? ['=', '!=']
                    : definition.data_type === 'number' ? ['=', '!=', '>', '>=', '<', '<=', 'between', 'in', 'not_in']
                        : ['=', '!=', 'contains', 'in', 'not_in'];
            if (currentOperator && !available.includes(currentOperator)) available.push(currentOperator);
            operator.replaceChildren();
            for (const code of available) { const option = make('option', operatorLabels[code] || code); option.value = code; operator.append(option); }
            operator.value = currentOperator || available[0]; renderValue(currentValue);
        }
        attribute.addEventListener('change', () => updateOperators());
        operator.addEventListener('change', () => renderValue());
        updateOperators(initial.operator, initial.value);
        const mode = select([['required', 'Obligatoria'], ['preferred', 'Preferencia']], initial.is_hard_constraint === false ? 'preferred' : 'required');
        const weight = scalarInput({ data_type: 'number' }, initial.weight ?? 5); weight.min = '0';
        const weightWrapper = control('Importancia de la preferencia', weight);
        const updateMode = () => { weightWrapper.hidden = mode.value !== 'preferred'; weight.disabled = weightWrapper.hidden; };
        mode.addEventListener('change', updateMode); updateMode();
        if (preferences) card.append(control('Cómo se aplica', mode), weightWrapper);
        const row = { read: () => {
            const preferred = preferences && mode.value === 'preferred';
            return { attribute_code: attribute.value, operator: operator.value, value: readValue(), is_hard_constraint: !preferred,
                ...(preferred ? { weight: ruleScalar(weight.value, { name: 'Importancia', data_type: 'number' }) } : initial.weight != null && preferences ? { weight: initial.weight } : {}) };
        } };
        card.append(action('Quitar condición', () => { rows.splice(rows.indexOf(row), 1); card.remove(); }));
        rows.push(row); group.append(card);
    }
    for (const condition of value || []) add(condition);
    wrapper.append(action('Agregar condición', () => add()));
    return { wrapper, read: () => rows.map(row => row.read()) };
}
