// iPad Safari resizes/pans the visual viewport when its keyboard opens,
// while the layout viewport and fixed-position shell may keep their old size.
export function posViewportState({height, offsetTop = 0, scale = 1, layoutHeight, baselineHeight, editing, searching}) {
    const unzoomed = Math.abs(scale - 1) < .05;
    const visibleHeight = unzoomed && height > 0 ? height : layoutHeight;
    const top = unzoomed ? Math.max(0, offsetTop) : 0;
    const keyboard = !!editing && unzoomed && Math.max(layoutHeight, baselineHeight) - visibleHeight > 120;
    return {height:Math.round(visibleHeight), top:Math.round(top), keyboard, searchKeyboard:keyboard && !!searching};
}

export function watchPosViewport(root, changed) {
    const viewport = window.visualViewport;
    let baselineHeight = window.innerHeight;
    let frame = null;
    let disposed = false;
    const schedule = () => {
        if (disposed || frame !== null) return;
        frame = requestAnimationFrame(() => {
            frame = null;
            const active = document.activeElement;
            const editing = root.contains(active) && active?.matches('input:not([type=checkbox]):not([type=radio]), textarea, [contenteditable=true]');
            if (!editing) baselineHeight = window.innerHeight;
            const state = posViewportState({
                height:viewport?.height, offsetTop:viewport?.offsetTop, scale:viewport?.scale,
                layoutHeight:window.innerHeight, baselineHeight, editing,
                searching:active === root.querySelector('[x-ref=searchInput]'),
            });
            root.style.setProperty('--pos-visible-height', state.height+'px');
            root.style.setProperty('--pos-visible-top', state.top+'px');
            changed(state);
        });
    };
    viewport?.addEventListener('resize', schedule);
    viewport?.addEventListener('scroll', schedule);
    window.addEventListener('resize', schedule);
    document.addEventListener('focusin', schedule);
    document.addEventListener('focusout', schedule);
    schedule();
    return () => {
        disposed = true;
        if (frame !== null) cancelAnimationFrame(frame);
        viewport?.removeEventListener('resize', schedule);
        viewport?.removeEventListener('scroll', schedule);
        window.removeEventListener('resize', schedule);
        document.removeEventListener('focusin', schedule);
        document.removeEventListener('focusout', schedule);
    };
}
