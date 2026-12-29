export const workbookSearchTerm = name => {
    const match = String(name).match(/\bcake\s+([^\s]+)/iu);
    return match ? match[1].replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, '') : String(name).trim();
};
const searchKey = value => String(value).normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('es').replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

export const priceWorkbookImport = () => ({
    file: null, source: null, review: null, busy: false, error: '', status: '', pending: null, page: 1,
    savingDraft: false, draftPending: null, draftConflict: false, draftError: '', savedAt: null, savedSignature: '', saveTimer: null,
    serverIssues: [], rowErrorContext: null, costColumn: '', stock: {apply: false, location_id: ''},
    types: {public: '', medium: '', credit: '', wholesale: ''},
    newProduct: {product_role_id: '', unit: 'pz', active: false},
    get step() { return this.review ? 3 : this.source ? 2 : 1; },
    get selected() { return (this.source?.matches || []).filter(row => row.selected); },
    get unmatched() { return this.selected.filter(row => !row.create && !row.presentation_id).length; },
    get creating() { return this.selected.filter(row => row.create).length; },
    get pages() { return Math.max(1, Math.ceil((this.source?.matches.length || 0) / 10)); },
    get rowIssues() {
        const issues = new Map(), groups = new Map();
        const add = (row, message) => {
            if (!issues.has(row.row)) issues.set(row.row, {row: row.row, name: row.name, messages: []});
            const messages = issues.get(row.row).messages;
            if (!messages.includes(message)) messages.push(message);
        };
        for (const row of this.selected) {
            if (row.create || !row.presentation_id) continue;
            const key = String(row.presentation_id);
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(row);
        }
        for (const [id, rows] of groups) {
            if (rows.length < 2) continue;
            const p = this.source?.presentations?.find(p => String(p.id) === id);
            const label = p ? this.label(p) : 'Presentación #'+id;
            const message = `La presentación «${label}» está elegida en las filas ${rows.map(row => row.row).join(', ')}. Elige otra presentación u omite una fila.`;
            for (const row of rows) add(row, message);
        }
        if (this.rowErrorContext === this.issueSignature()) {
            for (const issue of this.serverIssues) {
                const row = this.source?.matches.find(row => row.row === issue.row);
                if (row) for (const message of issue.messages) add(row, message);
            }
        }
        return [...issues.values()].sort((a,b) => a.row-b.row);
    },
    get feedbackError() { return this.rowErrorContext && this.rowErrorContext !== this.issueSignature() ? '' : this.error; },
    rowMessages(row) { return this.rowIssues.find(issue => issue.row === row.row)?.messages || []; },
    get ordered() {
        const issues = new Set(this.rowIssues.map(issue => issue.row));
        return [...(this.source?.matches || [])].sort((a,b) => Number(issues.has(b.row))-Number(issues.has(a.row)) || Number(!!a.presentation_id&&!a.create)-Number(!!b.presentation_id&&!b.create) || a.row-b.row);
    },
    issueSignature() { const {page, ...state} = this.progressState(); return JSON.stringify(state); },
    captureRowIssues(error, submitted) {
        const issues = new Map();
        for (const [field, messages] of Object.entries(error.fields || {})) {
            const index = field.match(/^matches\.(\d+)\./)?.[1];
            const match = index !== undefined ? submitted[Number(index)] : null;
            if (!match) continue;
            if (!issues.has(match.row)) issues.set(match.row, {row: match.row, messages: []});
            issues.get(match.row).messages.push(...(Array.isArray(messages) ? messages : [messages]));
        }
        this.serverIssues = [...issues.values()];
        this.rowErrorContext = this.serverIssues.length ? this.issueSignature() : null;
        if (this.serverIssues.length) this.page = 1;
    },
    goToRow(number) {
        const index = this.ordered.findIndex(row => row.row === number);
        if (index < 0) return;
        this.review = null; this.page = Math.floor(index/10)+1;
        this.$nextTick?.(() => {
            const article = document.getElementById('pw-row-'+number);
            article?.scrollIntoView({block:'start', behavior:'smooth'});
            (article?.querySelector('input[role=combobox]:not(:disabled)') || article)?.focus({preventScroll:true});
        });
    },
    get visible() { return this.ordered.slice((this.page - 1) * 10, this.page * 10); },
    get draftDirty() { return !!this.source && this.progressSignature() !== this.savedSignature; },
    get locked() { return this.busy || this.savingDraft || !!this.pending; },
    get reviewEntries() { return (this.review?.entries || []).slice((this.page - 1) * 10, this.page * 10); },
    get reviewPages() { return Math.max(1, Math.ceil((this.review?.entries.length || 0) / 10)); },
    progressState() {
        return {types: {...this.types}, new_product: {...this.newProduct}, ...(this.source?.format === 'polvorin' ? {stock: {...this.stock, location_id: this.stock.location_id || null}} : {}), page: this.review ? this.matchPage || 1 : this.page,
            matches: (this.source?.matches || []).map(row => ({row: row.row, selected: !!row.selected, create: !!row.create,
                presentation_id: row.create || !row.presentation_id ? null : Number(row.presentation_id),
                newName: row.newName || row.name, newRole: row.newRole || null, newUnit: row.newUnit || '', search: row.search || ''}))};
    },
    progressSignature() { return this.source ? JSON.stringify(this.progressState()) : ''; },
    scheduleProgress() {
        clearTimeout(this.saveTimer);
        if (!this.source?.draft || this.busy || this.savingDraft || this.pending || this.review || this.draftPending || this.draftConflict || !this.draftDirty) return;
        this.saveTimer = setTimeout(() => { this.saveTimer = null; void this.persistProgress(); }, 1500);
    },
    async persistProgress() {
        clearTimeout(this.saveTimer); this.saveTimer = null;
        if (!this.source?.draft) return true;
        if (this.savingDraft || this.draftConflict || this.pending) return false;
        if (!this.draftDirty && !this.draftPending) return true;
        this.savingDraft = true; this.draftError = '';
        this.draftPending ??= {token: this.source.token, revision: this.source.draft.revision, state: this.progressState()};
        const signature = JSON.stringify(this.draftPending.state);
        try {
            const saved = await this.api('progress', this.draftPending);
            this.source.draft.revision = saved.revision; this.savedAt = saved.updated_at;
            this.savedSignature = signature; this.draftPending = null;
            if (this.draftDirty) { this.savingDraft = false; return await this.persistProgress(); }
            return true;
        } catch (error) {
            this.draftError = error.message;
            if ([400,403,404,409,413,422].includes(error.status)) this.draftPending = null;
            if (error.status === 409) this.draftConflict = true;
            return false;
        } finally { this.savingDraft = false; }
    },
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
            const error = Error([...new Set(Object.values(json.errors || {}).flat())].join(' ') || json.message || 'No se pudo completar la importación.');
            error.status = response.status; error.fields = json.errors || {};
            throw error;
        }
        return json.data;
    },
    async run(fn) {
        if (this.busy) return;
        this.busy = true; this.error = ''; this.serverIssues = []; this.rowErrorContext = null;
        try { await fn(); } catch (error) { this.error = error.message; this.focusFeedback(); } finally { this.busy = false; }
    },
    focusFeedback() { this.$nextTick?.(() => this.$refs?.feedback?.focus()); },
    async upload(recover = false) {
        if (this.pending) return;
        if (!this.file) { this.error = 'Selecciona una lista de precios .xlsx.'; this.focusFeedback(); return; }
        if (this.file.size > 2097152) { this.error = 'El Excel excede 2 MB.'; this.focusFeedback(); return; }
        await this.run(async () => {
            const body = new FormData(); body.append('file', this.file);
            if (this.costColumn) body.append('cost_column', this.costColumn);
            if (this.source && !recover && !(await this.persistProgress())) return;
            const source = await this.api('preview', body);
            source.matches.forEach(row => {
                const selected = source.presentations.find(p => String(p.id) === String(row.presentation_id));
                row.selected ??= true; row.search = selected ? this.label(selected) : row.search || workbookSearchTerm(row.name);
                row.searchOpen = false; row.activeOption = -1; row.create ??= false; row.newName ??= row.name; row.newRole ??= ''; row.newUnit ??= '';
                if (row.newRole && !(source.roles || []).some(role => String(role.id) === String(row.newRole))) row.newRole = '';
            });
            this.source = source; this.review = null;
            const state = source.draft?.state;
            this.stock = state?.stock ? {apply: !!state.stock.apply, location_id: state.stock.location_id || ''} : {apply: false, location_id: ''};
            this.types = Object.fromEntries(Object.keys(this.types).map(key => [key, (source.types || []).some(type => String(type.id) === String(state?.types?.[key])) ? state.types[key] : '']));
            this.newProduct = state?.new_product ? {...state.new_product} : {product_role_id: '', unit: 'pz', active: false};
            if (this.newProduct.product_role_id && !(source.roles || []).some(role => String(role.id) === String(this.newProduct.product_role_id))) this.newProduct.product_role_id = '';
            this.page = this.rowIssues.length ? 1 : Math.min(state?.page || 1, this.pages); this.matchPage = this.page;
            this.draftPending = null; this.draftConflict = false; this.draftError = ''; this.savedAt = source.draft?.updated_at || null;
            this.savedSignature = state && !source.matches.some(row => row.link_warning) ? this.progressSignature() : '';
            this.status = state ? 'Avance recuperado. Tus vinculaciones y opciones se conservaron; los pendientes aparecen primero.' : '';
        });
        this.scheduleProgress();
    },
    async prepare() {
        if (this.pending) return;
        if (this.rowIssues.length) { this.page = 1; this.focusFeedback(); return; }
        if (!this.selected.length || this.unmatched) { this.error = 'Vincula una presentación por fila seleccionada u omite las filas que no deseas importar.'; this.focusFeedback(); return; }
        await this.run(async () => {
            if (!(await this.persistProgress())) return;
            this.matchPage = this.page;
            const matches = this.selected.map(row => ({row: row.row, create: !!row.create, presentation_id: row.create ? null : Number(row.presentation_id),
                ...(row.create ? {name: row.newName, product_role_id: row.newRole || null, unit: row.newUnit || null} : {})}));
            try {
                this.review = await this.api('review', {token: this.source.token, types: this.types, new_product: this.newProduct, matches,
                    ...(this.source.format === 'polvorin' ? {stock: {...this.stock, location_id: this.stock.location_id || null}} : {})});
            } catch (error) { this.captureRowIssues(error, matches); throw error; }
            this.page = 1;
        });
    },
    async confirm() {
        if (!this.review && !this.pending) return;
        await this.run(async () => {
            this.pending ??= {request_id: crypto.randomUUID(), plan: this.review.plan};
            try {
                const result = await this.api('confirm', this.pending);
                this.pending = null; this.review = null; this.source = null; this.savedSignature = ''; this.draftPending = null; this.draftError = '';
                this.status = `${result.products} artículos y ${result.prices} tarifas importados. ${result.created || 0} productos nuevos. ${result.stock_count || 0} saldos de inventario aplicados.`;
            } catch (error) {
                if ([400, 403, 404, 409, 413, 422].includes(error.status)) this.pending = null;
                throw error;
            }
        });
    },
    init() {
        this.$watch?.('source?.matches', () => this.scheduleProgress());
        for (const key of ['types', 'newProduct', 'page', 'stock']) this.$watch?.(key, () => this.scheduleProgress());
        this.beforeUnload = event => { if (this.draftDirty || this.draftPending || this.pending) {event.preventDefault(); event.returnValue = ''; } };
        window.addEventListener('beforeunload', this.beforeUnload);
    },
    destroy() { clearTimeout(this.saveTimer); window.removeEventListener('beforeunload', this.beforeUnload); },
});
if (typeof window !== 'undefined') window.priceWorkbookImport = priceWorkbookImport;
