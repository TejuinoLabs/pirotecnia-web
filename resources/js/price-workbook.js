export const workbookSearchTerm = name => {
    const match = String(name).match(/\bcake\s+([^\s]+)/iu);
    return match ? match[1].replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, '') : String(name).trim();
};
const searchKey = value => String(value).normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('es').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

export const priceWorkbookImport = () => ({
    file: null, source: null, review: null, busy: false, error: '', status: '', pending: null, page: 1,
    types: {public: '', medium: '', credit: '', wholesale: ''},
    newProduct: {product_role_id: '', unit: 'pz', active: false},
    get step() { return this.review ? 3 : this.source ? 2 : 1; },
    get selected() { return (this.source?.matches || []).filter(row => row.selected); },
    get unmatched() { return this.selected.filter(row => !row.create && !row.presentation_id).length; },
    get creating() { return this.selected.filter(row => row.create).length; },
    get pages() { return Math.max(1, Math.ceil((this.source?.matches.length || 0) / 10)); },
    get visible() { return (this.source?.matches || []).slice((this.page - 1) * 10, this.page * 10); },
    get locked() { return this.busy || !!this.pending; },
    get reviewEntries() { return (this.review?.entries || []).slice((this.page - 1) * 10, this.page * 10); },
    get reviewPages() { return Math.max(1, Math.ceil((this.review?.entries.length || 0) / 10)); },
    prepareNew() {
        if (this.locked) return;
        for (const row of this.selected) if (!row.presentation_id && !row.name_exists && !this.options(row).length) row.create = true;
    },
    label(p) { return `${p.product_name} · ${p.name} · SKU ${p.sku || p.id}${p.is_active === false || p.is_active === 0 || p.root_active === false || p.root_active === 0 || p.stock_active === false || p.stock_active === 0 ? ' · Inactivo' : ''}`; },
    options(row) {
        const presentations = this.source?.presentations || [];
        const words = searchKey(row.search ?? workbookSearchTerm(row.name || '')).split(' ').filter(Boolean);
        const selected = presentations.find(p => String(p.id) === String(row.presentation_id));
        const matches = presentations.filter(p => words.every(word => searchKey(this.label(p)).includes(word))).slice(0, 25);
        return selected && !matches.some(p => p.id === selected.id) ? [selected, ...matches] : matches;
    },
    openPresentationSearch(row) {
        if (this.locked || !row.selected || row.create) return;
        for (const other of this.source.matches) other.searchOpen = false;
        row.searchOpen = true; row.activeOption = -1;
    },
    searchPresentation(row, value) {
        if (this.locked || !row.selected || row.create) return;
        row.search = value;
        row.presentation_id = null;
        this.openPresentationSearch(row);
    },
    selectPresentation(row, presentation) {
        if (this.locked || !row.selected || row.create) return;
        row.presentation_id = presentation.id;
        row.search = this.label(presentation);
        row.searchOpen = false; row.activeOption = -1;
    },
    movePresentation(row, direction) {
        if (this.locked || !row.selected || row.create) return;
        if (!row.searchOpen) this.openPresentationSearch(row);
        const options = this.options(row);
        if (!options.length) return;
        const current = row.activeOption ?? -1;
        row.activeOption = current < 0 ? (direction > 0 ? 0 : options.length - 1) : (current + direction + options.length) % options.length;
        const optionId = `pw-option-${row.row}-${options[row.activeOption].id}`;
        this.$nextTick?.(() => document.getElementById(optionId)?.scrollIntoView({block:'nearest'}));
    },
    choosePresentation(row) {
        if (!row.searchOpen) return;
        const options = this.options(row);
        const item = options[row.activeOption] || (options.length === 1 ? options[0] : null);
        if (item) this.selectPresentation(row, item);
    },
    activePresentationId(row) {
        const item = row.searchOpen && this.options(row)[row.activeOption];
        return item ? `pw-option-${row.row}-${item.id}` : null;
    },
    startNewArticle(row) {
        if (this.locked || !row.selected) return;
        row.create = true; row.presentation_id = null; row.searchOpen = false;
        this.$nextTick?.(() => document.getElementById('pw-new-name-'+row.row)?.focus());
    },
    presentationHelp(row) {
        if (row.presentation_id) return 'Presentación vinculada. Escribe para buscar otra.';
        const count = this.options(row).length;
        if (!count) return 'No hay coincidencias. Prueba otro nombre o SKU, o prepara el artículo como nuevo.';
        const hint = workbookSearchTerm(row.name || '');
        const cakeHint = /\bcake\s+/iu.test(row.name || '') && searchKey(row.search || '') === searchKey(hint);
        return `${count === 25 ? 'Hasta 25' : count} coincidencias${cakeHint ? ' para «'+hint+'», tomado del nombre del Excel' : ''}. Elige la presentación correcta.`;
    },
    async api(action, body) {
        const multipart = body instanceof FormData;
        const response = await fetch(`/inventory/operations/products/price-matrix/workbook-${action}`, {
            method: 'POST', credentials: 'same-origin',
            headers: {Accept: 'application/json', 'X-CSRF-TOKEN': this.$root.dataset.csrf, ...(!multipart ? {'Content-Type': 'application/json'} : {})},
            body: multipart ? body : JSON.stringify(body),
        });
        const json = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = Error(Object.values(json.errors || {}).flat().join(' ') || json.message || 'No se pudo completar la importación.');
            error.status = response.status;
            throw error;
        }
        return json.data;
    },
    async run(fn) {
        if (this.busy) return;
        this.busy = true; this.error = '';
        try { await fn(); } catch (error) { this.error = error.message; this.focusFeedback(); } finally { this.busy = false; }
    },
    focusFeedback() { this.$nextTick?.(() => this.$refs?.feedback?.focus()); },
    async upload() {
        if (this.pending) return;
        if (!this.file) { this.error = 'Selecciona una lista de precios .xlsx.'; this.focusFeedback(); return; }
        if (this.file.size > 2097152) { this.error = 'El Excel excede 2 MB.'; this.focusFeedback(); return; }
        await this.run(async () => {
            const body = new FormData(); body.append('file', this.file);
            const source = await this.api('preview', body);
            source.matches.forEach(row => {
                const selected = source.presentations.find(p => String(p.id) === String(row.presentation_id));
                row.selected = true; row.search = selected ? this.label(selected) : workbookSearchTerm(row.name);
                row.searchOpen = false; row.activeOption = -1; row.create = false; row.newName = row.name; row.newRole = ''; row.newUnit = '';
            });
            this.source = source; this.review = null; this.page = 1; this.status = '';
        });
    },
    async prepare() {
        if (this.pending) return;
        if (!this.selected.length || this.unmatched) { this.error = 'Vincula una presentación por fila seleccionada u omite las filas que no deseas importar.'; this.focusFeedback(); return; }
        await this.run(async () => {
            this.review = await this.api('review', {token: this.source.token, types: this.types, new_product: this.newProduct,
                matches: this.selected.map(row => ({row: row.row, create: !!row.create, presentation_id: row.create ? null : Number(row.presentation_id),
                    ...(row.create ? {name: row.newName, product_role_id: row.newRole || null, unit: row.newUnit || null} : {})}))});
            this.page = 1;
        });
    },
    async confirm() {
        if (!this.review && !this.pending) return;
        await this.run(async () => {
            this.pending ??= {request_id: crypto.randomUUID(), plan: this.review.plan};
            try {
                const result = await this.api('confirm', this.pending);
                this.pending = null; this.review = null; this.source = null;
                this.status = `${result.products} costos de compra y ${result.prices} tarifas importados. ${result.created || 0} productos nuevos.`;
            } catch (error) {
                if ([400, 403, 404, 409, 413, 422].includes(error.status)) this.pending = null;
                throw error;
            }
        });
    },
    init() {
        this.beforeUnload = event => { if (this.source || this.pending) {event.preventDefault(); event.returnValue = ''; } };
        window.addEventListener('beforeunload', this.beforeUnload);
    },
    destroy() { window.removeEventListener('beforeunload', this.beforeUnload); },
});
if (typeof window !== 'undefined') window.priceWorkbookImport = priceWorkbookImport;
