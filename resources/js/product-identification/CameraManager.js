let acquisition = Promise.resolve();
export class CameraManager {
    constructor(video, {media = globalThis.navigator?.mediaDevices, secure = globalThis.isSecureContext} = {}) { Object.assign(this, {video, media, secure}); this.generation = 0; }
    async start(deviceId = '') {
        this.stop(); const generation = this.generation;
        if (!this.secure || !this.media?.getUserMedia) throw new Error('La cámara requiere HTTPS o localhost y un navegador compatible. Puedes escribir el código.');
        const previous = acquisition; let settle; acquisition = new Promise(done => { settle = done; });
        let stream;
        try {
            await previous;
            if (generation !== this.generation) return null;
            stream = await this.media.getUserMedia({audio: false, video: {width: {ideal: 1920}, height: {ideal: 1080}, ...(deviceId ? {deviceId: {exact: deviceId}} : {facingMode: {ideal: 'environment'}})}});
        } finally { settle(); }
        if (generation !== this.generation) { stream?.getTracks().forEach(t => t.stop()); return null; }
        this.stream = stream; const track = stream.getVideoTracks()[0];
        this.video.srcObject = stream; this.video.muted = true; this.video.playsInline = true;
        await this.video.play();
        if (generation !== this.generation) return null;
        const capabilities = track?.getCapabilities?.() || {};
        if (capabilities.focusMode?.includes('continuous')) {
            try { await track.applyConstraints({advanced: [{focusMode: 'continuous'}]}); } catch { /* Optional focus never blocks identification. */ }
        }
        if (generation !== this.generation) return null;
        const cameras = (await (this.media.enumerateDevices?.() || Promise.resolve([])).catch(() => [])).filter(d => d.kind === 'videoinput').map((d, i) => ({id: d.deviceId, label: d.label || `Cámara ${i + 1}`}));
        if (generation !== this.generation) return null;
        const zoom = capabilities.zoom; this.torchOn = false;
        track.onended = () => this.onInterrupted?.();
        track.onmute = () => this.onInterrupted?.();
        return {cameraActive: true, cameras, deviceId: track?.getSettings?.().deviceId || deviceId, torchSupported: !!capabilities.torch, torchOn: false,
            zoomSupported: !!zoom && zoom.max > zoom.min, zoomMin: zoom?.min ?? 1, zoomMax: zoom?.max ?? 1, zoomStep: zoom?.step || .1, zoom: track?.getSettings?.().zoom ?? zoom?.min ?? 1};
    }
    async constrain(kind, value) {
        const track = this.stream?.getVideoTracks()[0], capabilities = track?.getCapabilities?.() || {};
        if (!capabilities[kind]) return false;
        if (kind === 'zoom' && (!Number.isFinite(value) || value < capabilities.zoom.min || value > capabilities.zoom.max)) return false;
        const generation = this.generation;
        await track.applyConstraints({advanced: [{[kind]: value}]});
        return generation === this.generation;
    }
    stop() {
        ++this.generation;
        this.stream?.getTracks().forEach(track => { track.onended = null; track.onmute = null; track.stop(); }); this.stream = null;
        this.video.pause(); this.video.srcObject = null;
    }
}
