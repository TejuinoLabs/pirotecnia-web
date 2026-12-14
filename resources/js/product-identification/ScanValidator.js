export const identificationDefaults = Object.freeze({stableDetectionMs: 400, minimumMatchingObservations: 3, sameCodeRearmAbsenceMs: 500, removalObservations: 3});
export class ScanValidator {
    constructor(config = {}) {
        this.config = {...identificationDefaults, ...config};
        for (const key of Object.keys(identificationDefaults)) if (!Number.isFinite(this.config[key]) || this.config[key] < identificationDefaults[key]) throw new RangeError(`Configuración inválida: ${key}`);
        this.reset();
    }
    reset() { this.accepted = new Map(); this.candidate = null; }
    uncertain() { this.candidate = null; for (const held of this.accepted.values()) { held.since = null; held.misses = 0; } }
    observe(candidates, now) {
        // Only successful decoding frames are evidence of absence. Exceptions call uncertain().
        if (candidates.length > 1 || candidates.some(c => !c.eligible)) { this.uncertain(); return {state: 'AMBIGUOUS_CODE', progress: 0}; }
        const code = candidates[0]?.code ?? null;
        for (const [identity, held] of this.accepted) {
            if (identity === code) { held.since = null; held.misses = 0; }
            else { held.since ??= now; held.misses++; if (held.misses >= this.config.removalObservations && now - held.since >= this.config.sameCodeRearmAbsenceMs) this.accepted.delete(identity); }
        }
        if (code === null) { this.candidate = null; return {state: 'SEARCHING', progress: 0}; }
        if (this.accepted.has(code)) { this.candidate = null; return {state: 'WAITING_FOR_CODE_REMOVAL', progress: 0}; }
        if (typeof code !== 'string' || !code.length || code.length > 255 || /[\u0000-\u001f]/.test(code)) { this.candidate = null; return {state: 'ERROR', progress: 0}; }
        if (this.candidate?.code !== code) this.candidate = {code, since: now, hits: 0};
        const candidate = this.candidate; candidate.hits++;
        const progress = Math.min(1, (now - candidate.since) / this.config.stableDetectionMs, candidate.hits / this.config.minimumMatchingObservations);
        if (progress < 1) return {state: 'VALIDATING_STABILITY', progress};
        this.accepted.set(code, {since: null, misses: 0}); this.candidate = null;
        return {state: 'CANDIDATE_DETECTED', progress: 1, code, format: candidates[0].format};
    }
}
