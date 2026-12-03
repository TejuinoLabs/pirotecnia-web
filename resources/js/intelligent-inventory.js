window.inventoryCapture = () => ({
    busy: false, stage: '', error: '', text: '', correction: '', draft: null, requestId: null, submittedText: null,
    context: { products: [], locations: [], people: [], events: [], assets: [], custodies: [] },
    catalogResults: null, catalogQuery: '', adminProduct: null, aliasName: '', assetCode: '', assetSerial: '', individual: false, regulated: true, correctionReason: '',
    recent: [], recording: false, recorder: null, stream: null, audio: null, audioUrl: '',
    base: '/inventory/operations/inventory-captures',
    statusLabel(status) { return ({ draft:'Borrador', processing:'Procesando', processing_error:'No se pudo interpretar', needs_information:'Revisa los datos detectados', pending_confirmation:'Pendiente de confirmación', confirmed:'Confirmado', cancelled:'Cancelado' })[status] || status; },
    async init() { await this.perform(async () => { await this.refresh(); }); },
    async api(path = '', method = 'GET', body) {
        const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('[data-capture-csrf]')?.dataset.captureCsrf };
        if (body && !(body instanceof FormData)) headers['Content-Type'] = 'application/json';
        const res = await fetch(this.base + path, { method, headers, body: body instanceof FormData ? body : body ? JSON.stringify(body) : undefined });
        const json = await res.json();
        if (!res.ok) throw new Error(Object.values(json.errors || {}).flat().join(' ') || json.message || 'No se pudo completar la operación.');
        return json.data;
    },
    async refresh() {
        this.context = await this.api('/context');
        this.recent = (await this.api()).data;
    },
    async perform(action, stage = 'Cargando…') {
        if (this.busy) return;
        this.busy = true; this.error = ''; this.stage = stage;
        try { await action(); } catch (e) { this.error = e.message; } finally { this.busy = false; this.stage = ''; }
    },
    async ensureDraft() {
        if (!this.draft) {
            // Preserve request UUID in memory across uncertain network responses.
            this.requestId ||= crypto.randomUUID();
            this.draft = await this.api('', 'POST', { request_id: this.requestId, text: (this.submittedText ??= this.text) });
        }
    },
    async interpret() {
        await this.perform(async () => {
            await this.ensureDraft();
            this.draft = await this.api(`/${this.draft.id}/process`, 'POST', { version: this.draft.version, correction: this.correction || null });
            this.correction = '';
            await this.refresh();
        }, 'Interpretando tu captura…');
    },
    manual() {
        this.perform(async () => {
            await this.ensureDraft();
            this.draft.proposal ||= { type: '', location_id: '', responsible_id: null, event_id: null, notes: '', reference: null, date: null, document_reviewed: false, duplicate_reviewed: false, items: [] };
            if (!this.draft.proposal.items.length) this.addLine();
        });
    },
    addLine() { this.draft.proposal.items.push({ name: '', product_id: '', quantity: null, unit: '', asset_ids: [], custody_id: null }); },
    product(line) { return this.context.products.find(p => p.id === Number(line.product_id)) || line.candidates?.find(p => p.id === Number(line.product_id)); },
    suggestions(line) {
        const options = this.catalogResults ?? line.candidates ?? this.context.products;
        const selected = this.product(line);
        return [...new Map([...options, ...(selected ? [selected] : [])].map(p => [p.id,p])).values()];
    },
    chooseProduct(line) { line.unit = this.product(line)?.unit || ''; line.asset_ids = []; line.custody_id = null; },
    assets(line) { return this.context.assets.filter(a => a.product_id === Number(line.product_id)); },
    selectCustody(line) {
        const c = this.context.custodies.find(c => c.id === Number(line.custody_id));
        if (!c) return;
        this.draft.proposal.responsible_id = c.responsible_id;
        this.draft.proposal.event_id = c.event_id;
        line.asset_ids = c.asset_id ? [c.asset_id] : [];
    },
    async saveReview() {
        this.draft = await this.api(`/${this.draft.id}`, 'PUT', { version: this.draft.version, proposal: this.draft.proposal });
    },
    async review() { await this.perform(async () => { await this.saveReview(); await this.refresh(); }, 'Guardando revisión…'); },
    async confirm() {
        await this.perform(async () => {
            const remote = await this.api(`/${this.draft.id}`);
            if (remote.status === 'confirmed') { this.draft = remote; await this.refresh(); return; }
            // A pending review is persisted first; confirmation never sends client-only quantities.
            await this.saveReview();
            this.draft = await this.api(`/${this.draft.id}/confirm`, 'POST', { version: this.draft.version });
            await this.refresh();
        }, 'Validando y confirmando…');
    },
    async cancel() { await this.perform(async () => { this.draft = await this.api(`/${this.draft.id}/cancel`, 'POST', { version: this.draft.version }); await this.refresh(); }); },
    async open(id) { await this.perform(async () => { this.draft = await this.api(`/${id}`); }); },
    fresh() { this.draft = null; this.requestId = null; this.submittedText = null; this.text = ''; this.correction = ''; this.error = ''; this.catalogResults = null; this.clearAudio(); },
    async upload(file) {
        if (!file) return;
        await this.perform(async () => {
            await this.ensureDraft();
            const form = new FormData(); form.append('version', this.draft.version); form.append('file', file);
            this.draft = await this.api(`/${this.draft.id}/evidence`, 'POST', form);
        }, 'Guardando evidencia…');
    },
    incidentText: '', incidentAsset: null, incidentRequestId: null, incidentResolution: '',
    async reportIncident() {
        await this.perform(async () => {
            this.incidentRequestId ||= crypto.randomUUID();
            this.draft = await this.api(`/${this.draft.id}/incidents`, 'POST', { request_id: this.incidentRequestId, description: this.incidentText, asset_id: this.incidentAsset || null });
            this.incidentRequestId = null; this.incidentText = ''; await this.refresh();
        });
    },
    async resolveIncident(id) {
        await this.perform(async () => { this.draft = await this.api(`/incidents/${id}/resolve`, 'POST', { resolution: this.incidentResolution }); await this.refresh(); });
    },
    async searchCatalog() {
        await this.perform(async () => {
            const found = await this.api('/context?q='+encodeURIComponent(this.catalogQuery));
            this.catalogResults = found.products;
            this.context.products = [...new Map([...this.context.products, ...found.products].map(p => [p.id,p])).values()];
        });
    },
    async requestCorrection() {
        await this.perform(async () => { this.draft = await this.api(`/${this.draft.id}/correction`, 'POST', { reason: this.correctionReason }); });
    },
    async compensate() {
        await this.perform(async () => { this.draft = await this.api(`/${this.draft.id}/compensate`, 'POST', {}); await this.refresh(); });
    },
    async approveAlias() {
        await this.perform(async () => { await this.api('/aliases', 'POST', { product_id: this.adminProduct, name: this.aliasName }); this.aliasName = ''; });
    },
    async registerAsset() {
        await this.perform(async () => { await this.api('/assets', 'POST', { product_id: this.adminProduct, code: this.assetCode, serial_number: this.assetSerial || null }); this.assetCode = ''; this.assetSerial = ''; await this.refresh(); });
    },
    async classify() {
        await this.perform(async () => {
            const res = await fetch('/inventory/operations/products/'+this.adminProduct, { method: 'PUT', headers: { Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN': document.querySelector('[data-capture-csrf]').dataset.captureCsrf }, body: JSON.stringify({ tracks_individual_assets:this.individual, requires_document_review:this.regulated, ...(this.individual ? {is_returnable:true,is_consumable:false}: {}) }) });
            const json = await res.json(); if (!res.ok) throw new Error(json.message || 'No se pudo clasificar el artículo.');
            await this.refresh();
        });
    },
    async record() {
        try {
            if (this.recording) { this.recorder.stop(); this.recording = false; return; }
            this.clearAudio();
            this.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const chunks = [];
            this.recorder = new MediaRecorder(this.stream);
            this.recorder.ondataavailable = e => chunks.push(e.data);
            this.recorder.onstop = () => {
                this.audio = new File(chunks, 'nota.webm', { type: this.recorder.mimeType });
                this.audioUrl = URL.createObjectURL(this.audio);
                this.stream.getTracks().forEach(t => t.stop());
            };
            this.recorder.start(); this.recording = true;
            setTimeout(() => { if (this.recording) { this.recorder.stop(); this.recording = false; } }, 120000);
        } catch (_) { this.error = 'No se pudo acceder al micrófono. Revisa los permisos o adjunta una nota de voz.'; }
    },
    clearAudio() { if (this.audioUrl) URL.revokeObjectURL(this.audioUrl); this.audio = null; this.audioUrl = ''; },
    destroy() { this.stream?.getTracks().forEach(t => t.stop()); this.clearAudio(); },
});
