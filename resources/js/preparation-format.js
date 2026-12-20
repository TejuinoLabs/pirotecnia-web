import {formatInventoryQuantity} from './inventory-quantity.js';

export function meaningfulPresentation(value) {
    const text = String(value ?? '').trim();
    return /^(?:n\/?a|null|undefined|sin presentación|-)?$/iu.test(text) ? '' : text;
}
export function preparationQuantity(value) {
    return value == null || value === '' ? '0' : formatInventoryQuantity(value);
}
export function preparationUnits(value, presentation) {
    const unit = meaningfulPresentation(presentation);
    const quantity = preparationQuantity(value);
    return `${quantity} ${!unit || /^unidades?$/iu.test(unit) ? (Number(value) === 1 ? 'unidad' : 'unidades') : unit}`;
}
export function localDateInput(value) {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.valueOf())) return '';
    return `${date.getFullYear()}-${String(date.getMonth()+1).padStart(2,'0')}-${String(date.getDate()).padStart(2,'0')}T${String(date.getHours()).padStart(2,'0')}:${String(date.getMinutes()).padStart(2,'0')}`;
}
export function preparationDate(value, timeOnly = false) {
    if (!value) return 'Sin registrar';
    const date = new Date(value);
    return Number.isNaN(date.valueOf()) ? 'Sin registrar' : new Intl.DateTimeFormat('es-MX', timeOnly ? {hour:'2-digit',minute:'2-digit'} : {day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'}).format(date);
}
