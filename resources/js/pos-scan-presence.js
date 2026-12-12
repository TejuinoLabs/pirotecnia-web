// A held barcode is one physical presentation, regardless of how many frames decode it.
export class ScanPresence {
    constructor({blankFrames = 3, removalMs = 450, stableFrames = 2} = {}) {
        Object.assign(this, {blankFrames, removalMs, stableFrames}); this.reset();
    }
    reset() { this.held = null; this.candidate = null; this.hits = 0; this.absent = 0; this.absentSince = null; }
    observe(code, now = performance.now()) {
        if (code === null) {
            this.candidate = null; this.hits = 0;
            this.absentSince ??= now;
            if (++this.absent >= this.blankFrames && now - this.absentSince >= this.removalMs) this.held = null;
            return null;
        }
        this.absent = 0; this.absentSince = null;
        if (typeof code !== 'string' || !code.length || code === this.held) return null;
        if (this.candidate !== code) { this.candidate = code; this.hits = 1; } else this.hits++;
        if (this.hits < this.stableFrames) return null;
        this.held = code; this.candidate = null; this.hits = 0;
        return code;
    }
    uncertain() { this.absent = 0; this.absentSince = null; this.candidate = null; this.hits = 0; }
}
