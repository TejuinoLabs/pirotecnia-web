import {ScanValidator} from './ScanValidator.js';
import {ScannerStateMachine} from './ScannerStateMachine.js';
import {RegionOfInterest} from './RegionOfInterest.js';
const messages = {
    SEARCHING: 'Centra un código completo dentro de la guía.', VALIDATING_STABILITY: 'Mantén el código estable…',
    WAITING_FOR_CODE_REMOVAL: 'Código ya identificado. Retíralo de la guía antes de repetir.',
    AMBIGUOUS_CODE: 'Hay varios códigos o un código incompleto. Centra solamente uno.',
    ERROR: 'No se pudo identificar. Revisa el código o inténtalo manualmente.',
    RESOLVING_PRODUCT: 'Consultando el identificador registrado…', AWAITING_REVIEW: 'Identificado. Revisa físicamente el producto y su presentación.',
    SUCCESS: 'Identificación revisada. No se modificó el inventario ni se inició una transacción.',
    INITIALIZING_CAMERA: 'Abriendo cámara…', PAUSED: 'Cámara detenida. Actívala para continuar.', CLOSED: 'Sesión cerrada.',
};
export class ScanSession {
    constructor({resolver, state = () => {}, feedback = () => {}, config, now = () => performance.now()}) {
        Object.assign(this, {resolver, state, feedback, now}); this.validator = new ScanValidator(config);
        this.machine = new ScannerStateMachine(status => state({status, message: messages[status] || '', progress: 0}));
        this.generation = 0; this.history = []; this.sequence = 0; this.pending = null; this.opened = false;
    }
    start() { this.cancel(); this.opened = true; this.validator.reset(); this.history = []; this.state({history: [], last: null, error: '', busy: false, reviewPending: false}); this.machine.move('INITIALIZING_CAMERA'); }
    cancel() { ++this.generation; this.request?.abort(); this.pending = null; this.opened = false; this.validator.uncertain(); }
    pause() { this.cancel(); this.machine.move('PAUSED'); this.state({busy: false, reviewPending: false}); }
    resume() { ++this.generation; this.request?.abort(); this.pending = null; this.opened = true; this.validator.uncertain(); this.state({busy: false, reviewPending: false}); this.machine.move('INITIALIZING_CAMERA'); }
    ready() { if (this.opened) { const reviewPending = this.history[0]?.review === 'pending'; this.machine.move(reviewPending ? 'AWAITING_REVIEW' : 'SEARCHING'); this.state({reviewPending}); } }
    close() { this.cancel(); this.machine.move('CLOSED'); this.state({busy: false, reviewPending: false}); }
    failedFrame() { this.validator.uncertain(); }
    async observe(results, size) {
        if (!this.opened || this.pending || this.machine.state === 'AWAITING_REVIEW') return;
        const candidates = results.map(c => ({...c, eligible: RegionOfInterest.inside(c, size)}));
        const result = this.validator.observe(candidates, this.now());
        this.machine.move(result.state); this.state({progress: result.progress, error: ''});
        if (result.code !== undefined) await this.identify(result.code, result.format);
    }
    async identify(code, format = 'exact') {
        if (!this.opened || this.pending || this.machine.state === 'AWAITING_REVIEW') return;
        const generation = this.generation, token = {}; this.pending = token; this.request = new AbortController();
        this.machine.move('RESOLVING_PRODUCT'); this.state({busy: true, error: ''});
        // Manual identification also latches this exact string, without interpreting numeric values.
        this.validator.accepted.set(code, {since: null, misses: 0}); this.validator.candidate = null;
        try {
            const result = await this.resolver.resolve(code, this.request.signal, format);
            if (!this.opened || generation !== this.generation) return;
            if (result.status !== 'recognized') { this.machine.move('ERROR'); this.state({error: result.message || 'Código no registrado. No se creará ningún producto.'}); return; }
            const entry = {id: globalThis.crypto?.randomUUID?.() || `${Date.now()}-${++this.sequence}`, code, ...result.product,
                scanFormat: format, identity: result.identity, timestamp: new Date().toISOString(), review: 'pending'};
            this.history = [entry, ...this.history].slice(0, 100);
            this.machine.move('AWAITING_REVIEW'); this.state({last: entry, history: this.history.slice(), reviewPending: true}); this.feedback('identified');
        } catch (error) {
            if (generation === this.generation && this.opened && error.name !== 'AbortError') { this.machine.move('ERROR'); this.state({error: error.message || 'No se pudo consultar el producto. Revisa la conexión.'}); }
        } finally { if (this.pending === token) { this.pending = null; this.state({busy: false}); } }
    }
    review(outcome) {
        if (this.machine.state !== 'AWAITING_REVIEW' || !['verified', 'not_found', 'rejected', 'identified'].includes(outcome)) return;
        const entry = this.history[0]; entry.review = outcome; entry.reviewedAt = new Date().toISOString();
        this.state({last: {...entry}, history: this.history.map(e => ({...e})), reviewPending: false});
        this.machine.move('SUCCESS'); this.machine.move('SEARCHING');
    }
}
