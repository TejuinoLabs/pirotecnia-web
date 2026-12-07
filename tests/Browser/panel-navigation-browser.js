window.addEventListener('load', async () => {
    const result = document.createElement('pre'); result.id = 'result';
    result.style.cssText = 'position:fixed;bottom:0;right:0;z-index:100;pointer-events:none;font-size:10px;background:#101d37;color:white;white-space:pre-wrap;max-width:80vw'; document.body.append(result);
    let n = 0; const assert = (v, m) => { if (!v) throw Error(m); n++; };
    const tick = () => new Promise(r => setTimeout(r, 150));
    try {
        await tick(); if (sessionStorage.getItem('nav-verified')) { result.textContent = 'PASS persisted navigation restored'; return; } const shell = Alpine.$data(document.body), side = document.getElementById('app-sidebar');
        assert(shell.groups.administration, 'Current group automatically expanded');
        assert(side.querySelectorAll('[aria-current=page]').length === 1, 'Exactly one active link');
        assert(side.querySelector('nav > a').textContent.includes('Punto de venta'), 'POS first direct action');
        assert(document.querySelectorAll('.shell-directory section').length === 6, 'Six compact settings groups');
        const operational = ['/settings/products', '/settings/packages', '/settings/equipments'];
        assert(![...document.querySelectorAll('.shell-directory a')].some(a => operational.includes(new URL(a.href).pathname)), 'No duplicated operational modules in settings');
        assert(!side.querySelector('img'), 'Own account identity, no placeholder photo');
        const families = side.querySelector('a[aria-label=Familias]');
        shell.syncActive(new URL(families.href)); await tick();
        assert(families.getAttribute('aria-current') === 'page' && shell.groups.catalogue, 'In-place URL update selects and opens catalogue section');
        shell.syncActive(new URL(side.querySelector('a[aria-label=Configuración]').href)); await tick();
        const font = document.documentElement.style.fontSize; document.documentElement.style.fontSize = '32px'; await tick();
        assert(document.documentElement.scrollWidth <= innerWidth + 1, 'Enlarged text fits viewport'); document.documentElement.style.fontSize = font; await tick();
        shell.groups.catalogue = false;
        assert(document.documentElement.scrollWidth <= innerWidth + 1, 'No page overflow');
        if (innerWidth >= 1024) {
            assert(Math.abs(side.getBoundingClientRect().width - 256) < 1, 'Expanded width');
            const footerTop = side.querySelector('footer').getBoundingClientRect().top;
            for (const button of side.querySelectorAll('[data-nav-toggle]')) if (button.getAttribute('aria-expanded') !== 'true') button.click();
            await tick(); const scroll = side.querySelector('.shell-nav-scroll'); scroll.scrollTop = 1000; await tick();
            assert(scroll.scrollTop > 0 && side.querySelector('footer').getBoundingClientRect().top === footerTop, 'Menu scroll independent from fixed account');
            assert(scroll.getBoundingClientRect().bottom <= footerTop + 1, 'No overlapping account');
            side.querySelector('.shell-desktop-collapse').click(); await tick();
            assert(side.getBoundingClientRect().width === 72, 'Compact width');
            const control = side.querySelector('[data-nav-toggle]'); control.focus(); await tick();
            assert(!document.querySelector('.shell-tooltip').hidden && document.querySelector('.shell-tooltip').textContent === control.getAttribute('aria-label'), 'Compact keyboard tooltip');
            assert([...side.querySelectorAll('nav a')].every(a => !!a.getAttribute('aria-label')), 'Icon links accessible names');
            side.querySelector('[aria-label="Ampliar controles de navegación"]').click(); await tick();
            assert(control.getBoundingClientRect().height >= 52, 'Accessible target size');
            document.getElementById('sidebar-open').click(); await tick();
            assert(shell.mode === 'hidden' && side.inert && parseFloat(getComputedStyle(document.querySelector('main')).paddingLeft) === 0, 'Hidden menu recovers space and leaves tab order');
            document.getElementById('sidebar-open').click(); await tick();
            assert(shell.mode === 'expanded' && !side.inert, 'Hidden menu restores');
            assert(JSON.parse(localStorage.getItem(shell.storageKey)).accessible, 'Preferences persisted per user');
            side.querySelector('[aria-label="Ampliar controles de navegación"]').click();
            shell.groups = {administration:true}; shell.persist();
            side.querySelector('.shell-desktop-collapse').click();
        } else {
            assert(side.inert && document.getElementById('sidebar-overlay').hidden, 'Mobile starts closed');
            document.getElementById('sidebar-open').click(); await tick();
            assert(!side.inert && side.getAttribute('role') === 'dialog' && side.getAttribute('aria-modal') === 'true', 'Mobile accessible drawer');
            assert(document.querySelector('main').inert && document.querySelector('body > header').inert, 'Underlying page inert');
            assert(document.activeElement.id === 'sidebar-close', 'Drawer receives focus');
            assert(!document.getElementById('sidebar-overlay').hidden && document.body.style.overflow === 'hidden', 'Overlay and body scroll lock');
            assert(side.getBoundingClientRect().right <= innerWidth, 'Drawer fits viewport');
            shell.close(); await tick();
            assert(document.activeElement.id === 'sidebar-open' && !document.querySelector('main').inert, 'Close returns focus and page interaction');
            document.getElementById('sidebar-open').click();
        }
        sessionStorage.setItem('nav-verified', '1'); await tick(); result.textContent = 'PASS ' + n + ' navigation assertions';
    } catch (e) { result.textContent = 'FAIL ' + e.stack; }
});
