export const posOperations = () => ({
    operationsState: null, operationCuts: [], operationApprovals: [], operationPayments: [], operationNeeds: [],
    operationRegister: '', operationOpening: '0.00', operationCounted: '', operationLocation: '', operationName: '',
    operationStatus(status) { return {open:'Abierto', closed:'Cerrado', validated:'Validado'}[status] || status; },
    async loadOperations() {
        const [state, cuts, approvals, payments] = await Promise.all([this.api('/operations'), this.api('/shifts'), this.api('/authorizations'), this.api('/payments/pending')]);
        this.operationsState = state.data; this.operationCuts = cuts.data.shifts; this.operationApprovals = approvals.data.requests; this.operationPayments = payments.data.payments;
        if (this.draftUuid && this.draftCreated && !this.draftClosed) {
            const draft = (await this.api('/drafts/' + this.draftUuid)).data;
            this.operationNeeds = draft.required_authorizations || [];
        } else this.operationNeeds = [];
    },
    async openOperations() {
        await this.run(async () => { if (this.canRecord && this.form.items.length) await this.flushDraft(true); await this.loadOperations(); this.showDialog('operationsDialog'); });
    },
    async operationCommand(path, body) { await this.run(async () => { await this.api(path, 'POST', body); await this.loadOperations(); }); },
    async requestOperationPermission(permission) {
        const reason = window.prompt('Motivo de la autorización (mínimo 5 caracteres)');
        if (!reason || reason.trim().length < 5) return;
        await this.run(async () => { await this.flushDraft(true); await this.api('/drafts/' + this.draftUuid + '/authorizations', 'POST', {uuid: crypto.randomUUID(), permission, reason}); await this.loadOperations(); });
    },
    async reviewOperation(id, decision) {
        const reason = window.prompt('Motivo de la decisión (mínimo 5 caracteres)');
        if (!reason || reason.trim().length < 5) return;
        await this.operationCommand('/authorizations/' + id, {decision, reason});
    },
    async approveReportedPayment(operation) {
        const reason = window.prompt('Motivo de la validación independiente (mínimo 5 caracteres)');
        if (reason && reason.trim().length >= 5) await this.operationCommand('/payments/' + operation + '/approve', {reason});
    },
    async reviewCut(id, action) {
        const reason = window.prompt('Motivo de la revisión del corte (mínimo 5 caracteres)');
        if (!reason || reason.trim().length < 5) return;
        await this.operationCommand('/shifts/' + id + '/review', {action, reason});
    },
});
