/** Optional POS consumer of identification results. The camera module has no cart dependency. */
export class PosScannerCart {
    constructor({context, resolve, add, afterAdd = async () => {}}) { Object.assign(this, {context, resolve, add, afterAdd}); this.results = new Map(); this.pending = null; }
    cancel() { this.request?.abort(); this.pending = null; }
    async handle(entry, active) {
        if (this.results.has(entry.id)) return {...this.results.get(entry.id), duplicate: true};
        if (this.pending || !active() || entry.cart_eligible !== true) return {status: 'blocked', message: 'Esta identificación requiere revisión; no se agregó al carrito.'};
        const context = this.context(), token = {}; this.pending = token; this.request = new AbortController();
        const current = () => active() && this.pending === token && JSON.stringify(this.context()) === JSON.stringify(context);
        try {
            const result = await this.resolve(entry, context, this.request.signal);
            if (!current()) return {status: 'cancelled', message: 'El contexto del POS cambió. Vuelve a escanear.'};
            if (result.status !== 'recognized') return result;
            if (result.identity?.product_id !== entry.identity?.product_id || result.identity?.presentation_id !== entry.identity?.presentation_id || !result.product?.price_options?.length) return {status: 'blocked', message: 'El identificador cambió. Vuelve a identificar la presentación.'};
            const added = await this.add(result, current);
            if (added?.status !== 'added') return added || {status: 'blocked', message: 'No se agregó el producto. Revisa la configuración del POS.'};
            // Record local success BEFORE optional persistence. Never replay an already applied increment.
            this.results.set(entry.id, added);
            try { await this.afterAdd(); }
            catch { added.warning = 'El producto está en el carrito; su guardado está pendiente. No vuelvas a escanearlo por este motivo.'; }
            return added;
        } catch (error) {
            return {status: error.name === 'AbortError' ? 'cancelled' : 'error', message: error.status ? error.message : 'No se pudo consultar el producto. No se realizó una incorporación automática; revisa la conexión.'};
        } finally { if (this.pending === token) this.pending = null; }
    }
}
