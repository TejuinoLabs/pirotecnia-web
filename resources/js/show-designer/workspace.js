// Presentation preferences never enter the saved show document or its undo history.
export function workspacePreferences(storage, key, settings, width = 1440) {
    let saved = {};
    try { saved = JSON.parse(storage.getItem(key) || '{}') || {}; } catch { /* Optional local preferences. */ }
    const number = (key, fallback, min, max) => Number.isFinite(saved[key]) ? Math.max(min, Math.min(max, saved[key])) : fallback;
    const bool = (key, fallback) => typeof saved[key] === 'boolean' ? saved[key] : fallback;
    return {
        leftOpen: bool('leftOpen', width >= 1000), rightOpen: bool('rightOpen', width >= 1000),
        timelineOpen: bool('timelineOpen', true), autoInspector: bool('autoInspector', true),
        leftWidth: number('leftWidth', 300, 220, 420), rightWidth: number('rightWidth', 300, 220, 420),
        timeHeight: number('timeHeight', 220, 100, 500),
        viewZoom: number('viewZoom', settings.zoom, .25, 4),
        gridVisible: bool('gridVisible', settings.grid), gridSnap: bool('gridSnap', settings.snap),
        timelineZoom: number('timelineZoom', settings.timeline_zoom, 10, 200),
        panX: settings.pan_x, panY: settings.pan_y,
    };
}

export function storeWorkspace(storage, key, state) {
    const fields = ['leftOpen', 'rightOpen', 'timelineOpen', 'autoInspector', 'leftWidth', 'rightWidth', 'timeHeight', 'viewZoom', 'gridVisible', 'gridSnap', 'timelineZoom'];
    storage.setItem(key, JSON.stringify(Object.fromEntries(fields.map(field => [field, state[field]]))));
}

export function inspectorProperties(item, selection = [item]) {
    if (!item) return {props: {}, mixed: []};
    const props = {...item, start_seconds: item.start_ms / 1000, duration_seconds: item.duration_ms / 1000};
    const mixed = [];
    for (const field of Object.keys(props)) {
        const source = field === 'start_seconds' ? 'start_ms' : field === 'duration_seconds' ? 'duration_ms' : field;
        if (selection.some(other => other[source] !== item[source])) { mixed.push(field); props[field] = ''; }
        else if (typeof props[field] === 'number') props[field] = Number(props[field].toFixed(6));
    }
    return {props, mixed};
}

/** Owns only browser/UI state. The editor, animation clock and composition are retained. */
export class WorkspaceFullscreen {
    constructor(root, {document: doc = document, onChange = () => {}, onNotice = () => {}} = {}) {
        Object.assign(this, {root, doc, onChange, onNotice, mode: 'normal', busy: false, destroyed: false, inertSiblings: []});
        this.change = () => {
            if (doc.fullscreenElement === root) this.setMode('native');
            else if (this.mode === 'native') this.setMode('normal');
        };
        doc.addEventListener('fullscreenchange', this.change);
    }

    setMode(mode) {
        if (this.destroyed || this.mode === mode) return;
        if (this.mode === 'expanded') this.restorePage();
        if (this.mode === 'normal' && mode !== 'normal') this.previousFocus = this.doc.activeElement;
        this.mode = mode;
        if (mode === 'expanded') {
            this.previousOverflow = this.doc.body.style.overflow;
            this.doc.body.style.overflow = 'hidden';
            let current = this.root;
            while (current?.parentElement) {
                for (const sibling of current.parentElement.children) {
                    if (sibling !== current && !['HEAD', 'SCRIPT', 'STYLE', 'LINK'].includes(sibling.tagName)) {
                        this.inertSiblings.push([sibling, sibling.inert]);
                        sibling.inert = true;
                    }
                }
                current = current.parentElement;
                if (current === this.doc.body) break;
            }
        }
        this.onChange(mode);
        if (mode === 'normal') {
            this.lastExit = Date.now();
            this.previousFocus?.focus?.({preventScroll: true});
        }
    }

    async toggle() {
        if (this.busy) return;
        if (this.mode !== 'normal') return this.exit();
        this.busy = true;
        try {
            if (!this.root.requestFullscreen || this.doc.fullscreenEnabled === false) throw Error('unavailable');
            await this.root.requestFullscreen();
            this.change();
        } catch {
            if (!this.destroyed) {
                this.setMode('expanded');
                this.onNotice('Espacio de trabajo expandido. El navegador no permitió pantalla completa; puedes seguir editando y salir con Escape.');
            }
        } finally { this.busy = false; }
    }

    async exit() {
        try {
            if (this.doc.fullscreenElement === this.root) { await this.doc.exitFullscreen(); this.change(); }
            else this.setMode('normal');
        } catch { this.onNotice('No se pudo salir de pantalla completa. Usa Escape o el control del navegador.'); }
    }

    trapTab(event) {
        if (this.mode !== 'expanded' || event.key !== 'Tab' || this.root.querySelector('dialog[open]')) return;
        const focusable = [...this.root.querySelectorAll('button:not(:disabled),a[href],input:not(:disabled),select:not(:disabled),summary,[tabindex="0"]')].filter(el => el.getClientRects().length);
        const first = focusable[0], last = focusable.at(-1);
        if (!first) return;
        if (event.shiftKey && (this.doc.activeElement === first || !this.root.contains(this.doc.activeElement))) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && (this.doc.activeElement === last || !this.root.contains(this.doc.activeElement))) { event.preventDefault(); first.focus(); }
    }

    restorePage() {
        this.doc.body.style.overflow = this.previousOverflow;
        for (const [element, inert] of this.inertSiblings) element.inert = inert;
        this.inertSiblings = [];
    }

    destroy() {
        if (this.mode === 'expanded') this.restorePage();
        this.doc.removeEventListener('fullscreenchange', this.change);
        this.destroyed = true;
    }
}
