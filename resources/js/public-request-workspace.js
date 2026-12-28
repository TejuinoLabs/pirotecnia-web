import { posDeviceId } from "./pos-device.js";
const base = "/inventory/operations/cashier";
window.publicRequestWorkspace = (user) => ({
    busy: false,
    deliveryDirty: false,
    collaborationDirty: false,
    error: "",
    message: "",
    inbox: null,
    detail: null,
    page: 1,
    accessible: false,
    employeeQuery: "",
    employeeId: "",
    employees: [],
    employeeLoading: false,
    employeeGeneration: 0,
    transferApproval: {request_id:crypto.randomUUID(),amount:"",reference:"",verified:false},
    assignmentReason: "",
    notes: "",
    locations: [],
    locationId: "",
    checks: {
        regulatory: false,
        transport: false,
        products: false,
        destination: false,
    },
    delivery: {
        latitude: "",
        longitude: "",
        distance_km: "",
        fee_override: "",
        reason: "",
    },
    filters: { payment_group:"all", group: "all", q: "", status: "", mine: false, unread: false },
    tabs: [
        { key: "new", label: "Nuevas" },
        { key: "review", label: "En atención" },
        { key: "history", label: "Historial" },
        { key: "all", label: "Todas" },
    ],
    lastHash: "",
    allowBack: false,
    async init() {
        this.lastHash = location.hash;
        try {
            this.accessible =
                localStorage.getItem("psr.requests.accessible." + user) ===
                "true";
        } catch {}
        await this.reload();
        this.hashListener = () => {
            if (this.busy) {
                history.replaceState(
                    null,
                    "",
                    this.lastHash || this.listHash(),
                );
                return;
            }
            if (
                this.detail &&
                this.dirty() &&
                !this.allowBack &&
                !confirm(
                    "Hay información sin guardar. ¿Quieres cambiar de solicitud o volver a la bandeja?",
                )
            ) {
                history.replaceState(null, "", this.lastHash);
                return;
            }
            this.allowBack = false;
            this.lastHash = location.hash;
            this.reload();
        };
        window.addEventListener("hashchange", this.hashListener);
    },
    destroy() {
        window.removeEventListener("hashchange", this.hashListener);
        this.employeeGeneration++;
    },
    toggleAccessibility() {
        this.accessible = !this.accessible;
        try {
            localStorage.setItem(
                "psr.requests.accessible." + user,
                String(this.accessible),
            );
        } catch {}
    },
    async api(path, method = "GET", body) {
        const response = await fetch(base + path, {
            method,
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": this.$root.dataset.workflowCsrf,
                ...(method === "POST" && path.endsWith("/prepare")
                    ? { "X-POS-Device": posDeviceId() }
                    : {}),
            },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
        let data;
        try {
            data = await response.json();
        } catch {
            throw Error(
                "No se recibió una respuesta válida. Conservamos tu captura; reintenta.",
            );
        }
        if (!response.ok) {
            const messages = {
                401: "Tu sesión terminó. Inicia sesión antes de continuar.",
                403: "No tienes permiso para realizar esta acción.",
                404: "La solicitud o el recurso ya no está disponible.",
                419: "La sesión del formulario venció. Conserva tu captura antes de recargar.",
                429: "Se alcanzó el límite de consultas. Espera un momento y reintenta.",
            };
            throw Error(
                messages[response.status] ||
                    (response.status >= 500
                        ? "No fue posible completar la operación. Conservamos tu captura; reintenta."
                        : data.message) ||
                    "Revisa los datos antes de continuar.",
            );
        }
        return data.data;
    },
    async run(task) {
        if (this.busy) return;
        this.busy = true;
        this.error = "";
        this.message = "";
        try {
            await task();
        } catch (e) {
            this.error =
                e instanceof TypeError
                    ? "No se pudo conectar con el servidor. Conservamos tu captura."
                    : e.message;
        } finally {
            this.busy = false;
        }
    },
    listHash() {
        const params = new URLSearchParams({
            payment_group: this.filters.payment_group,
            group: this.filters.group,
            q: this.filters.q,
            status: this.filters.status,
            page: String(this.page),
            mine: this.filters.mine ? "1" : "0",
            unread: this.filters.unread ? "1" : "0",
        });
        return "#bandeja?" + params;
    },
    async reload() {
        const match = location.hash.match(/^#solicitud-(\d+)$/);
        if (match) return this.open(Number(match[1]));
        const params = new URLSearchParams(location.hash.split("?")[1] || "");
        for (const key of ["group", "payment_group", "q", "status"])
            if (params.has(key)) this.filters[key] = params.get(key);
        for (const key of ["mine", "unread"])
            this.filters[key] = params.get(key) === "1";
        this.detail = null;
        await this.load(Number(params.get("page") || this.page));
    },
    async load(page = 1) {
        await this.run(async () => {
            this.page = Math.max(1, page);
            const params = new URLSearchParams({
                ...this.filters,
                page: String(this.page),
                mine: this.filters.mine ? "1" : "0",
                unread: this.filters.unread ? "1" : "0",
            });
            this.inbox = await this.api("/public-requests?" + params);
            this.page = this.inbox.requests.current_page;
            history.replaceState(null, "", this.listHash());
            this.lastHash = location.hash;
        });
    },
    async setPaymentGroup(group) {
        this.filters.payment_group=group;
        await this.load(1);
    },
    async approveTransfer() {
        if (!this.detail?.can_approve_transfer || !confirm('¿Verificaste la recepción del importe en la cuenta del negocio? Esta aprobación registrará el pedido como pagado.')) return;
        await this.run(async()=>{
            this.detail=await this.api('/public-requests/'+this.detail.id+'/approve-transfer','POST',{...this.transferApproval,revision:this.detail.revision});
            this.transferApproval={request_id:crypto.randomUUID(),amount:'',reference:'',verified:false};
            this.message='Transferencia aprobada. El POS reconocerá el pago sin volver a cobrar.';
        });
    },
    async setGroup(group) {
        this.filters.group = group;
        this.filters.status = "";
        await this.load(1);
    },
    async clearFilters() {
        this.filters = {
            payment_group:"all",
            group: "all",
            q: "",
            status: "",
            mine: false,
            unread: false,
        };
        await this.load(1);
    },
    resetCapture() {
        this.deliveryDirty=false;this.collaborationDirty=false;
        this.transferApproval={request_id:crypto.randomUUID(),amount:this.detail?.transfer_total_cents == null?"":(this.detail.transfer_total_cents/100).toFixed(2),reference:"",verified:false};
        this.familyAccess = null;
        this.familySelection = [];
        this.familyQuery = "";
        this.cancelItems();
        this.employeeGeneration++;
        this.employeeLoading = false;
        this.employees = [];
        this.checks = {
            regulatory: false,
            transport: false,
            products: false,
            destination: false,
        };
        this.notes = "";
        this.assignmentReason = "";
        this.employeeId = "";
        this.employeeQuery = "";
        this.delivery = {
            latitude: "",
            longitude: "",
            distance_km: "",
            fee_override: "",
            reason: "",
        };
    },
    async open(id) {
        await this.run(async () => {
            const d = await this.api("/public-requests/" + id);
            this.detail = d;
            this.resetCapture();
            await this.api("/public-requests/" + id + "/read", "POST", {});
            this.$nextTick(() => this.$refs.detailTitle?.focus());
            if (d.can_assign) await this.searchEmployees();
            if (d.can_prepare) {
                const context = await this.api("/context");
                this.locations = context.locations || [];
                this.locationId =
                    this.locations.length === 1
                        ? String(this.locations[0].id)
                        : "";
            }
        });
    },
    primaryActions() {
        return (this.detail?.actions || []).filter((a) => !a.secondary);
    },
    secondaryActions() {
        return (this.detail?.actions || []).filter(
            (a) =>
                a.secondary &&
                !(this.detail?.can_manage && a.status === "cancelled"),
        );
    },
    cancellationAction() {
        return this.detail?.can_manage
            ? (this.detail.actions || []).find((a) => a.status === "cancelled")
            : null;
    },
    hasAction(status) {
        return (this.detail?.actions || []).some((a) => a.status === status);
    },
    blockReason(action) {
        if (action.reason) return action.reason;
        if (
            ["confirmed", "authorized_delivery"].includes(action.status) &&
            !this.checks.regulatory
        )
            return "Confirma la revisión de permisos y condiciones.";
        if (
            action.status === "authorized_delivery" &&
            (!this.checks.transport ||
                !this.checks.products ||
                !this.checks.destination)
        )
            return "Confirma transporte, mercancía y destino.";
        return "";
    },
    async review(action) {
        if (this.editingItems) {
            this.error =
                "Guarda o descarta los cambios de productos antes de continuar.";
            return;
        }
        if (action.status === "completed" && !this.detail.sale_confirmed) {
            if (!this.locationId && !this.detail.draft_id) {
                this.error =
                    "Selecciona el punto de venta para abrir la venta.";
                this.$root.querySelector("[data-pos-location]")?.focus();
                return;
            }
            return this.prepare();
        }
        if (this.blockReason(action) || this.busy) return;
        if (
            ["cancelled", "rejected"].includes(action.status) &&
            !confirm(
                "¿Confirmas que deseas " +
                    action.label.toLowerCase() +
                    "? El historial se conservará." + (this.detail.payment ? " El pago o intento de pago se conservará para conciliación; no se emitirá un reembolso automático." : ""),
            )
        )
            return;
        await this.run(async () => {
            this.detail = await this.api(
                "/public-requests/" + this.detail.id + "/review",
                "POST",
                {
                    revision: this.detail.revision,
                    status: action.status,
                    notes: this.notes || null,
                    regulatory_reviewed: this.checks.regulatory,
                    transport_authorized: this.checks.transport,
                    products_authorized: this.checks.products,
                    destination_authorized: this.checks.destination,
                },
            );
            this.resetCapture();
            this.message =
                "Solicitud actualizada: " + this.detail.status_label + ".";
            if (this.detail.can_prepare) {
                const c = await this.api("/context");
                this.locations = c.locations || [];
                this.locationId =
                    this.locations.length === 1
                        ? String(this.locations[0].id)
                        : "";
            }
        });
    },
    async searchEmployees() {
        const generation = ++this.employeeGeneration;
        this.employeeLoading = true;
        try {
            const rows = await this.api(
                "/public-requests/employees?q=" +
                    encodeURIComponent(this.employeeQuery),
            );
            if (generation === this.employeeGeneration) this.employees = rows;
        } catch (e) {
            if (generation === this.employeeGeneration) this.error = e.message;
        } finally {
            if (generation === this.employeeGeneration)
                this.employeeLoading = false;
        }
    },
    needsAssignmentReason() {
        return (
            !!this.detail?.assigned_to &&
            Number(this.detail.assigned_to) !== Number(this.employeeId)
        );
    },
    async assign() {
        await this.run(async () => {
            this.detail = await this.api(
                "/public-requests/" + this.detail.id + "/assign",
                "POST",
                {
                    revision: this.detail.revision,
                    user_id: Number(this.employeeId),
                    reason: this.assignmentReason || null,
                },
            );
            this.resetCapture();
            this.message = "Responsable actualizado.";
        });
    },
    async saveDelivery() {
        await this.run(async () => {
            const body = Object.fromEntries(
                Object.entries(this.delivery).map(([key, value]) => [
                    key,
                    value === "" ? null : value,
                ]),
            );
            this.detail = await this.api(
                "/public-requests/" + this.detail.id + "/delivery",
                "POST",
                { ...body, revision: this.detail.revision },
            );
            this.resetCapture();
            this.message =
                "Dirección y tarifa revisadas. La entrega sigue requiriendo autorización.";
        });
    },
    async prepare() {
        await this.run(async () => {
            const result = await this.api(
                "/public-requests/" + this.detail.id + "/prepare",
                "POST",
                {
                    location_id: this.detail.draft_id
                        ? 0
                        : Number(this.locationId),
                },
            );
            this.resetCapture();
            this.editingItems = false;
            this.busy = false;
            location.assign(
                "/cashier?solicitud_venta=" +
                    encodeURIComponent(result.draft_uuid),
            );
        });
    },
    familyAccess: null,
    familySelection: [],
    familyQuery: "",
    familyAccessDirty() {
        const sorted = (ids) => JSON.stringify(ids.map(Number).sort((a, b) => a - b));
        return !!this.familyAccess && sorted(this.familySelection) !== sorted(this.familyAccess.family_ids);
    },
    async loadFamilyAccess() {
        if (this.dirty()) {
            this.error = "Guarda o descarta los cambios pendientes antes de configurar familias.";
            return;
        }
        await this.run(async () => {
            this.familyAccess = await this.api("/public-requests/" + this.detail.id + "/catalog-families");
            this.familySelection = [...this.familyAccess.family_ids];
            this.familyQuery = "";
        });
    },
    async saveFamilyAccess() {
        if (this.editingItems || this.notes || this.assignmentReason || this.employeeId || Object.values(this.checks).some(Boolean) || Object.values(this.delivery).some(Boolean)) {
            this.error = "Guarda o descarta los demás cambios antes de actualizar las familias.";
            return;
        }
        await this.run(async () => {
            this.familyAccess = await this.api("/public-requests/" + this.detail.id + "/catalog-families", "PUT", {
                revision: this.familyAccess.revision,
                family_ids: this.familySelection.map(Number),
            });
            this.familySelection = [...this.familyAccess.family_ids];
            this.detail = await this.api("/public-requests/" + this.detail.id);
            this.message = "Familias actualizadas para esta solicitud. El cliente puede entrar con su enlace privado o su cuenta con correo verificado.";
        });
    },
    proposalReason: "",
    editingItems: false,
    itemDraft: [],
    productQuery: "",
    productRows: [],
    productPage: 1,
    productLastPage: 1,
    productLoading: false,
    productGeneration: 0,
    async startItems() {
        this.itemDraft = this.detail.items.map((line) => ({ ...line }));
        this.editingItems = true;
        this.productQuery = "";
        await this.searchProducts();
    },
    async searchProducts(requestedPage = 1) {
        const generation = ++this.productGeneration;
        this.productLoading = true;
        try {
            const page = await this.api(
                "/public-requests/products?q=" +
                    encodeURIComponent(this.productQuery) + "&page=" + requestedPage,
            );
            if (generation === this.productGeneration) {
                this.productRows = page.data;
                this.productPage = page.current_page || 1;
                this.productLastPage = page.last_page || 1;
            }
        } catch (e) {
            if (generation === this.productGeneration) this.error = e.message;
        } finally {
            if (generation === this.productGeneration)
                this.productLoading = false;
        }
    },
    addProduct(product, presentation) {
        const existing = this.itemDraft.find(
            (l) => l.presentation_id === presentation.id,
        );
        if (existing) {
            existing.quantity = String(Number(existing.quantity) + 1);
            return;
        }
        this.itemDraft.push({
            presentation_id: presentation.id,
            quantity: "1",
            display_name: product.name,
            presentation_label: presentation.name,
            unit_price: presentation.price,
            subtotal: presentation.price,
        });
    },
    cancelItems() {
        this.editingItems = false;
        this.itemDraft = [];
        this.productGeneration++;
        this.productRows = [];
    },
    async saveItems() {
        if (this.proposalReason.trim().length < 5) {
            this.error =
                "Explica el motivo de los cambios (al menos cinco caracteres).";
            return;
        }
        await this.run(async () => {
            this.detail = await this.api(
                "/public-requests/" + this.detail.id + "/items",
                "PUT",
                {
                    reason: this.proposalReason || undefined,
                    revision: this.detail.revision,
                    items: this.itemDraft.map((l) => ({
                        presentation_id: l.presentation_id,
                        quantity: Number(l.quantity),
                    })),
                },
            );
            this.cancelItems();
            this.resetCapture();
            this.message =
                "Propuesta guardada; el cliente debe revisar y aceptar los cambios.";
        });
    },
    async copyTracking() {
        try {
            await navigator.clipboard.writeText(this.detail.tracking_url);
            this.message =
                "Enlace de seguimiento copiado. Puedes compartirlo con el cliente.";
        } catch {
            this.error =
                "No se pudo copiar. Selecciona y copia el enlace de seguimiento.";
        }
    },
    generateWhatsAppUrl(request) {
        let phone = String(request?.customer?.phone || "").replace(/\D/g, "");
        if (phone.length === 10) phone = "52" + phone;
        if (!/^[1-9]\d{7,14}$/.test(phone)) return null;

        const products = (request.items || []).map((item) => {
            const name = item.display_name || item.name;
            const presentation = item.presentation_label
                ? " (" + item.presentation_label + ")"
                : "";
            return "- " + this.quantity(item.quantity) + " × " + name + presentation;
        });
        const message = [
            "Hola nos comunicamos de Pirotecnia San Rafael hemos recibido tu pedido",
            "",
            "Productos:",
            ...products,
            "",
            "1.- Puedes pasar a recoger",
            "2.- Envío a domicilio programado $70 (8:00pm - 10:00pm)",
            "3.- Envío prioritario $120 (1hr)",
        ].join("\n");

        return "https://wa.me/" + phone + "?text=" + encodeURIComponent(message);
    },
    checkLabel(state) {
        return (
            {
                completed: "Completada",
                pending: "Pendiente",
                failed: "Por corregir",
                manual: "Revisión manual",
            }[state] || "Pendiente"
        );
    },
    quantity(value) {
        return new Intl.NumberFormat("es-MX", {
            maximumFractionDigits: 3,
        }).format(Number(value));
    },
    money(value) {
        if (value === null || value === undefined) return "Precio pendiente";
        const [whole, fraction = ""] = String(value).split(".");
        return this.moneyCents(
            BigInt(whole) * 100n + BigInt(fraction.padEnd(2, "0")),
        );
    },
    moneyCents(value) {
        const cents = BigInt(value);
        return (
            "$" +
            (cents / 100n).toLocaleString("es-MX") +
            "." +
            String(cents % 100n).padStart(2, "0") +
            " MXN"
        );
    },
    knownTotal() {
        return this.moneyCents(
            (this.detail?.items || []).reduce((sum, l) => {
                if (l.subtotal === null) return sum;
                const [whole, fraction = ""] = l.subtotal.split(".");
                return (
                    sum + BigInt(whole) * 100n + BigInt(fraction.padEnd(2, "0"))
                );
            }, 0n),
        );
    },
    dirty() {
        return (
            this.deliveryDirty || this.collaborationDirty ||
            this.familyAccessDirty() ||
            this.editingItems ||
            this.busy ||
            this.notes ||
            this.assignmentReason ||
            this.employeeId ||
            Object.values(this.checks).some(Boolean) ||
            Object.values(this.delivery).some(Boolean)
        );
    },
    guardLeave(event) {
        if (this.detail && this.dirty()) {
            event.preventDefault();
            event.returnValue = "";
        }
    },
    focusChecklist() {
        const heading = this.$root.querySelector("[data-review-heading]");
        heading?.scrollIntoView({ behavior: "smooth", block: "start" });
        heading?.focus({ preventScroll: true });
    },
    confirmBack(event) {
        if (
            this.dirty() &&
            !confirm(
                "Hay información sin guardar. ¿Quieres volver a la bandeja?",
            )
        )
            event.preventDefault();
        else this.allowBack = true;
    },
});
