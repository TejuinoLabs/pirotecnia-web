const installedRoots = new WeakSet();

// Keep the existing Livewire open/close events as the owner of modal visibility.
export function installModalAccessibility(root = document) {
    if (installedRoots.has(root)) return;
    installedRoots.add(root);
    const previousFocus = new WeakMap();
    const active = [];
    const isOpen = modal => modal.getAttribute('aria-hidden') === 'false';
    const focusable = modal => [...modal.querySelectorAll('a[href],button,input,select,textarea,[tabindex]')]
        .filter(element => !element.disabled && element.tabIndex >= 0 && element.getClientRects().length && !element.closest('[inert]'));
    const sync = modal => {
        const index = active.indexOf(modal);
        if (isOpen(modal) && index === -1) {
            previousFocus.set(modal, root.activeElement);
            active.push(modal);
            (focusable(modal)[0] || modal).focus();
        } else if (!isOpen(modal) && index !== -1) {
            active.splice(index, 1);
            const target = previousFocus.get(modal);
            if (target?.isConnected) target.focus();
        }
    };
    const scan = () => {
        for (const modal of [...active]) if (!modal.isConnected) active.splice(active.indexOf(modal), 1);
        root.querySelectorAll('[data-app-modal]').forEach(sync);
    };
    const observer = new MutationObserver(scan);
    observer.observe(root.documentElement, { subtree: true, childList: true, attributes: true, attributeFilter: ['aria-hidden'] });
    root.addEventListener('keydown', event => {
        const modal = active.at(-1);
        if (!modal) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.dispatchEvent(new CustomEvent('app-modal-close', { detail: { id: modal.id } }));
        } else if (event.key === 'Tab') {
            const controls = focusable(modal);
            const first = controls[0] || modal;
            const last = controls.at(-1) || modal;
            if (!controls.length || !modal.contains(root.activeElement) || (event.shiftKey ? root.activeElement === first : root.activeElement === last)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
        }
    }, true);
    root.addEventListener('focusin', event => {
        const modal = active.at(-1);
        if (modal && !modal.contains(event.target)) (focusable(modal)[0] || modal).focus();
    });
    scan();
}

if (typeof document !== 'undefined') installModalAccessibility();
