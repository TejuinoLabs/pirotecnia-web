export class QRCodeDecoder {
    constructor({native = globalThis.BarcodeDetector, loadFallback = () => import('../pos-barcode-decoder.js')} = {}) { Object.assign(this, {native, loadFallback}); this.busy = false; }
    async initialize() {
        const formats = ['qr_code', 'code_39', 'code_128', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'data_matrix'];
        try {
            if (this.native) {
                const supported = await this.native.getSupportedFormats();
                if (formats.every(f => supported.includes(f))) this.reader = new this.native({formats});
            }
        } catch { this.reader = null; }
        if (!this.reader) await this.fallback();
    }
    async fallback() { this.reader = await (await this.loadFallback()).javascriptDecoder(); this.usingFallback = true; }
    async detect(canvas) {
        if (this.busy) throw new Error('Ya hay una imagen en análisis.');
        this.busy = true;
        try {
            if (!this.reader) await this.initialize();
            if (this.usingFallback) return await this.reader.detectCandidates(canvas);
            try { return (await this.reader.detect(canvas)).map(r => ({code: r.rawValue, symbology: r.format, format: ['ean_13', 'upc_a', 'upc_e'].includes(r.format) ? r.format : 'exact', points: r.cornerPoints})); }
            catch { await this.fallback(); return await this.reader.detectCandidates(canvas); }
        } finally { this.busy = false; }
    }
}
