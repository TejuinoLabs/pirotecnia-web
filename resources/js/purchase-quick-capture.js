import {
    blankLine,
    captureSummary,
    parsePurchasePaste,
    decimalUnits,
    moneyText,
    lineCents,
    derivedUnitCost,
} from "./purchase-capture-data.js";
import { createLiveSearch } from "./live-search.js";
window.purchaseQuickCapture = () => ({
    config: { locations: [] },
    id: null,
    revision: 0,
    payload: {
        purchase_date: "",
        supplier_name: "",
        expected_date: "",
        warehouse_location_id: null,
        tax: "",
        notes: "",
        items: [],
    },
    remote: null,
    mode: "manual",
    busy: false,
    saving: false,
    error: "",
    notice: "",
    saveState: "Sin guardar",
    dirty: false,
    pending: null,
    confirmPending: false,
    conflict: false,
    recent: [],
    moreDrafts: false,
    recovery: null,
    supplierOptions: [],
    paste: "",
    preview: [],
    warnings: [],
    hasDocument: false,
    fileMime: null,
    reviewConfirmed: false,
    generation: 0,
    searchers: new Map(),
    supplierSearch: null,
    localKey: "",
    localVersion: 0,
    timer: null,
    get summary() {
        return captureSummary(this.payload.items, this.payload.tax);
    },
    money: moneyText,
    derivedUnitCost,
    lineAmount(line) {
        return moneyText(lineCents(line));
    },
    productCreate: null,
    productPending: null,
    productError: "",
    get locked() {
        return (
            this.busy ||
            this.confirmPending ||
            this.conflict ||
            !!this.productCreate
        );
    },
    async init() {
        this.config = JSON.parse(
            this.$root.querySelector("[data-capture-config]").textContent,
        );
        this.localKey =
            "psr:purchase-capture:" +
            this.config.organization +
            ":" +
            this.config.user;
        this.id = crypto.randomUUID();
        this.payload.items = [blankLine()];
        try {
            this.recovery = JSON.parse(
                localStorage.getItem(this.localKey) || "null",
            );
        } catch {
            this.notice =
                "El navegador no permite recuperación local; conserva el borrador en el servidor.";
        }
        this.guard = (event) => {
            if (
                this.dirty ||
                this.pending ||
                this.confirmPending ||
                this.productCreate
            ) {
                event.preventDefault();
                event.returnValue = "";
            }
        };
        window.addEventListener("beforeunload", this.guard);
        this.supplierSearch = createLiveSearch({
            request: (q) => this.api("suppliers?q=" + encodeURIComponent(q)),
            apply: (rows) => {
                this.supplierOptions = rows;
            },
            error: () => {
                this.supplierOptions = [];
            },
        });
        try {
            this.recent = await this.api("drafts");
            this.moreDrafts = this.recent.length === 20;
        } catch {
            this.notice =
                "No pudimos consultar los borradores del servidor. Puedes recuperar la copia local.";
        }
    },
    async api(path, method = "GET", body) {
        const file = body instanceof FormData;
        const response = await fetch(
            "/inventory/operations/purchase-capture/" + path,
            {
                method,
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-CSRF-TOKEN":
                        document.querySelector("meta[name=csrf-token]")
                            ?.content || "",
                    ...(!file ? { "Content-Type": "application/json" } : {}),
                },
                ...(body ? { body: file ? body : JSON.stringify(body) } : {}),
            },
        );
        let json;
        try {
            json = await response.json();
        } catch {
            throw Error("Respuesta no válida. Conservamos tu captura.");
        }
        if (!response.ok) {
            const error = Error(
                response.status >= 500
                    ? "No se pudo completar la operación. Conservamos la captura; reintenta."
                    : Object.values(json.errors || {})
                          .flat()
                          .join(" ") ||
                          json.message ||
                          "No se pudo guardar.",
            );
            error.status = response.status;
            throw error;
        }
        return json.data;
    },
    cache() {
        try {
            localStorage.setItem(
                this.localKey,
                JSON.stringify({
                    id: this.id,
                    revision: this.revision,
                    payload: this.payload,
                    pending: this.pending,
                    confirmPending: this.confirmPending,
                    hasDocument: this.hasDocument,
                    fileMime: this.fileMime,
                    localVersion: this.localVersion,
                }),
            );
        } catch {
            this.notice =
                "No hay espacio para la copia local. Guarda el borrador en el servidor.";
        }
    },
    changed() {
        this.dirty = true;
        this.localVersion++;
        this.saveState = "Cambios pendientes";
        this.reviewConfirmed = false;
        this.cache();
        clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            if (!this.locked) this.saveDraft();
        }, 1200);
    },
    acceptState(state) {
        this.revision = state.revision;
        this.hasDocument = state.has_document;
        this.fileMime = state.file_mime;
    },
    async recoverLocal() {
        const recovery = this.recovery;
        if (!recovery) return;
        this.localVersion = recovery.localVersion || 0;
        this.id = recovery.id;
        this.revision = recovery.revision;
        this.payload = recovery.payload;
        this.pending = recovery.pending;
        this.confirmPending = !!recovery.confirmPending;
        this.hasDocument = recovery.hasDocument;
        this.fileMime = recovery.fileMime;
        this.dirty = true;
        this.recovery = null;
        this.saveState = "Copia local recuperada";
        if (this.confirmPending) {
            this.notice =
                "Hay un registro sin respuesta confirmada. Reintenta la misma confirmación para recuperar su resultado.";
            return;
        }
        try {
            const server = await this.api("drafts/" + this.id);
            if (server.purchase_id) {
                this.dirty = false;
                this.cache();
                location.assign("/panel/purchases/" + server.purchase_id);
                return;
            }
            if (server.revision !== this.revision && !this.pending) {
                this.remote = server;
                this.conflict = true;
                this.error =
                    "El servidor tiene otra versión. Compara antes de guardar.";
            }
        } catch (error) {
            if (error.status !== 404) this.error = error.message;
        }
    },
    async olderDrafts() {
        try {
            const page = await this.api(
                "drafts?before=" + this.recent.at(-1).id,
            );
            const seen = new Set(this.recent.map((row) => row.id));
            this.recent.push(...page.filter((row) => !seen.has(row.id)));
            this.moreDrafts = page.length === 20;
        } catch (error) {
            this.error = error.message;
        }
    },
    async openDraft(id) {
        if (
            this.dirty &&
            !confirm("Hay una captura sin guardar. ¿Abrir otro borrador?")
        )
            return;
        clearTimeout(this.timer);
        const state = await this.api("drafts/" + id);
        this.id = state.id;
        this.payload = state.payload;
        this.pending = null;
        this.confirmPending = false;
        this.conflict = false;
        this.acceptState(state);
        this.dirty = false;
        this.saveState = "Borrador recuperado";
        this.cache();
    },
    async saveDraft() {
        if (this.saving || this.busy || this.conflict || this.confirmPending)
            return false;
        clearTimeout(this.timer);
        if (!this.pending)
            this.pending = {
                captureVersion: this.localVersion,
                operation_id: crypto.randomUUID(),
                revision: this.revision,
                payload: JSON.parse(
                    JSON.stringify({
                        ...this.payload,
                        items: this.payload.items.map((row) =>
                            this.normalizedLine(row),
                        ),
                    }),
                ),
            };
        const version = this.pending.captureVersion ?? this.localVersion;
        this.cache();
        this.saving = true;
        this.error = "";
        this.saveState = "Guardando…";
        try {
            const state = await this.api(
                "drafts/" + this.id,
                "PUT",
                this.pending,
            );
            this.acceptState(state);
            this.pending = null;
            this.dirty = this.localVersion !== version;
            this.saveState = this.dirty
                ? "Hay cambios por guardar"
                : "Borrador guardado en tu cuenta";
            this.cache();
            if (this.dirty)
                this.timer = setTimeout(() => this.saveDraft(), 200);
            return !this.dirty;
        } catch (error) {
            this.error = error.message;
            this.saveState = "Copia local conservada";
            if (error.status === 409) this.conflict = true;
            if ([400, 403, 404, 422].includes(error.status)) {
                this.pending = null;
                this.cache();
            }
            return false;
        } finally {
            this.saving = false;
        }
    },
    async compareServer() {
        try {
            this.remote = await this.api("drafts/" + this.id);
        } catch (error) {
            this.error = error.message;
        }
    },
    useRemote() {
        if (!this.remote) return;
        this.payload = this.remote.payload;
        this.acceptState(this.remote);
        this.pending = null;
        this.conflict = false;
        this.remote = null;
        this.dirty = false;
        this.error = "";
        this.cache();
    },
    keepCopy() {
        if (!this.remote) return;
        this.acceptState(this.remote);
        this.pending = null;
        this.conflict = false;
        this.remote = null;
        this.dirty = true;
        this.error = "";
        this.notice =
            "Conservamos tu captura sobre la versión consultada. Revisa antes de guardar.";
        this.cache();
    },
    newDraft() {
        if (
            this.locked ||
            (this.dirty &&
                !confirm(
                    "¿Iniciar una captura nueva? La guardada seguirá en tu cuenta.",
                ))
        )
            return;
        this.id = crypto.randomUUID();
        this.revision = 0;
        this.payload = {
            purchase_date: "",
            supplier_name: "",
            expected_date: "",
            warehouse_location_id: null,
            tax: "",
            notes: "",
            items: [blankLine()],
        };
        this.hasDocument = false;
        this.fileMime = null;
        this.preview = [];
        this.dirty = false;
        this.pending = null;
        this.reviewConfirmed = false;
        this.cache();
    },
    addLine(focus = true) {
        if (this.locked) return;
        const last = this.payload.items.at(-1);
        if (
            !last ||
            last.presentation_id ||
            last.name ||
            last.quantity ||
            last.unit_cost ||
            last.amount
        )
            this.payload.items.push(blankLine());
        this.changed();
        if (focus)
            this.$nextTick(() =>
                this.$root
                    .querySelector(
                        "[data-capture-row]:last-child [role=combobox]",
                    )
                    ?.focus(),
            );
    },
    removeLine(key) {
        if (this.locked) return;
        this.searchers.get(key)?.dispose();
        this.searchers.delete(key);
        this.payload.items = this.payload.items.filter(
            (row) => row.key !== key,
        );
        this.changed();
    },
    focusField(event, field) {
        const row = event.target.closest("[data-capture-row]");
        const target = row?.querySelector("[data-field=" + field + "]");
        target?.focus();
        target?.select?.();
    },
    finishLine(event, line) {
        if (
            !line.presentation_id ||
            (decimalUnits(line.quantity, 3) ?? 0n) <= 0n ||
            (decimalUnits(line.unit_cost) === null &&
                decimalUnits(line.amount) === null)
        )
            return;
        event.preventDefault();
        const rows = this.payload.items;
        const index = rows.findIndex((row) => row.key === line.key);
        if (index < rows.length - 1)
            this.$nextTick(() =>
                this.$root
                    .querySelectorAll("[data-capture-row]")
                    [index + 1]?.querySelector("[role=combobox]")
                    ?.focus(),
            );
        else this.addLine();
    },
    productSearch(line) {
        if (!this.searchers.has(line.key))
            this.searchers.set(
                line.key,
                createLiveSearch({
                    request: (q) =>
                        this.api("catalog?q=" + encodeURIComponent(q)),
                    apply: (rows) => {
                        line.matches = rows;
                        line.active = -1;
                        line.open = true;
                    },
                    busy: (flag) => {
                        line.searching = flag;
                    },
                    error: (error) => {
                        line.matches = [];
                        line.open = false;
                        this.error = error.message;
                    },
                }),
            );
        line.presentation_id = null;
        line.reviewed = false;
        this.changed();
        if (line.name.trim()) this.searchers.get(line.key).schedule(line.name);
        else {
            this.searchers.get(line.key).dispose();
            this.searchers.delete(line.key);
            line.matches = [];
            line.open = false;
        }
    },
    productKey(event, line) {
        const rows = line.matches || [];
        if (event.key === "Escape") {
            line.open = false;
            event.preventDefault();
            event.stopPropagation();
        } else if (
            ["ArrowDown", "ArrowUp"].includes(event.key) &&
            rows.length
        ) {
            event.preventDefault();
            line.open = true;
            line.active =
                event.key === "ArrowDown"
                    ? ((line.active ?? -1) + 1) % rows.length
                    : ((line.active ?? 0) - 1 + rows.length) % rows.length;
            this.$nextTick?.(() =>
                document
                    .getElementById("match-" + line.key + "-" + line.active)
                    ?.scrollIntoView({ block: "nearest" }),
            );
        } else if (event.key === "Enter") {
            event.preventDefault();
            if (line.open && (line.active ?? -1) >= 0)
                this.selectProduct(event, line, rows[line.active]);
        }
    },
    selectProduct(event, line, product) {
        this.searchers.get(line.key)?.dispose();
        this.searchers.delete(line.key);
        line.presentation_id = product.id;
        line.name = product.name;
        line.presentation = product.presentation;
        line.equivalence = product.equivalence;
        line.open = false;
        line.matches = [];
        line.reviewed = true;
        this.changed();
        this.$nextTick(() => {
            const input = this.$root.querySelector(
                '[data-line-key="' + line.key + '"] [data-field=quantity]',
            );
            input?.focus();
            input?.select();
        });
    },
    openProductCreate(line, preview = false) {
        if (this.locked || !this.config.can_create_product) return;
        this.searchers.get(line.key)?.dispose();
        this.searchers.delete(line.key);
        line.open = false;
        this.productError = "";
        this.productPending = null;
        this.productCreate = {
            key: line.key,
            preview,
            name: line.name || line.source_description || "",
            presentation: line.presentation || "",
            unit: "",
            sku: "",
            product_role_id: "",
            classification_reason: "",
            non_pyrotechnic_confirmed: false,
            request_id: crypto.randomUUID(),
        };
        this.$nextTick(() => {
            this.$refs.productName?.focus();
            this.$refs.productName?.scrollIntoView({
                block: "center",
                behavior: "smooth",
            });
        });
    },
    closeProductCreate() {
        if (this.busy || this.productPending) return;
        const key = this.productCreate?.key;
        this.productCreate = null;
        this.productError = "";
        this.$nextTick(() =>
            this.$root
                .querySelector('[data-line-key="' + key + '"] [role=combobox]')
                ?.focus(),
        );
    },
    async createProduct() {
        if (this.busy || !this.productCreate) return;
        const form = this.productCreate;
        this.productPending ??= Object.fromEntries(
            [
                "request_id",
                "name",
                "presentation",
                "unit",
                "sku",
                "product_role_id",
            ].map((key) => [key, form[key]]),
        );
        this.busy = true;
        this.productError = "";
        try {
            const product = await this.api(
                "catalog",
                "POST",
                this.productPending,
            );
            const line = (
                form.preview ? this.preview : this.payload.items
            ).find((row) => row.key === form.key);
            if (line) {
                if (form.preview) {
                    line.queryRevision = (line.queryRevision || 0) + 1;
                    line.candidates = [product];
                    line.presentation_id = product.id;
                    line.name = product.name;
                    line.presentation = product.presentation;
                    line.status = "identified";
                    line.reviewed = false;
                } else this.selectProduct(null, line, product);
            }
            this.productPending = null;
            this.productCreate = null;
            this.notice =
                "Producto creado y seleccionado. Continúa con la captura.";
        } catch (error) {
            this.productError = error.message;
            if ([400, 403, 404, 422, 429].includes(error.status))
                this.productPending = null;
        } finally {
            this.busy = false;
        }
    },
    normalizedLine(line) {
        return Object.fromEntries(
            [
                "key",
                "presentation_id",
                "name",
                "presentation",
                "quantity",
                "unit_cost",
                "amount",
                "source_description",
                "reviewed",
            ].map((key) => [
                key,
                line[key] ?? (key === "reviewed" ? false : null),
            ]),
        );
    },
    preparePaste() {
        try {
            this.preview = parsePurchasePaste(this.paste);
            this.error = "";
            this.warnings = [];
        } catch (error) {
            this.error = error.message;
        }
    },
    selectPreview(line) {
        line.queryRevision = (line.queryRevision || 0) + 1;
        const candidate = (line.candidates || []).find(
            (row) => Number(row.id) === Number(line.presentation_id),
        );
        if (candidate) {
            line.presentation = candidate.presentation;
            line.name = candidate.name;
        }
        line.reviewed = false;
    },
    async previewQuery(line) {
        const generation = (line.queryRevision || 0) + 1;
        line.queryRevision = generation;
        line.presentation_id = null;
        line.reviewed = false;
        try {
            const rows = line.name.trim()
                ? await this.api(
                      "catalog?q=" +
                          encodeURIComponent(line.name.slice(0, 150)),
                  )
                : [];
            if (line.queryRevision !== generation) return;
            line.candidates = rows;
            line.status = rows.length ? "review" : "unmatched";
        } catch (error) {
            if (line.queryRevision === generation) this.error = error.message;
        }
    },
    async matchPreview() {
        this.busy = true;
        this.error = "";
        try {
            const matches = await this.api("catalog/match", "POST", {
                items: this.preview.map((line) => ({
                    description: line.source_description || line.name,
                    presentation: line.presentation || null,
                })),
            });
            this.preview.forEach((line, index) => {
                line.candidates = matches[index].candidates;
                line.status = matches[index].status;
                line.presentation_id =
                    matches[index].status === "identified"
                        ? matches[index].candidates[0].id
                        : null;
                if (line.presentation_id)
                    line.presentation =
                        matches[index].candidates[0].presentation;
                line.reviewed = false;
            });
        } catch (error) {
            this.error = error.message;
        } finally {
            this.busy = false;
        }
    },
    applyPreview() {
        if (this.locked || !this.preview.length) return;
        if (this.preview.some((row) => !row.presentation_id || !row.reviewed)) {
            this.error =
                "Vincula una presentación y confirma la revisión de cada renglón antes de incorporarlo.";
            return;
        }
        if (
            this.payload.items.filter(
                (row) =>
                    row.presentation_id ||
                    row.name ||
                    row.quantity ||
                    row.unit_cost ||
                    row.amount,
            ).length +
                this.preview.length >
            200
        ) {
            this.error = "Máximo 200 conceptos por documento.";
            return;
        }
        this.payload.items = this.payload.items.filter(
            (row) =>
                row.presentation_id ||
                row.name ||
                row.quantity ||
                row.unit_cost ||
                row.amount,
        );
        this.payload.items.push(
            ...this.preview.map((row) => this.normalizedLine(row)),
        );
        this.preview = [];
        this.mode = "manual";
        this.changed();
    },
    async attach(file) {
        if (!file || this.locked) return;
        if (file.size > 10 * 1024 * 1024) {
            this.error = "El documento supera 10 MB.";
            return;
        }
        if (!(await this.saveDraft())) return;
        this.busy = true;
        this.error = "";
        try {
            const form = new FormData();
            form.append("document", file);
            form.append("revision", this.revision);
            const state = await this.api(
                "drafts/" + this.id + "/attach",
                "POST",
                form,
            );
            this.acceptState(state);
            this.cache();
        } catch (error) {
            this.error = error.message;
        } finally {
            this.busy = false;
        }
    },
    async extract() {
        if (!this.hasDocument || this.locked) return;
        this.busy = true;
        this.error = "";
        try {
            const result = await this.api(
                "drafts/" + this.id + "/extract",
                "POST",
                { revision: this.revision },
            );
            this.preview = result.items.map((row) => ({
                ...blankLine(),
                name: row.description,
                source_description: row.description,
                presentation: row.presentation || "",
                quantity: row.quantity ?? "",
                unit_cost: row.unit_cost ?? "",
                amount: row.amount ?? "",
                presentation_id: row.match?.id || null,
                candidates: row.match ? [row.match] : [],
                status: row.match_status,
                reviewed: false,
            }));
            this.warnings = result.warnings;
            if (!this.payload.purchase_date && result.purchase_date)
                this.payload.purchase_date = result.purchase_date;
            if (!this.payload.supplier_name && result.supplier_name)
                this.payload.supplier_name = result.supplier_name;
            this.notice =
                "Extracción lista para comparar. No se ha registrado una compra.";
            this.changed();
        } catch (error) {
            this.error = error.message;
        } finally {
            this.busy = false;
        }
    },
    async confirmPurchase() {
        if (
            this.saving ||
            this.busy ||
            this.conflict ||
            this.productCreate ||
            !this.reviewConfirmed
        )
            return;
        if (!this.confirmPending && !this.payload.warehouse_location_id) {
            this.error = 'Selecciona la ubicación destino para ingresar la compra al inventario.';
            return;
        }
        if (!this.confirmPending) {
            this.payload.items = this.payload.items.filter(
                (row) =>
                    row.presentation_id ||
                    row.name ||
                    row.quantity ||
                    row.unit_cost ||
                    row.amount,
            );
            if (!(await this.saveDraft())) return;
            this.confirmPending = true;
            this.cache();
        }
        this.busy = true;
        this.error = "";
        try {
            const result = await this.api(
                "drafts/" + this.id + "/confirm",
                "POST",
                { revision: this.revision },
            );
            this.confirmPending = false;
            this.dirty = false;
            localStorage.removeItem(this.localKey);
            location.assign("/panel/purchases/" + result.purchase.id);
        } catch (error) {
            this.error = error.message;
            if ([400, 403, 404, 409, 422].includes(error.status)) {
                this.confirmPending = false;
                if (error.status === 409) this.conflict = true;
                this.cache();
            }
        } finally {
            this.busy = false;
        }
    },
    destroy() {
        clearTimeout(this.timer);
        this.supplierSearch?.dispose();
        for (const search of this.searchers.values()) search.dispose();
        window.removeEventListener("beforeunload", this.guard);
    },
});
