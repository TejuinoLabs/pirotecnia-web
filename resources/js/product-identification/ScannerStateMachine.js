const observationStates = ['SEARCHING', 'VALIDATING_STABILITY', 'WAITING_FOR_CODE_REMOVAL', 'AMBIGUOUS_CODE', 'ERROR', 'CANDIDATE_DETECTED'];
const transitions = {
    IDLE: ['INITIALIZING_CAMERA', 'RESOLVING_PRODUCT', 'CLOSED'], CLOSED: ['INITIALIZING_CAMERA', 'RESOLVING_PRODUCT'],
    INITIALIZING_CAMERA: ['SEARCHING', 'ERROR', 'AWAITING_REVIEW', 'RESOLVING_PRODUCT'],
    ...Object.fromEntries(observationStates.map(state => [state, [...observationStates, 'RESOLVING_PRODUCT']])),
    RESOLVING_PRODUCT: ['AWAITING_REVIEW', 'SUCCESS', 'ERROR'], AWAITING_REVIEW: ['SUCCESS', 'SEARCHING'],
    SUCCESS: ['SEARCHING', 'RESOLVING_PRODUCT'], PAUSED: ['INITIALIZING_CAMERA', 'RESOLVING_PRODUCT'],
};
export class ScannerStateMachine {
    constructor(onChange = () => {}) { this.state = 'IDLE'; this.onChange = onChange; }
    move(next) {
        if (next === this.state) return;
        if (!['CLOSED', 'PAUSED', 'INITIALIZING_CAMERA'].includes(next) && !transitions[this.state]?.includes(next)) throw new Error(`Transición de escáner inválida: ${this.state} → ${next}`);
        this.state = next; this.onChange(next);
    }
}
