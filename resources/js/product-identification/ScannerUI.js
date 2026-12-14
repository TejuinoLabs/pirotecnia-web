import {CameraManager} from './CameraManager.js';
import {QRCodeDecoder} from './QRCodeDecoder.js';
import {RegionOfInterest} from './RegionOfInterest.js';
import {ProductResolver} from './ProductResolver.js';
import {ScanSession} from './ScanSession.js';
import {cameraMessage} from './cameraMessage.js';
let owner;
export class ScannerUI {
    constructor({video, guide, root, resolve, state, feedback, onClose, camera, decoder, config}) {
        Object.assign(this, {video, root, state, onClose}); this.camera = camera || new CameraManager(video); this.decoder = decoder || new QRCodeDecoder();
        this.roi = new RegionOfInterest(video, guide); this.canvas = document.createElement('canvas'); this.frameInFlight = false;
        this.session = new ScanSession({resolver: new ProductResolver(resolve), state, feedback, config});
        this.leave = () => this.close(); this.hidden = () => { if (document.visibilityState === 'hidden') this.pause(); };
        this.camera.onInterrupted = () => this.pause();
        document.addEventListener('visibilitychange', this.hidden); window.addEventListener('pagehide', this.leave); document.addEventListener('livewire:navigating', this.leave);
        this.observer = new MutationObserver(() => { if (!root.isConnected) this.destroy(); }); this.observer.observe(document.body, {childList: true, subtree: true});
    }
    async open(deviceId = '') {
        owner?.pause(); owner = this; clearTimeout(this.timer);
        if (!this.opened) { this.opened = true; this.session.start(); } else this.session.resume();
        const generation = this.session.generation;
        this.state({starting: true, error: '', cameraActive: false, torchSupported: false, zoomSupported: false});
        try {
            const capabilities = await this.camera.start(deviceId);
            if (!capabilities || !this.active(generation)) return;
            this.state(capabilities); if (this.session.machine.state === 'INITIALIZING_CAMERA') this.session.ready(); this.state({starting: false}); this.schedule();
        } catch (error) { if (this.active(generation)) { this.camera.stop(); if (this.session.machine.state === 'INITIALIZING_CAMERA') this.session.machine.move('ERROR'); this.state({starting: false, cameraActive: false, error: error.name === 'Error' ? error.message : cameraMessage(error)}); } }
    }
    active(generation) { return this.opened && this.session.opened && generation === this.session.generation && this.root.isConnected; }
    schedule() { clearTimeout(this.timer); if (this.opened && this.camera.stream && this.session.opened) this.timer = setTimeout(() => void this.frame(), 120); }
    async frame() {
        if (this.frameInFlight) { this.schedule(); return; }
        const generation = this.session.generation;
        if (!this.active(generation)) return;
        this.frameInFlight = true;
        try {
            if (this.session.pending || this.session.machine.state === 'AWAITING_REVIEW' || this.video.readyState < 2) return;
            const size = this.roi.crop(this.canvas); if (!size) { this.session.failedFrame(); return; }
            const geometry = `${this.video.videoWidth}:${this.video.videoHeight}:${size.width}:${size.height}`;
            const results = await this.decoder.detect(this.canvas);
            const current = RegionOfInterest.source({width: this.video.videoWidth, height: this.video.videoHeight, viewport: this.video.getBoundingClientRect(), guide: this.roi.guide.getBoundingClientRect()});
            if (!this.active(generation)) return;
            // A rotation/resize during async decoding invalidates the entire observation.
            if (!current || geometry !== `${this.video.videoWidth}:${this.video.videoHeight}:${Math.round(current.width)}:${Math.round(current.height)}` || (this.geometry && geometry !== this.geometry)) { this.geometry = geometry; this.session.failedFrame(); return; }
            this.geometry = geometry; await this.session.observe(results, size);
        } catch (error) { if (this.active(generation)) { this.session.failedFrame(); this.session.machine.move('ERROR'); if (error.name === 'DecoderLoadError') { this.camera.stop(); this.state({cameraActive: false}); } this.state({error: error.name === 'DecoderLoadError' ? cameraMessage(error) : 'No se pudo analizar la imagen. Mejora la luz o usa la búsqueda manual.'}); } }
        finally { this.frameInFlight = false; this.schedule(); }
    }
    submit(code) { return this.session.identify(code); }
    review(outcome) { this.session.review(outcome); }
    pause() { clearTimeout(this.timer); this.camera.stop(); this.session.pause(); this.state({cameraActive: false, starting: false, torchOn: false}); }
    async torch() { try { const value = !this.camera.torchOn; if (await this.camera.constrain('torch', value)) { this.camera.torchOn = value; this.state({torchOn: value}); } } catch { this.state({error: 'No se pudo cambiar la linterna.'}); } }
    async zoom(value) { try { if (await this.camera.constrain('zoom', Number(value))) { this.session.failedFrame(); this.state({zoom: Number(value)}); } } catch { this.state({error: 'No se pudo cambiar el acercamiento.'}); } }
    close() { if (!this.opened) return; clearTimeout(this.timer); this.opened = false; this.session.close(); this.camera.stop(); this.state({cameraActive: false, starting: false, busy: false}); if (owner === this) owner = null; this.onClose?.(); }
    destroy() { this.close(); this.observer.disconnect(); document.removeEventListener('visibilitychange', this.hidden); window.removeEventListener('pagehide', this.leave); document.removeEventListener('livewire:navigating', this.leave); }
}
