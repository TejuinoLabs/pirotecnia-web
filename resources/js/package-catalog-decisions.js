const nameKey = value => String(value ?? '').trim().replace(/^paquete\s+/iu, '').normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('es').replace(/[^a-z0-9]+/g, ' ').trim();

// Returns actionable row errors before submitting; the server remains authoritative.
export function catalogDecisionIssues(items, decisions) {
    const issues = [], names = new Set(), targets = new Set();
    for (const item of items) {
        const decision = decisions[item.index];
        const add = (message, field = 'action') => issues.push({index: item.index, name: item.name, message, field});
        if (!decision || !['create', 'rename', 'update', 'skip'].includes(decision.action)) {
            add('Elige si deseas actualizar, agregar con otro nombre u omitir este servicio.'); continue;
        }
        if (decision.action === 'skip') continue;
        const key = nameKey(decision.name);
        if (!key) { add('Escribe un nombre para el paquete.', 'name'); continue; }
        if (decision.action === 'rename' && key === nameKey(item.name)) { add('Escribe un nombre diferente para agregarlo como otro paquete.', 'name'); continue; }
        if (names.has(key)) { add('Otro servicio de esta importación usa el mismo nombre. Cambia uno.', 'name'); continue; }
        names.add(key);
        if (decision.action !== 'update') continue;
        const target = item.duplicates.find(p => Number(p.id) === Number(decision.package_id));
        if (!target) { add('Selecciona el paquete que deseas actualizar.', 'target'); continue; }
        if (!target.can_update) { add(target.block_reason || 'Este paquete no está disponible para actualizar.', 'target'); continue; }
        if (decision.fingerprint !== target.fingerprint) { add('Actualiza las coincidencias y vuelve a seleccionar el paquete.', 'target'); continue; }
        if (targets.has(Number(target.id))) { add('Este paquete ya fue seleccionado en otro servicio.', 'target'); continue; }
        targets.add(Number(target.id));
        if (target.legacy_contracts > 0 && !decision.preserve_legacy_observation) add('Confirma que se conservará la información de los contratos antiguos antes de actualizar.', 'legacy');
    }
    if (!issues.length && items.every(item => decisions[item.index]?.action === 'skip')) {
        issues.push({index: items[0]?.index, name: items[0]?.name, message: 'Selecciona al menos un servicio para importar.', field: 'action'});
    }
    return issues;
}
