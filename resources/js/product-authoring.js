import {productContentEditor} from './product-content-editor.js';
import "./editable-price-grid.js";
export const productSections = [
    ["general", "Información general"],
    ["presentations", "Presentaciones"],
    ["prices", "Precios"],
    ["multimedia", "Multimedia"],
    ["commercial", "Información comercial"],
    ["classification", "Clasificación"],
    ["search", "Alias y búsqueda"],
    ["inventory", "Inventario"],
    ["advanced", "Configuración avanzada"],
    ["history", "Historial de cambios"],
];
export function emptyProduct() {
    return {
        general: {
            name: "",
            sku: "",
            description: "",
            product_role_id: null,
            unit: "",
            caliber: "",
            image_url: null,
        },
        presentations: [],
        prices: [],
        multimedia: {items: [], presentations: []},
        commercial: {summary: "", description: "", features: [], visual_features: "", visual_category: "", event_type_ids: [], status: "draft", rights_confirmed: false},
        classification: {
            category_id: null,
            sales_group: "unclassified",
            family_ids: [],
            effects: [],
            colors: [],
        },
        search: { aliases: [], keywords: [] },
        inventory: {
            tracks_inventory: true,
            minimum_stock: 0,
            inventory_pack_size: 1,
            open_unit_name: "pieza",
            is_consumable: true,
            is_returnable: false,
        },
        advanced: {
            active: false,
            is_sellable: true,
            is_event_usable: true,
            tracks_individual_assets: false,
            requires_document_review: true,
            attributes: {},
        },
    };
}
const familySearch = (value) =>
    String(value || "")
        .normalize("NFD")
        .replace(/\p{M}/gu, "")
        .toLocaleLowerCase("es")
        .trim()
        .replace(/\s+/g, " ");
