import {accessHeaders,requestAccessRefresh} from './access-context.js';
const copy = value => JSON.parse(JSON.stringify(value));
const reserved = ['platform.admin', 'system.setup', 'mobile.protocol.manage'];

export function authorizationPanel() {
    return {
        base: '/inventory/operations/authorization', busy: false, loading: false, error: '', statusMessage: '', data: null,
        q: '', filterStatus: '', page: 1, loadSequence: 0, user: null, role: null, review: null, pending: null, roleReview: null,
        selectedRoleIds: [], inspectedRoleId: '',
        consolidation: {source_id: '', target_id: '', classification: 'uncertain', identity_evidence: ''}, consolidationResult: null,
        async api(path = '', method = 'GET', body) {
            const response = await fetch(this.base + path, {method, headers: {...accessHeaders(), Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('[data-authorization-csrf]').dataset.authorizationCsrf}, body: body ? JSON.stringify(body) : undefined});
            requestAccessRefresh(response.status);
            const json = await response.json();
            if (!response.ok) {
                const error = Error(Object.values(json.errors || {}).flat().join(' ') || json.message || 'No se pudo completar la operación.');
                error.status = response.status;
                throw error;
            }
            return json.data;
        },
        async run(action) {
            if (this.busy) return;
            this.busy = true; this.error = '';
            try { await action(); } catch (error) { this.error = error.message; } finally { this.busy = false; }
        },
        init() { return this.run(() => this.load()); },
        async load() {
            const sequence = ++this.loadSequence; this.loading = true;
            try {
                const data = await this.api(`?q=${encodeURIComponent(this.q)}&status=${this.filterStatus}&page=${this.page}`);
                if (sequence === this.loadSequence) this.data = data;
            } finally { if (sequence === this.loadSequence) this.loading = false; }
        },
        async search() { this.page = 1; try { await this.load(); } catch (error) { this.error = error.message; } },
        modules() { return [...new Set(this.data.permissions.map(permission => permission.module))].sort(); },
        async editUser(summary) {
            await this.run(async () => {
                const value = summary ? await this.api(`/users/${summary.id}`) : {name: '', email: '', phone: '', status: 'inactive', employee_id: null, client_id: null, assignments: [], denials: [], invitations: [], authorization_version: 1};
                this.role = null; this.review = null; this.pending = null;
                this.selectedRoleIds = [];
                this.user = {...copy(value), password: '', reason: '', grants: [], revoke: [], activate_scoped: !summary, activate_on_accept: false};
                this.$nextTick?.(() => document.querySelector('#access-name')?.focus());
            });
        },
        closeUser() { if (!this.pending) { this.user = null; this.review = null; } },
        invalidateReview() { if (!this.pending) this.review = null; },
        chooseEmployee() {
            const employee = this.data.employees.find(value => value.id === Number(this.user.employee_id));
            if (!employee) return;
            if (employee.user_id && employee.user_id !== this.user.id) {
                this.user.employee_id = null;
                this.error = 'Ese empleado ya tiene cuenta. Búscala en el listado para editarla; no crees otra identidad.';
                return;
            }
            if (!this.user.id) for (const field of ['name', 'email', 'phone']) if (!this.user[field]) this.user[field] = employee[field] || '';
        },
        chooseCustomer() {
            const customer = this.data.customers.find(value => value.id === Number(this.user.client_id));
            if (customer && !this.user.id) for (const field of ['name', 'email', 'phone']) if (!this.user[field]) this.user[field] = customer[field] || '';
        },
        assignableRoles() { return this.data.roles.filter(role => role.active && (this.data.is_root || !role.grant_permissions.some(permission => reserved.includes(permission)))); },
        addSelectedRoles() {
            if (!this.data.can_assign || this.busy || this.pending) return;
            const allowed = new Set(this.assignableRoles().map(role => Number(role.id)));
            const selected = new Set(this.selectedRoleIds.map(Number));
            for (const id of selected) {
                if (!allowed.has(id) || this.user.grants.some(grant => grant.kind === 'role' && Number(grant.role_id) === id)) continue;
                if (this.user.assignments.some(grant => grant.kind === 'role' && Number(grant.role_id) === id && grant.valid_now && grant.scope_type === 'global' && !this.willRevoke(grant))) continue;
                this.addGrant('role');
                this.user.grants[this.user.grants.length - 1].role_id = id;
            }
            this.selectedRoleIds = [];
        },
        inspectedRole() { return this.data.roles.find(role => Number(role.id) === Number(this.inspectedRoleId)); },
        inspectedPermissions() {
            const permissions = new Set(this.inspectedRole()?.grant_permissions || []);
            return this.data.permissions.filter(permission => permissions.has(permission.name));
        },
        addGrant(kind) {
            this.invalidateReview();
            this.user.grants.push({request_id: crypto.randomUUID(), kind, role_id: '', permission: '', scope_type: 'global', scope_id: null, starts_at: '', expires_at: '', has_discount: false, discount_percent: 0, has_amount: false, amount: 0});
        },
        resources(type) {
            if (type === 'event') return (this.data.events || []).map(event => ({id: event.id, name: `Evento #${event.id} · ${event.client_name}`}));
            if (type === 'commercial_account') return this.data.accounts || [];
            return this.data.locations || [];
        },
        scopeLabel(assignment) {
            if (assignment.scope_type === 'global') return 'Global';
            const names = {warehouse: 'Almacén', sale_location: 'Punto de venta', event: 'Evento', commercial_account: 'Cuenta comercial'};
            const resource = this.resources(assignment.scope_type).find(resource => resource.id === Number(assignment.scope_id));
            return `${names[assignment.scope_type]} · ${resource?.name || '#' + assignment.scope_id}`;
        },
        limitsLabel(limits) {
            return Object.entries(limits || {}).map(([key, value]) => key === 'discount_bps' ? `Descuento máximo ${value / 100}%` : key === 'amount_cents' ? `Importe máximo $${(value / 100).toFixed(2)}` : `${key}: ${value}`).join(' · ') || 'Sin límites adicionales';
        },
        dateLabel(value) { if (!value) return 'Sin vencimiento'; return new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z').toLocaleString('es-MX'); },
        toggleRevoke(assignment) {
            this.invalidateReview();
            const index = this.user.revoke.findIndex(value => value.id === assignment.id && value.kind === assignment.kind);
            if (index >= 0) this.user.revoke.splice(index, 1); else this.user.revoke.push({kind: assignment.kind, id: assignment.id});
        },
        willRevoke(assignment) { return this.user.revoke.some(value => value.id === assignment.id && value.kind === assignment.kind); },
        payload() {
            const user = this.user;
            const result = {name: user.name, email: user.email, phone: user.phone, status: user.status, employee_id: user.employee_id ? Number(user.employee_id) : null, reason: user.reason};
            if (user.password) result.password = user.password;
            if (this.data.can_link_customers) result.client_id = user.client_id ? Number(user.client_id) : null;
            if (this.data.can_assign) {
                result.denials = [...user.denials]; result.activate_scoped = user.activate_scoped;
                result.revoke = copy(user.revoke);
                result.grants = user.grants.map(grant => {
                    const limits = {};
                    if (grant.has_discount) limits.discount_bps = Math.round(Number(grant.discount_percent) * 100);
                    if (grant.has_amount) limits.amount_cents = Math.round(Number(grant.amount) * 100);
                    return {kind: grant.kind, ...(grant.kind === 'role' ? {role_id: Number(grant.role_id)} : {permission: grant.permission}), scope_type: grant.scope_type, scope_id: grant.scope_type === 'global' ? null : Number(grant.scope_id),
                        limits, starts_at: grant.starts_at ? new Date(grant.starts_at).toISOString() : null, expires_at: grant.expires_at ? new Date(grant.expires_at).toISOString() : null, request_id: grant.request_id};
                });
            }
            return result;
        },
        userAccessPath() { return this.user.id ? `/users/${this.user.id}/access` : '/access'; },
        async previewUser() {
            await this.run(async () => {
                const payload = this.payload();
                const review = await this.api(this.userAccessPath() + '/preview', 'POST', payload);
                this.review = {...review, payload: copy(payload)};
                this.$nextTick?.(() => document.querySelector('#access-review')?.focus());
            });
        },
        async saveUser() {
            if (!this.review && !this.pending) return;
            await this.run(async () => {
                this.pending ||= {path: this.userAccessPath(), method: this.user.id ? 'PUT' : 'POST', payload: {...copy(this.review.payload), review_token: this.review.review_token}};
                try {
                    const result = await this.api(this.pending.path, this.pending.method, this.pending.payload);
                    this.pending = null; this.review = null; this.user = null;
                    this.statusMessage = `Accesos de la cuenta #${result.id} guardados. Se conservaron sus operaciones e historial.`;
                    await this.load();
                } catch (error) {
                    if (error.status && error.status < 500) { this.pending = null; this.review = null; }
                    else error.message = 'No se pudo confirmar el guardado. Reintenta la misma operación antes de editar. ' + error.message;
                    throw error;
                }
            });
        },
        async invite() {
            await this.run(async () => {
                await this.api(`/users/${this.user.id}/invitations`, 'POST', {reason: this.user.reason, activate_on_accept: this.user.activate_on_accept});
                this.user.invitations = (await this.api(`/users/${this.user.id}`)).invitations;
                this.statusMessage = 'Invitación enviada al correo registrado. No se muestran enlaces ni contraseñas en el panel.';
            });
        },
        async revokeInvitation(invitation) {
            await this.run(async () => {
                await this.api(`/users/${this.user.id}/invitations/${invitation.id}`, 'DELETE', {reason: this.user.reason});
                this.user.invitations = (await this.api(`/users/${this.user.id}`)).invitations;
                this.statusMessage = 'Invitación revocada.';
            });
        },
        async revokeSessions() {
            await this.run(async () => { await this.api(`/users/${this.user.id}/revoke-sessions`, 'POST', {reason: this.user.reason}); this.statusMessage = 'Sesiones, tokens e invitaciones pendientes revocados. La cuenta conserva sus funciones e historial.'; });
        },
        editRole(role) { this.user = null; this.roleReview = null; this.role = role ? {...copy(role), expected_revision: role.revision, reason: ''} : {name: '', description: '', active: true, permissions: [], reason: ''}; },
        previewRole() { this.roleReview = {before: copy(this.data.roles.find(role => role.id === this.role.id) || {permissions: []}), after: copy(this.role)}; },
        async saveRole() {
            if (!this.roleReview) return;
            await this.run(async () => { const role = this.roleReview.after; await this.api('/roles' + (role.id ? '/' + role.id : ''), role.id ? 'PUT' : 'POST', role); this.role = null; this.roleReview = null; this.statusMessage = 'Definición del rol guardada y auditada.'; await this.load(); });
        },
        consolidationRows() {
            if (!this.consolidationResult) return [];
            const definitions = [['employee_ids', 'Registros laborales'], ['client_ids', 'Clientes vinculados'], ['commercial_accounts', 'Cuentas comerciales'], ['shifts', 'Turnos abiertos'], ['custody', 'Referencias de custodia'], ['documents', 'Documentos históricos'], ['attachments', 'Evidencias'], ['pending_drafts', 'Carritos pendientes'], ['pending_captures', 'Capturas pendientes'], ['pending_transfers', 'Transferencias pendientes'], ['pending_commercial_operations', 'Operaciones comerciales pendientes']];
            const display = value => Array.isArray(value) ? value.length : typeof value === 'number' ? value : value?.available ? value.count : 'Comprobar manualmente';
            return definitions.map(([key, label]) => ({key, label, source: display(this.consolidationResult.source.references[key]), target: display(this.consolidationResult.target.references[key])}));
        },
        async previewConsolidation() { await this.run(async () => { this.consolidationResult = await this.api('/consolidation/preview', 'POST', copy(this.consolidation)); }); },
    };
}
if (typeof window !== 'undefined') window.authorizationPanel = authorizationPanel;
