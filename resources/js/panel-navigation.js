export function navigationPreferences(raw, activeGroup = '') {
    let value;
    try { value = typeof raw === 'string' ? JSON.parse(raw) : raw; } catch { value = null; }
    const groups = Object.fromEntries(Object.entries(value?.groups ?? {}).filter(([key, state]) => /^[a-z_]+$/.test(key) && typeof state === 'boolean'));
    if (activeGroup) groups[activeGroup] = true;
    return { mode: ['expanded', 'compact', 'hidden'].includes(value?.mode) ? value.mode : 'expanded', groups, accessible: value?.accessible === true };
}

if (typeof window !== 'undefined') window.panelNavigation = (userId, activeGroup) => ({
    mode: 'expanded', groups: {}, accessible: false, mobile: false, desktop: false, tooltip: '', tooltipTop: 0,
    init() {
        this.storageKey = `psr:navigation:v1:${userId}`;
        let raw; try { raw = localStorage.getItem(this.storageKey); } catch { /* private browsing */ }
        Object.assign(this, navigationPreferences(raw, activeGroup));
        this.media = matchMedia('(min-width: 1024px)'); this.desktop = this.media.matches;
        this.onResize = () => { this.desktop = this.media.matches; this.close(false); };
        this.media.addEventListener('change', this.onResize);
        this.onLocation = () => this.syncActive();
        window.addEventListener('popstate', this.onLocation); window.addEventListener('panel:location-changed', this.onLocation);
        this.$watch('mode', () => this.persist()); this.$watch('accessible', () => this.persist());
    },
    destroy() { window.removeEventListener('popstate', this.onLocation); window.removeEventListener('panel:location-changed', this.onLocation); this.media.removeEventListener('change', this.onResize); document.body.style.overflow = ''; },
    syncActive(current = new URL(location.href)) {
        let best = -1, selected;
        const links = [...document.querySelectorAll('#app-sidebar [data-nav-link]')];
        for (const link of links) {
            const url = new URL(link.href);
            const paths = [url.pathname, ...JSON.parse(link.dataset.navAliases || '[]')];
            for (const path of paths) {
                if (current.pathname !== path && !current.pathname.startsWith(path + '/')) continue;
                if (path === url.pathname && [...url.searchParams].some(([key, value]) => current.searchParams.get(key) !== value)) continue;
                const score = path.length + (url.search ? 1000 : 0);
                if (score > best) { best = score; selected = link; }
            }
        }
        for (const link of links) link.removeAttribute('aria-current');
        if (!selected) return;
        selected.setAttribute('aria-current', 'page');
        const group = selected.closest('[data-nav-group]')?.dataset.navGroup;
        if (group) this.groups[group] = true;
    },
    persist() { try { localStorage.setItem(this.storageKey, JSON.stringify({mode: this.mode, groups: this.groups, accessible: this.accessible})); } catch { /* preferences are optional */ } },
    toggleGroup(id) { this.groups[id] = !this.groups[id]; this.persist(); },
    toggleMenu() {
        if (this.desktop) { this.mode = this.mode === 'hidden' ? 'expanded' : 'hidden'; return; }
        this.mobile = true; this.tooltip = ''; document.body.style.overflow = 'hidden';
        this.$nextTick(() => document.getElementById('sidebar-close').focus());
    },
    close(restore = true) { const wasOpen = this.mobile; this.mobile = false; this.tooltip = ''; document.body.style.overflow = ''; if (wasOpen && restore) this.$nextTick(() => document.getElementById('sidebar-open').focus()); },
    escape(event) { if (event.defaultPrevented || document.querySelector('dialog[open]')) return; if (this.mobile) { event.preventDefault(); this.close(); } },
    hint(event, text) { if (this.desktop && this.mode === 'compact') { this.tooltip = text; this.tooltipTop = Math.max(8, Math.min(innerHeight - 48, event.currentTarget.getBoundingClientRect().top)); } },
    keyboard(event) {
        if (event.altKey || event.ctrlKey || event.metaKey) return;
        const controls = [...document.querySelectorAll('#app-sidebar a, #app-sidebar button, #app-sidebar summary')].filter(el => el.getClientRects().length && !el.disabled);
        const index = controls.indexOf(document.activeElement);
        let next;
        if (event.key === 'Tab' && this.mobile) { if (event.shiftKey && index <= 0) next = controls.at(-1); else if (!event.shiftKey && index === controls.length - 1) next = controls[0]; }
        if (event.key === 'ArrowDown') next = controls[(index + 1) % controls.length];
        if (event.key === 'ArrowUp') next = controls[(index - 1 + controls.length) % controls.length];
        if (event.key === 'Home') next = controls[0];
        if (event.key === 'End') next = controls.at(-1);
        const group = event.target.dataset.navToggle;
        if (group && ['ArrowLeft', 'ArrowRight'].includes(event.key)) { event.preventDefault(); this.groups[group] = event.key === 'ArrowRight'; this.persist(); }
        if (next) { event.preventDefault(); next.focus(); }
    },
});
