export function requestDeliveryWorkspace({requestId, initial}) {
    return {
        requestId, state: initial, selected: '', form: {}, editing: false, dirty: false, saving: false,
        error: '', notice: '', pending: null, errorStatus: null, capturedRevision: null,
        generation: 0, stopped: false, historyLoading: false,
        init() { this.reset(); },
        signature(state) { return (state?.shipments || []).map(s => `${s.uuid}:${s.revision}`).join('|'); },
        syncRequest(id, data) {
            if (this.requestId !== id) {
                ++this.generation;
                this.requestId = id; this.state = data; this.pending = null; this.selected = ''; this.editing = false; this.saving = false;
                this.error = ''; this.notice = ''; this.reset();
                return;
            }
            if (!this.dirty && !this.pending && this.signature(data) !== this.signature(this.state)) {
                ++this.generation;
                this.state = data; this.reset();
            }
        },
        localInput(value) {
            return value ? new Intl.DateTimeFormat('sv-SE', {timeZone: 'America/Mexico_City', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false}).format(new Date(value)).replace(' ', 'T') : '';
        },
        nowInput() { return this.localInput(new Date()); },
        current() { return this.state?.shipments?.find(s => s.uuid === this.selected) || null; },
        markDirty() { this.dirty = true; this.$dispatch?.('delivery-dirty', true); },
        reset() {
            const current = this.current();
            this.capturedRevision = current?.revision ?? null;
            this.form = {
                action: current ? (current.allowed_transitions?.length ? 'status' : 'details') : 'create',
                status: current?.allowed_transitions?.[0] || '', occurred_at: this.nowInput(),
                responsible_label: current?.responsible_label || '', carrier: current?.carrier || '', tracking_number: current?.tracking_number || '', tracking_url: current?.tracking_url || '',
                estimated_from: this.localInput(current?.estimated_from), estimated_until: this.localInput(current?.estimated_until),
                customer_note: current?.customer_note || '', internal_note: current?.internal_note || '', reason: '',
                items: (this.state?.items || []).map(line => ({...line, quantity: current ? (current.items.find(i => i.presentation_id === line.presentation_id)?.quantity || 0) : line.unallocated})),
            };
            this.dirty = false; this.$dispatch?.('delivery-dirty', false);
        },
        choose(uuid) {
            if (this.pending || this.dirty && !window.confirm('Hay una captura de entrega sin guardar. ¿Quieres cambiar de entrega?')) return;
            this.selected = uuid; this.editing = true; this.error = ''; this.reset();
        },
        label(status) {
            return {pending: 'Pendiente de preparación', preparing: 'En preparación', ready: this.current()?.mode === 'pickup' ? 'Listo para recoger' : 'Listo para enviar', sent: 'Enviado', in_transit: 'En tránsito', out_for_delivery: 'En reparto', delivered: 'Entregado', incident: 'Incidencia', returned: 'Devuelto', collected: 'Recogido'}[status] || status;
        },
        async api(path, method = 'GET', body) {
            const response = await fetch(path, {method, credentials: 'same-origin', headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || ''}, ...(body ? {body: JSON.stringify(body)} : {})});
            let json;
            try { json = await response.json(); } catch { throw Error('No se recibió una respuesta válida. Conservamos la captura.'); }
            if (!response.ok) {
                const error = Error(Object.values(json.errors || {}).flat().join(' ') || json.message || 'No se pudo guardar la entrega.');
                error.status = response.status;
                throw error;
            }
            return json.data;
        },
        endpoint() { return '/inventory/operations/cashier/public-requests/' + this.requestId + '/shipments'; },
        async refresh() {
            if (this.saving) return;
            const generation = ++this.generation;
            try {
                const data = await this.api(this.endpoint());
                if (this.stopped || generation !== this.generation) return;
                this.state = data;
                this.notice = this.dirty ? 'Información actualizada. Tu captura conserva su versión original; revisa los cambios antes de guardar.' : '';
                if (!this.dirty && !this.pending) this.reset();
            } catch (error) { if (!this.stopped && generation === this.generation) this.error = error.message; }
        },
        async olderHistory() {
            if (!this.state?.history_before || this.historyLoading) return;
            const requestId = this.requestId;
            this.historyLoading = true;
            try {
                const page = await this.api(this.endpoint() + '?before_event_id=' + this.state.history_before);
                if (this.stopped || requestId !== this.requestId) return;
                for (const shipment of this.state.shipments) {
                    const older = page.shipments.find(row => row.uuid === shipment.uuid);
                    const seen = new Set(shipment.history.map(row => row.id));
                    shipment.history.push(...(older?.history || []).filter(row => !seen.has(row.id)));
                }
                this.state.history_before = page.history_before;
            } catch (error) { this.error = error.message; } finally { this.historyLoading = false; }
        },
        async save() {
            if (this.saving) return;
            if (!this.pending) {
                const current = this.current();
                const body = {...this.form, operation_id: crypto.randomUUID(), ...(current ? {revision: this.capturedRevision} : {})};
                body.items = body.items.filter(i => Number(i.quantity) > 0).map(i => ({presentation_id: i.presentation_id, quantity: Number(i.quantity)}));
                if (!['create', 'reprepare'].includes(body.action)) delete body.items;
                if (!['status', 'correction'].includes(body.action)) delete body.status;
                for (const key of ['tracking_url', 'estimated_from', 'estimated_until', 'carrier', 'tracking_number', 'responsible_label', 'customer_note', 'internal_note', 'reason']) if (body[key] === '') body[key] = null;
                this.pending = {path: this.endpoint() + (current ? '/' + current.uuid : ''), body};
                this.markDirty();
            }
            const generation = ++this.generation;
            this.saving = true; this.error = ''; this.errorStatus = null;
            try {
                const data = await this.api(this.pending.path, 'POST', this.pending.body);
                if (this.stopped || generation !== this.generation) return;
                this.state = data; this.pending = null; this.editing = false;
                this.notice = 'Actualización guardada. No se generaron movimientos adicionales de inventario.';
                this.$dispatch?.('delivery-updated', {requestId: this.requestId, data: this.state});
                this.reset();
            } catch (error) {
                if (this.stopped || generation !== this.generation) return;
                this.errorStatus = error.status || null;
                this.error = error instanceof TypeError ? 'No se pudo conectar. Conservamos la operación para reintentar sin duplicarla.' : error.message;
                if (error.status === 409) {
                    try {
                        const latest = await this.api(this.endpoint());
                        if (!this.stopped && generation === this.generation) this.state = latest;
                    } catch { /* Keep the captured version until availability is restored. */ }
                }
            } finally { if (!this.stopped && generation === this.generation) this.saving = false; }
        },
        reviewPending() {
            if (this.saving || !this.errorStatus || this.errorStatus >= 500) return;
            this.pending = null;
            this.capturedRevision = this.current()?.revision ?? null;
            this.notice = 'Conservamos tus campos sobre la versión que acabas de consultar. Compara el estado y el contenido antes de guardar otra operación.';
        },
        destroy() { this.stopped = true; ++this.generation; },
    };
}
if (typeof window !== 'undefined') window.requestDeliveryWorkspace = requestDeliveryWorkspace;
