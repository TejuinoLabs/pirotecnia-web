// Validation is owned by the server. This only associates its messages with controls.
export function showFormErrors(form, errors = {}) {
    form.querySelectorAll('[data-field-feedback]').forEach(message => {
        for (const control of form.elements) {
            if (!control.getAttribute) continue;
            const ids = (control.getAttribute('aria-describedby') || '').split(/\s+/).filter(id => id && id !== message.id);
            if (control.getAttribute('aria-describedby')?.split(/\s+/).includes(message.id)) {
                control.removeAttribute('aria-invalid');
                if (ids.length) control.setAttribute('aria-describedby', ids.join(' '));
                else control.removeAttribute('aria-describedby');
            }
        }
        message.remove();
    });
    let first;
    for (const [name, messages] of Object.entries(errors)) {
        const control = [...form.elements].find(element => element.name === name || element.name === `${name}[]`);
        if (!control) continue;
        const message = form.ownerDocument.createElement('p');
        message.id = `field-feedback-${crypto.randomUUID()}`;
        message.dataset.fieldFeedback = '';
        message.className = 'web-errors';
        message.textContent = (Array.isArray(messages) ? messages : [messages]).join(' ');
        control.setAttribute('aria-invalid', 'true');
        control.setAttribute('aria-describedby', [control.getAttribute('aria-describedby'), message.id].filter(Boolean).join(' '));
        const details = control.closest('details');
        if (details) details.open = true;
        (control.closest('label') || control).after(message);
        first ||= control;
    }
    first?.focus();
    return Boolean(first);
}