const json = (value) => JSON.stringify(value);
const copy = (value) => JSON.parse(json(value));
window.productAuthoring = (id = null) => ({
    ...productContentEditor(),
    id,
    baseReference: null,
    context: null,
    sections: emptyProduct(),
    base: emptyProduct(),
    versions: {},
    step: 1,
    section: "general",
    tabs: productSections,
    ready: false,
    busy: false,
    pending: null,
    error: "",
    errors: {},
    status: "",
    uuid: crypto.randomUUID(),
    revision: 0,
    savedJson: "",
    drafts: [],
    history: { data: [] },
    preview: null,
    photoFailed: false,
    presentationMode: "single",
    presentationFeedback: "",
    familyQuery: "",
    familyFeedback: "",
    aliasInput: "",
    keywordInput: "",
    attributeDraft: {},
    get draftPricePresentations() {
        return this.sections.presentations.map((p) => ({
            ...p,
            id: p.key || p.id,
        }));
    },
    get draftPriceRows() {
        return this.sections.presentations.flatMap((p) =>
            (this.context?.types || []).map((type) => ({
                presentation_id: p.key || p.id,
                client_type_id: type.id,
                expected_price: null,
                get price() {
                    return p.prices?.[type.id] ?? null;
                },
                set price(value) {
                    p.prices ??= {};
                    p.prices[type.id] = value;
                },
            })),
        );
    },
    get locked() {
        return this.busy || !!this.pending || !this.ready;
    },
    get dirty() {
        return (
            this.aliasInput.trim() !== "" ||
            this.keywordInput.trim() !== "" ||
            Object.keys(this.attributeDraft).length > 0 ||
            json(this.sections) !== json(this.base)
        );
    },
    get unsafe() {
        return (
            this.ready &&
            (this.aliasInput.trim() !== "" ||
                this.keywordInput.trim() !== "" ||
                Object.keys(this.attributeDraft).length > 0 ||
                json(this.sections) !== this.savedJson ||
                !!this.pending)
        );
    },
    get changedSections() {
        return this.tabs
            .filter(
                ([key]) =>
                    key !== "history" &&
                    ((key === "search" &&
                        (this.aliasInput.trim() !== "" ||
                            this.keywordInput.trim() !== "")) ||
                        json(this.sections[key]) !== json(this.base[key])),
            )
            .map(([key]) => key);
    },
    get filteredFamilies() {
        const q = familySearch(this.familyQuery);
        return (this.context?.families || []).filter(
            (f) =>
                (f.active ||
                    this.sections.classification.family_ids.includes(f.id)) &&
                familySearch(f.name).includes(q),
        );
    },
    get attributes() {
        const role = Number(this.sections.general.product_role_id),
            definitions = this.context?.attributes || [],
            core = [
                { code: "shape", name: "Forma", data_type: "string" },
                { code: "duration", name: "Duración", data_type: "number" },
                { code: "shots", name: "Disparos", data_type: "number" },
            ];
        return [
            ...definitions.filter(
                (d) => !d.role_ids.length || d.role_ids.includes(role),
            ),
            ...core.filter(
                (d) =>
                    !definitions.some((existing) => existing.code === d.code),
            ),
        ];
    },
    visible(key) {
        return this.id
            ? this.section === key
            : {
                  general: 1,
                  presentations: 2,
                  prices: 2,
                  classification: 3,
                  search: 3,
                  inventory: 4,
                  advanced: 4,
              }[key] === this.step;
    },
    friendlyError(key, message) {
        if (!message.startsWith("validation.")) return message;
        const leaf = key.split(".").at(-1),
            labels = {
                name: "nombre",
                sku: "referencia",
                product_role_id: "tipo de artículo",
                unit: "unidad",
                family_ids: "familias",
                price: "precio",
                client_type_id: "tipo de cliente",
                image_url: "fotografía",
            };
        const label = labels[leaf] || leaf.replaceAll("_", " ");
        return (
            {
                "validation.required": "Completa el campo " + label + ".",
                "validation.unique":
                    "La referencia ya está en uso. Revisa " + label + ".",
                "validation.exists":
                    "Selecciona un registro válido para " + label + ".",
                "validation.integer":
                    "Indica un número entero en " + label + ".",
                "validation.numeric":
                    "Indica un número válido en " + label + ".",
                "validation.min.numeric":
                    "El valor de " + label + " es menor al permitido.",
                "validation.decimal": "Revisa los decimales de " + label + ".",
            }[message] || "Revisa el valor de " + label + "."
        );
    },
    fieldError(key) {
        return (
            this.errors[key] ||
            this.errors[key.split(".").at(-1)] ||
            []
        ).join(" ");
    },
    async api(path, method = "GET", body, { raw = false } = {}) {
        const multipart = body instanceof FormData;
        const r = await fetch("/inventory/operations/products/" + path, {
            method,
            headers: {
                Accept: "application/json",
                "X-CSRF-TOKEN": this.$root.dataset.csrf,
                ...(!multipart ? { "Content-Type": "application/json" } : {}),
            },
            body: body ? (multipart ? body : json(body)) : undefined,
        });
        const result = await r.json().catch(() => ({}));
        if (!r.ok) {
            const e = Error(
                r.status >= 500
                    ? "El servidor no pudo completar la solicitud. Conservamos tu captura."
                    : (result.message?.startsWith("validation.")
                          ? "Revisa los campos marcados."
                          : result.message) ||
                          "Revisa la información capturada.",
            );
            e.status = r.status;
            e.code = result.code;
            e.errors = Object.fromEntries(
                Object.entries(result.errors || {}).map(([k, v]) => [
                    k,
                    v.map((m) => this.friendlyError(k, m)),
                ]),
            );
            throw e;
        }
        return raw ? result : result.data;
    },
    async run(fn) {
        if (this.busy) return;
        this.busy = true;
        this.error = "";
        this.errors = {};
        try {
            await fn();
        } catch (e) {
            this.error = e.message;
            this.errors = e.errors || {};
            this.$nextTick(() => this.$refs.errors?.focus());
        } finally {
            this.busy = false;
        }
    },
    async init() {
        if (this.beforeUnload)
            window.removeEventListener("beforeunload", this.beforeUnload);
        this.beforeUnload = (e) => {
            if (this.unsafe) {
                e.preventDefault();
                e.returnValue = "";
            }
        };
        window.addEventListener("beforeunload", this.beforeUnload);
        await this.run(async () => {
            this.context = await this.api("authoring/context");
            this.tabs = productSections.filter(([key]) => this.context.content_enabled || !["multimedia", "commercial"].includes(key));
            const selected = new URLSearchParams(window.location.search).get(
                "section",
            );
            if (this.tabs.some((t) => t[0] === selected))
                this.section = selected;
            if (this.id) {
                this.accept(await this.api("authoring/" + this.id));
            }
            this.base = copy(this.sections);
            this.savedJson = json(this.sections);
            if (this.id && this.section === "history")
                this.history = await this.api(
                    "authoring/" + this.id + "/history?page=1",
                );
            this.drafts = await this.api(
                "authoring/drafts" + (this.id ? "?product_id=" + this.id : ""),
            );
            this.ready = true;
        });
    },
    leave(event) {
        if (!this.unsafe) return;
        event.preventDefault();
        if (
            window.confirm("Hay información sin guardar. ¿Salir del producto?")
        ) {
            this.ready = false;
            window.location.assign(event.currentTarget.href);
        }
    },
    async removeProduct() {
        if (!this.id || this.locked) return;
        const name =
            this.base.general.name ||
            this.sections.general.name ||
            "este producto";
        const unsaved = this.dirty
            ? " Los cambios sin guardar se descartarán."
            : "";
        if (
            !window.confirm(
                `¿Eliminar «${name}»? El producto quedará inactivo; se conservarán sus ventas, precios e historial.${unsaved}`,
            )
        )
            return;
        await this.run(async () => {
            await this.api("catalog/" + this.id, "PUT", { active: false });
            this.ready = false;
            window.location.assign("/settings/products");
        });
    },
    destroy() {
        window.removeEventListener("beforeunload", this.beforeUnload);
    },
    accept(result, target = null) {
        const changed = new Set(target ? this.changedSections : []);
        for (const [key, value] of Object.entries(result.sections)) {
            if (!changed.has(key) || key === target) {
                this.sections[key] = copy(value);
                this.base[key] = copy(value);
                this.versions[key] = result.versions[key];
            }
        }
        if (!target || target === "presentations")
            this.presentationFeedback = "";
        this.presentationMode =
            this.sections.presentations.length > 1
                ? "multiple"
                : this.presentationMode;
        this.id = result.product_id;
        this.baseReference = result.default_reference || null;
        this.preview = result.preview_url;
        this.savedJson = json(this.base);
        this.photoFailed = false;
    },
    async navigate(key) {
        if (this.locked) return;
        this.section = key;
        if (key === "history") await this.loadHistory(1);
        this.$nextTick(() => this.$refs.sectionTitle?.focus());
    },
    async advance() {
        if (this.locked) return;
        await this.run(async () => {
            if (this.step === 1)
                await this.api(
                    "authoring/validate/general",
                    "POST",
                    this.sections.general,
                );
            if (this.step === 2)
                await this.api("authoring/validate/presentations", "POST", {
                    rows: this.sections.presentations,
                });
            if (this.step === 3) {
                this.captureTerms();
                await this.api(
                    "authoring/validate/classification",
                    "POST",
                    this.sections.classification,
                );
                await this.api(
                    "authoring/validate/search",
                    "POST",
                    this.sections.search,
                );
            }
            this.step = Math.min(4, this.step + 1);
            await this.persistDraft();
            this.$nextTick(() => this.$refs.sectionTitle?.focus());
        });
    },
    async back() {
        if (!this.locked) {
            this.step = Math.max(1, this.step - 1);
            this.$nextTick(() => this.$refs.sectionTitle?.focus());
        }
    },
    request(path, body, kind, section = null) {
        this.pending ??= { path, method: "PUT", body, kind, section };
        return this.send();
    },
    async send() {
        const frozen = this.pending;
        try {
            const result = await this.api(
                frozen.path,
                frozen.method,
                frozen.body,
            );
            this.pending = null;
            if (frozen.kind === "draft") {
                this.revision = result.revision;
                const {
                    _versions,
                    _base,
                    _attributeDraft,
                    _presentationMode,
                    ...snapshot
                } = frozen.body.payload;
                this.savedJson = json(snapshot);
                this.status = "Borrador guardado. Puedes continuar después.";
            } else if (frozen.kind === "publish") {
                this.accept(result);
                this.savedJson = json(this.sections);
                window.location.assign(
                    "/settings/products/" + result.product_id + "/edit",
                );
            } else {
                this.accept(result, frozen.section);
                this.status = "Sección guardada.";
            }
            return result;
        } catch (e) {
            if ([400, 403, 404, 409, 422].includes(e.status))
                this.pending = null;
            throw e;
        }
    },
    async retry() {
        await this.run(() => this.send());
    },
    captureTerms() {
        for (const [kind, key] of [
            ["aliases", "aliasInput"],
            ["keywords", "keywordInput"],
        ]) {
            const term = this[key].trim();
            if (term && !this.sections.search[kind].includes(term))
                this.sections.search[kind].push(term);
            this[key] = "";
        }
    },
    async persistDraft() {
        this.captureTerms();
        return this.request(
            "authoring/drafts/" + this.uuid,
            {
                request_id: crypto.randomUUID(),
                revision: this.revision,
                product_id: this.id,
                step: this.step,
                payload: {
                    ...copy(this.sections),
                    _versions: copy(this.versions),
                    _base: copy(this.base),
                    _attributeDraft: copy(this.attributeDraft),
                    _presentationMode: this.presentationMode,
                },
            },
            "draft",
        );
    },
    async saveDraft() {
        if (this.locked) return;
        await this.run(() => this.persistDraft());
    },
    async resume(draft) {
        if (this.locked) return;
        if (
            this.unsafe &&
            !window.confirm(
                "Recuperar el borrador reemplazará los cambios que todavía no guardaste. ¿Continuar?",
            )
        )
            return;
        await this.run(async () => {
            const d = await this.api("authoring/drafts/" + draft.uuid);
            if (d.status !== "open")
                throw Error("Este borrador ya fue publicado.");
            this.uuid = d.uuid;
            this.revision = d.revision;
            this.step = d.step;
            this.preview = d.preview_url || null;
            this.photoFailed = false;
            const {
                _versions,
                _base,
                _attributeDraft,
                _presentationMode,
                ...payload
            } = d.payload;
            this.presentationMode =
                payload.presentations?.length > 1
                    ? "multiple"
                    : ["single", "multiple"].includes(_presentationMode)
                      ? _presentationMode
                      : "single";
            this.attributeDraft = _attributeDraft || {};
            this.sections = copy({ ...emptyProduct(), ...payload });
            if (this.id && _versions && _base) {
                this.versions = copy(_versions);
                this.base = copy(_base);
            }
            this.savedJson = json(this.sections);
            this.status =
                "Borrador recuperado. Revisa antes de aplicar sus cambios.";
        });
    },
    async publish() {
        if (this.locked) return;
        await this.run(async () => {
            await this.persistDraft();
            this.pending = {
                path: "authoring/drafts/" + this.uuid + "/publish",
                method: "POST",
                body: {
                    request_id: crypto.randomUUID(),
                    revision: this.revision,
                },
                kind: "publish",
            };
            await this.send();
        });
    },
    async saveSection() {
        if (this.locked || this.mediaBusy || this.section === "history") return;
        await this.run(async () => {
            const key = this.section;
            if (key === "search") this.captureTerms();
            if (key === "advanced" && Object.keys(this.attributeDraft).length)
                throw Error(
                    "Corrige los atributos inválidos antes de guardar.",
                );
            let data = copy(this.sections[key]);
            if (key === "presentations") data = { rows: data };
            if (key === "prices")
                data = {
                    rows: data
                        .filter((r) => r.price !== r.expected_price)
                        .map((r) => ({
                            presentation_id: r.presentation_id,
                            client_type_id: r.client_type_id,
                            price: r.price,
                            expected_price: r.expected_price,
                        })),
                };
            await this.request(
                "authoring/" + this.id + "/" + key,
                {
                    request_id: crypto.randomUUID(),
                    expected_version: this.versions[key],
                    data,
                },
                "section",
                key,
            );
        });
    },
    async recover() {
        if (this.locked) return;
        if (
            this.dirty &&
            !window.confirm(
                "Se recuperará la versión publicada. Guarda un borrador primero si quieres conservar tus cambios. ¿Continuar?",
            )
        )
            return;
        await this.run(async () => {
            this.accept(await this.api("authoring/" + this.id));
            this.status = "Versión publicada recuperada.";
        });
    },
    addPresentation() {
        if (!this.locked) {
            this.presentationMode = "multiple";
            this.sections.presentations.push({
                key: crypto.randomUUID(),
                name: "",
                sku: this.sections.presentations.length
                    ? ""
                    : this.sections.general.sku || "",
                unit: this.sections.general.unit || "",
                barcode: "",
                qr_code: "",
                price: null,
                cost: null,
                is_active: true,
                is_sellable: true,
                tracks_inventory: true,
                requires_document_review: true,
                inventory_pack_size: 1,
                open_unit_name: "pieza",
                prices: {},
            });
        }
    },
    removePresentation(index) {
        if (!this.locked && !this.sections.presentations[index].id)
            this.sections.presentations.splice(index, 1);
    },
    addFamilyFromSearch() {
        if (this.locked) return;
        const query = familySearch(this.familyQuery);
        if (!query) {
            this.familyFeedback =
                "Escribe el nombre de una familia o selecciónala en la lista.";
            return;
        }
        const matches = this.filteredFamilies,
            exact = matches.filter((f) => familySearch(f.name) === query);
        const family =
            exact.length === 1
                ? exact[0]
                : matches.length === 1
                  ? matches[0]
                  : null;
        if (!family) {
            this.familyFeedback = matches.length
                ? "Hay varias coincidencias. Selecciona la familia en la lista."
                : "No existe una familia con ese nombre. Puedes crearla en el catálogo: Familias → Crear familia.";
            return;
        }
        if (this.sections.classification.family_ids.includes(family.id)) {
            this.familyFeedback =
                "La familia " + family.name + " ya está agregada.";
            return;
        }
        this.toggleFamily(family.id);
        this.familyQuery = "";
        this.familyFeedback =
            "Familia " +
            family.name +
            " agregada. Guarda la sección para aplicar el cambio.";
    },
    toggleFamily(id) {
        if (this.locked) return;
        const selected = this.sections.classification.family_ids;
        this.sections.classification.family_ids = selected.includes(id)
            ? selected.filter((x) => x !== id)
            : [...selected, id];
    },
    addTerm(kind) {
        if (this.locked) return;
        const key = kind === "aliases" ? "aliasInput" : "keywordInput",
            term = this[key].trim();
        if (term && !this.sections.search[kind].includes(term))
            this.sections.search[kind].push(term);
        this[key] = "";
    },
    removeTerm(kind, index) {
        if (!this.locked) this.sections.search[kind].splice(index, 1);
    },
    setPresentationMode(mode) {
        if (this.locked) return;
        if (mode === "single" && this.sections.presentations.length > 1) {
            this.presentationFeedback =
                "Conservamos todas las presentaciones e historial. No se puede reducir a una sin una revisión autorizada.";
            return;
        }
        this.presentationMode = mode;
        this.presentationFeedback = "";
    },
    prepareSingle() {
        if (this.locked) return;
        if (this.sections.presentations.length) {
            this.setPresentationMode("single");
            return;
        }
        const g = this.sections.general,
            i = this.sections.inventory;
        if (!g.unit?.trim()) {
            this.presentationFeedback =
                "Registra primero la unidad base en Información general. No se infieren equivalencias.";
            return;
        }
        this.sections.presentations.push({
            key: crypto.randomUUID(),
            name: "Unidad (c/u)",
            sku: g.sku || this.baseReference || "",
            unit: g.unit,
            base_unit: g.unit,
            is_default: true,
            use_base_reference: true,
            base_unit_confirmed: false,
            is_active: true,
            is_sellable: this.sections.advanced.is_sellable,
            tracks_inventory: i.tracks_inventory,
            requires_document_review:
                this.sections.advanced.requires_document_review,
            inventory_pack_size: i.inventory_pack_size,
            open_unit_name: i.open_unit_name,
            prices: {},
        });
        this.presentationMode = "single";
        this.presentationFeedback =
            "Presentación preparada. Revisa la identificación y guarda la sección; todavía no se ha modificado el catálogo.";
    },
    get simplePresentation() {
        return (
            this.presentationMode === "single" &&
            this.sections.presentations.length === 1
        );
    },
    async upload(file) {
        if (!file || this.locked) return;
        await this.run(async () => {
            const form = new FormData();
            form.append("file", file);
            const result = await this.api("authoring/media", "POST", form, {
                raw: true,
            });
            if (typeof result?.url !== "string" || !result.url)
                throw Error(
                    "El servidor no confirmó la fotografía. Vuelve a seleccionar el archivo.",
                );
            this.sections.general.image_url = result.url;
            this.preview = result.url;
            this.photoFailed = false;
            this.status =
                "Fotografía cargada; guarda el producto para asociarla.";
        });
    },
    setAttribute(def, event) {
        const raw = event.target.value;
        try {
            this.sections.advanced.attributes[def.code] =
                def.data_type === "boolean"
                    ? event.target.checked
                    : raw === ""
                      ? null
                      : def.data_type === "number"
                        ? Number(raw)
                        : def.data_type === "json"
                          ? JSON.parse(raw)
                          : raw;
            delete this.attributeDraft[def.code];
            this.error = "";
        } catch {
            this.attributeDraft[def.code] = raw;
            this.error =
                "El atributo " +
                def.name +
                " requiere una lista u objeto JSON válido.";
        }
    },
    async saveApplicability(def) {
        if (this.locked) return;
        await this.run(async () => {
            await this.api("attribute-applicability/" + def.id, "PUT", {
                role_ids: def.role_ids,
            });
            this.status = "Tipos aplicables al atributo actualizados.";
        });
    },
    historyAction(action) {
        return (
            {
                product_created: "Producto creado",
                product_updated: "Producto actualizado",
                presentation_created: "Presentación creada",
                presentation_updated: "Presentación actualizada",
                presentation_type_price_updated: "Precio por tipo actualizado",
                product_search_updated: "Búsqueda actualizada",
                product_authoring_published: "Producto creado desde borrador",
            }[action] || action.replaceAll("_", " ")
        );
    },
    async loadHistory(page) {
        await this.run(async () => {
            this.history = await this.api(
                "authoring/" + this.id + "/history?page=" + page,
            );
        });
    },
});
