export function paymentIntegrationUi(user, environment) {
    const storageKey = `psr.payment-labels.${user}.${environment}`;
    return {
        aliases: {},
        accountFilter: '',
        notice: '',
        confirmation: { title: '', description: '', action: '' },
        confirmationForm: null,
        confirmedForm: null,
        init() {
            try {
                const saved = JSON.parse(localStorage.getItem(storageKey) || '{}');
                this.aliases = saved && typeof saved === 'object' && !Array.isArray(saved) ? saved : {};
            } catch { this.aliases = {}; }
        },
        alias(kind, id, fallback) {
            const value = this.aliases[`${kind}:${id}`];
            return typeof value === 'string' && value.trim() ? value : fallback;
        },
        saveAlias(kind, id, value) {
            this.aliases[`${kind}:${id}`] = value.trim().slice(0, 80);
            try {
                localStorage.setItem(storageKey, JSON.stringify(this.aliases));
                this.notice = 'Nombre guardado en este navegador.';
            } catch { this.notice = 'El navegador no pudo guardar el nombre. Se conservará mientras esta página siga abierta.'; }
        },
        confirmAction(event, title, description, action) {
            if (this.confirmedForm === event.target) {
                this.confirmedForm = null;
                return;
            }
            event.preventDefault();
            this.confirmationForm = event.target;
            this.confirmation = { title, description, action };
            this.$refs.confirmation.showModal();
        },
        cancelConfirmation() {
            this.$refs.confirmation.close();
            this.confirmationForm = null;
        },
        submitConfirmation() {
            const form = this.confirmationForm;
            this.$refs.confirmation.close();
            this.confirmationForm = null;
            if (!form?.isConnected) return;
            this.confirmedForm = form;
            form.requestSubmit();
        },
    };
}
if (typeof window !== 'undefined') window.paymentIntegrationUi = paymentIntegrationUi;
