import {ScanPresence} from './pos-scan-presence.js';

let owner = null, acquisition = Promise.resolve();
export const cameraMessage = error => ({
    DecoderLoadError: 'No se pudo cargar el lector local. Revisa la conexión o compatibilidad del navegador; puedes escribir el código manualmente.',
    NotAllowedError: 'No se pudo acceder a la cámara. Autoriza su uso en el navegador o escribe el código manualmente.',
    SecurityError: 'No se pudo acceder a la cámara. Revisa los permisos del navegador.',
    NotFoundError: 'No se encontró una cámara. Puedes escribir el código manualmente.',
    NotReadableError: 'La cámara está ocupada por otra aplicación. Ciérrala e intenta nuevamente.',
    OverconstrainedError: 'La cámara seleccionada no está disponible. Elige otra cámara.',
}[error?.name] || 'No se pudo acceder a la cámara. Intenta nuevamente o escribe el código manualmente.');

export class PosCameraScanner {
    constructor({video, root, resolve, process, state, onClose, onPause, media = navigator.mediaDevices, secure = window.isSecureContext, loadDecoder = () => import('./pos-barcode-decoder.js'), detector = globalThis.BarcodeDetector}) {
        Object.assign(this, {video, root, resolve, process, state, onClose, onPause, media, secure, loadDecoder, detector});
        this.queue = []; this.presence = new ScanPresence(); this.generation = 0; this.opened = false; this.processing = false;
        this.canvas = document.createElement('canvas');
        this.visibility = () => { if (document.visibilityState === 'hidden') this.close(); };
        this.leave = () => this.close();
        document.addEventListener('visibilitychange', this.visibility);
        window.addEventListener('pagehide', this.leave); document.addEventListener('livewire:navigating', this.leave);
        this.observer = new MutationObserver(() => { if (!root.isConnected) this.destroy(); });
        this.observer.observe(document.body, {childList: true, subtree: true});
    }
    async open(deviceId = '') {
        if (!this.opened) { owner?.close(); owner = this; this.opened = true; this.presence.reset(); }
        const mine = ++this.generation; this.releaseCamera();
        this.state({cameraActive: false, starting: true, error: '', message: 'Abriendo cámara…'});
        if (!this.secure || !this.media?.getUserMedia) {
            this.state({starting: false, error: !this.secure ? 'La cámara requiere HTTPS o localhost. Escribe el código manualmente.' : 'Este navegador no permite abrir la cámara. Escribe el código manualmente.'}); return;
        }
        try {
            // Permission prompts cannot be cancelled. Serialize requests and stop any late stream.
            const previous = acquisition;
            let settle; acquisition = new Promise(done => { settle = done; });
            let stream;
            try {
                await previous;
                if (!this.active(mine)) return;
                stream = await this.media.getUserMedia({audio: false, video: {width: {ideal: 1280}, height: {ideal: 720}, ...(deviceId ? {deviceId: {exact: deviceId}} : {facingMode: {ideal: 'environment'}})}});
            } finally { settle(); }
            if (!this.active(mine)) { stream?.getTracks().forEach(track => track.stop()); return; }
            this.stream = stream; this.video.muted = true; this.video.playsInline = true; this.video.srcObject = stream; await this.video.play();
            if (!this.active(mine)) return;
            const cameras = (await this.media.enumerateDevices().catch(() => [])).filter(device => device.kind === 'videoinput').map((device, index) => ({id: device.deviceId, label: device.label || `Cámara ${index + 1}`}));
            if (!this.active(mine)) return;
            const track = stream.getVideoTracks()[0]; this.deviceId = track?.getSettings?.().deviceId || deviceId;
            const zoom = track?.getCapabilities?.().zoom;
            this.state({zoomSupported: !!zoom && zoom.max > zoom.min, zoomMin: zoom?.min ?? 1, zoomMax: zoom?.max ?? 1, zoomStep: zoom?.step || .1, zoom: track?.getSettings?.().zoom ?? zoom?.min ?? 1});
            this.state({cameras, deviceId: track?.getSettings?.().deviceId || deviceId, torchSupported: !!track?.getCapabilities?.().torch, torchOn: false});
            this.decoder ??= await this.createDecoder();
            if (!this.active(mine)) return;
            this.state({cameraActive: true, starting: false, message: 'Apunta a un solo código dentro de la guía.', error: ''});
            this.schedule(mine);
        } catch (error) { if (this.active(mine)) { this.releaseCamera(); this.state({starting: false, cameraActive: false, error: cameraMessage(error)}); } }
    }
    active(mine) { return this.opened && mine === this.generation && this.root.isConnected; }
    async createDecoder() {
        if (this.detector?.getSupportedFormats) {
            try {
                const supported = await this.detector.getSupportedFormats();
                const formats = ['code_39', 'code_128', 'ean_13', 'ean_8', 'qr_code', 'upc_a', 'upc_e', 'data_matrix'];
                if (formats.every(format => supported.includes(format))) {
                    const native = new this.detector({formats});
                    const detectedFormats = new Map();
                    return {native: true, formatFor: code => detectedFormats.get(code) || '', detect: async canvas => {
                        const results = await native.detect(canvas); detectedFormats.clear();
                        return results.map(result => { detectedFormats.set(result.rawValue, ['ean_13', 'upc_a', 'upc_e'].includes(result.format) ? result.format : 'exact'); return result.rawValue; });
                    }};
                }
            } catch { /* A declared but unusable detector falls back to local JavaScript. */ }
        }
        return (await this.loadDecoder()).javascriptDecoder();
    }
    schedule(mine) { clearTimeout(this.timer); if (this.active(mine) && this.stream) this.timer = setTimeout(() => void this.frame(mine), 160); }
    async frame(mine) {
        if (!this.active(mine) || !this.stream) return;
        try {
            if (this.video.readyState < 2 || !this.video.videoWidth) return;
            const ratio = Math.min(1, 960 / this.video.videoWidth);
            this.canvas.width = Math.round(this.video.videoWidth * ratio); this.canvas.height = Math.round(this.video.videoHeight * ratio);
            this.canvas.getContext('2d', {willReadFrequently: true}).drawImage(this.video, 0, 0, this.canvas.width, this.canvas.height);
            let found;
            try { found = await this.decoder.detect(this.canvas); }
            catch (error) {
                if (this.decoder.native) {
                    try { this.decoder = await (await this.loadDecoder()).javascriptDecoder(); }
                    catch { this.releaseCamera(); this.state({cameraActive: false, error: 'No se pudo cargar el lector local. Revisa la conexión o escribe el código manualmente.'}); }
                    return;
                }
                this.state({error: 'No se pudo leer el código. Mejora la luz o escribe el código manualmente.'}); return;
            }
            if (!this.active(mine)) return;
            const codes = [...new Set(found.filter(code => typeof code === 'string' && code.length))];
            if (codes.length > 1) { this.presence.uncertain(); this.state({error: 'Hay varios códigos en la imagen. Apunta a uno solo.'}); return; }
            const code = this.presence.observe(codes[0] ?? null);
            if (code !== null) void this.submit(code, false, this.decoder.formatFor?.(code) || '');
        } finally { this.schedule(mine); }
    }
    async submit(code, manual = false, format = '') {
        if (!this.opened || typeof code !== 'string' || !code.length) return;
        if (this.processing) {
            if (manual) return; // A double submit is never another manual intent.
            if (this.queue.length < 8) { this.queue.push({code, format}); this.state({queued: this.queue.length}); }
            else this.state({error: 'Espera a que terminen las lecturas pendientes y vuelve a presentar este código.'});
            return;
        }
        const mine = this.generation;
        if (manual) { this.presence.held = code; this.presence.uncertain(); }
        this.processing = true; this.lookup = new AbortController();
        this.state({busy: true, error: '', message: 'Buscando el código registrado…'});
        try {
            const result = await this.resolve(code, this.lookup.signal, format);
            if (!this.active(mine)) return;
            if (result.status !== 'recognized') { this.state({error: result.message, message: 'No se agregó ningún producto.'}); return; }
            this.state({message: 'Código reconocido. Revisando el carrito…'});
            const processed = await this.process(result, () => this.active(mine), () => this.pauseCamera());
            // Pausing for a business-rule dialog keeps the same generation and presence latch.
            if (!this.active(mine)) return;
            if (processed.status === 'added') {
                this.lastCode = code; this.lastFormat = format;
                this.state({repeatAvailable: true, last: processed, message: processed.message || 'Producto agregado al carrito.', error: processed.warning || ''});
                if (!this.continuous) { this.close(); return; }
            } else this.state({error: processed.message || 'La operación requiere revisión.', message: 'No se agregó el producto.'});
            if (this.resumeCamera && !this.stream && this.opened) {
                this.resumeCamera = false; await this.open(this.deviceId || '');
                if (this.opened && this.stream) this.state(processed.status === 'added' ? {message: processed.message || 'Producto agregado al carrito.', error: processed.warning || ''} : {message: 'No se agregó el producto.', error: processed.message || 'La operación requiere revisión.'});
            }
        } catch (error) {
            if (this.active(mine) && error.name !== 'AbortError') { const hadQueued = this.queue.length > 0; this.queue = []; this.state({queued: 0, error: error.status ? error.message : 'Sin conexión al servidor. Conservamos el carrito; vuelve a intentar cuando tengas red.', message: hadQueued ? 'No se agregó el producto. Vuelve a presentar las lecturas pendientes cuando se resuelva el error.' : 'No se agregó el producto.'}); }
        } finally { this.processing = false; if (this.opened) { this.state({busy: false}); const next = this.queue.shift(); this.state({queued: this.queue.length}); if (next !== undefined) void this.submit(next.code, false, next.format); } }
    }
    pauseCamera() { this.resumeCamera = !!this.stream; this.releaseCamera(); this.state({cameraActive: false, message: 'La operación requiere revisión. Completa el diálogo del POS.'}); }
    async torch() {
        const track = this.stream?.getVideoTracks()[0]; if (!track?.getCapabilities?.().torch) return;
        try { await track.applyConstraints({advanced: [{torch: !this.torchOn}]}); this.torchOn = !this.torchOn; this.state({torchOn: this.torchOn}); }
        catch { this.state({error: 'No se pudo cambiar la linterna. Prueba con otra iluminación.'}); }
    }
    async zoom(value) {
        const track = this.stream?.getVideoTracks()[0], range = track?.getCapabilities?.().zoom;
        const zoom = Number(value);
        if (!range || !Number.isFinite(zoom) || zoom < range.min || zoom > range.max) return;
        const mine = this.generation;
        try { await track.applyConstraints({advanced: [{zoom}]}); if (this.active(mine)) this.state({zoom}); }
        catch { if (this.active(mine)) this.state({error: 'No se pudo ajustar el zoom. Acerca el producto a la guía.'}); }
    }
    repeat() { if (this.lastCode && !this.processing) return this.submit(this.lastCode, true, this.lastFormat); }
    releaseCamera() {
        clearTimeout(this.timer); this.stream?.getTracks().forEach(track => track.stop()); this.stream = null;
        this.video.pause(); this.video.srcObject = null; this.canvas.width = 0; this.canvas.height = 0; this.torchOn = false;
    }
    close() {
        if (!this.opened) return;
        this.opened = false; this.lastCode = null; this.lastFormat = null; this.queue = []; ++this.generation; this.lookup?.abort(); this.releaseCamera(); this.processing = false;
        this.onPause?.(); this.state({cameraActive: false, starting: false, busy: false, queued: 0, torchOn: false, zoomSupported: false, repeatAvailable: false});
        this.resumeCamera = false; if (owner === this) owner = null; this.onClose?.();
    }
    destroy() { try { this.close(); } finally { this.observer.disconnect(); document.removeEventListener('visibilitychange', this.visibility); window.removeEventListener('pagehide', this.leave); document.removeEventListener('livewire:navigating', this.leave); } }
}
