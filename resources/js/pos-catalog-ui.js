import { posPriceTier } from "./pos-price-tier.js";
import { posProtectionSnapshot } from "./pos-continuity.js";
// Derived presentation data only. Cart lines and account frames remain the source of truth.
import { posAccountFrame } from "./pos-accounts.js";
const ALL_RATES = Symbol("presentation-total");
const EMPTY_ENTRY = Object.freeze({ quantity: 0, lines: Object.freeze([]) });
export function buildPresentationIndex(lines) {
    const index = new Map();
    for (const line of lines) {
        const stock = Number(line.product_id || line.id),
            presentation = Number(line.presentation_id) || 0,
            tier = posPriceTier(line);
        if (!index.has(stock)) index.set(stock, new Map());
        const presentations = index.get(stock);
        if (!presentations.has(presentation))
            presentations.set(presentation, new Map());
        const rates = presentations.get(presentation);
        if (!rates.has(tier)) rates.set(tier, { quantity: 0, lines: [] });
        const entry = rates.get(tier);
        entry.quantity += Number(line.count || 0);
        entry.lines.push(line);
        if (presentation) {
            if (!rates.has(ALL_RATES))
                rates.set(ALL_RATES, { quantity: 0, lines: [] });
            const total = rates.get(ALL_RATES);
            total.quantity += Number(line.count || 0);
            total.lines.push(line);
        }
    }
    return index;
}
export function presentationEntry(index, p, o) {
    const presentations = index.get(
        Number(o.product_id || p.product_id || p.id),
    );
    if (!presentations) return EMPTY_ENTRY;
    const tier = posPriceTier(o),
        id = Number(o.presentation_id) || 0;
    const ambiguousLegacy =
        !!presentations.get(0)?.get(tier) &&
        (p.price_options || []).some(
            (candidate) =>
                Number(candidate.product_id || p.product_id || p.id) ===
                    Number(o.product_id || p.product_id || p.id) &&
                posPriceTier(candidate) === tier &&
                Number(candidate.presentation_id || 0) !== id,
        );
    const exact = presentations.get(id)?.get(id ? ALL_RATES : tier),
        legacy =
            id && !ambiguousLegacy ? presentations.get(0)?.get(tier) : null;
    if (!exact) return legacy || EMPTY_ENTRY;
    if (!legacy) return exact;
    return {
        quantity: exact.quantity + legacy.quantity,
        lines: [...exact.lines, ...legacy.lines],
    };
}
export function syncAppearance(s) {
    const state = (key, label, detail) => ({ key, label, detail });
    if (s.loading)
        return state(
            "loading",
            "Cargando cuenta",
            "Espera a que termine la selección de esta cuenta.",
        );
    if (s.conflict)
        return state(
            "conflict",
            "Revisar cambios",
            "Otra versión requiere comparación antes de guardar.",
        );
    if (s.backupError)
        return state(
            "error",
            "Error al guardar",
            "No hay respaldo local confirmado. Conserva abierta esta pantalla.",
        );
    if (s.unknown)
        return state(
            "unknown",
            "Confirmación pendiente",
            "Hay una operación sin resultado confirmado. Revisa y reintenta la misma operación.",
        );
    if (s.saving)
        return state(
            "saving",
            s.age >= 15000
                ? "Esperando confirmación"
                : s.age >= 5000
                  ? "El guardado está tardando"
                  : "Guardando…",
            "El servidor todavía no confirmó todos los cambios de esta cuenta.",
        );
    if (s.error)
        return state(
            "error",
            "Error al guardar",
            "No se pudieron confirmar los últimos cambios. Consulta las acciones de recuperación.",
        );
    if (!s.online)
        return state(
            s.backup ? "offline" : "error",
            "Sin conexión",
            s.backup
                ? "Hay un respaldo local confirmado; faltan cambios por confirmar con el servidor."
                : "No hay un respaldo local confirmado. Conserva abierta esta pantalla.",
        );
    if (s.dirty || s.request || s.operations)
        return state(
            "pending",
            "Cambios pendientes",
            "Los cambios de esta cuenta aún no están confirmados por el servidor.",
        );
    if (s.ready && s.created && s.keep)
        return state(
            "saved",
            "Guardado",
            "La instantánea actual coincide con la última versión confirmada por el servidor.",
        );
    return state(
        "neutral",
        "Sin confirmar",
        s.keep
            ? "No hay una versión confirmada disponible para esta cuenta."
            : "La conservación del carrito en el servidor está desactivada. Revisa el respaldo local antes de cerrar.",
    );
}
export function posCatalogUi() {
    return {
        presentationIndex: new Map(),
        presentationIndexAccount: null,
        presentationIndexLines: null,
        visualSyncClock: 0,
        visualSyncRows: {},
        visualSyncTimer: null,
        visualSyncAges: new Map(),
        presentationEditLines: [],
        initCatalogIndicators() {
            this.rebuildPresentationIndex();
            this.refreshVisualSync();
            this.visualSyncTimer = setInterval(() => {
                this.visualSyncClock = Date.now();
                this.refreshVisualSync();
            }, 500);
        },
        destroyCatalogIndicators() {
            clearInterval(this.visualSyncTimer);
        },
        rebuildPresentationIndex() {
            this.presentationIndex = buildPresentationIndex(this.form.items);
            this.presentationIndexLines = this.form.items;
            this.presentationIndexAccount =
                this.activeAccountUuid || this.draftUuid;
        },
        catalogCountsReady() {
            return (
                !this.accountLoading &&
                this.presentationIndexLines === this.form.items &&
                this.presentationIndexAccount ===
                    (this.activeAccountUuid || this.draftUuid)
            );
        },
        effectivePresentation(p, o) {
            return this.presentationKey(p, o) ===
                this.presentationKey(p, this.offer(p))
                ? this.offer(p)
                : o;
        },
        catalogEntry(p, o) {
            if (!p || !this.catalogCountsReady()) return null;
            o ||= this.offer(p);
            return presentationEntry(
                this.presentationIndex,
                p,
                this.effectivePresentation(p, o),
            );
        },
        presentationQuantity(p, o) {
            return this.catalogEntry(p, o)?.quantity ?? null;
        },
        catalogHasProduct(p) {
            return (
                p &&
                this.catalogCountsReady() &&
                this.priceOptions(p).some(
                    (o) =>
                        presentationEntry(this.presentationIndex, p, o)
                            .quantity > 0,
                )
            );
        },
        catalogSelectedQuantity(p) {
            return this.catalogEntry(p)?.quantity ?? 0;
        },
        catalogQuantityLabel(p, o) {
            const quantity = this.presentationQuantity(p, o);
            return quantity == null ? "…" : this.viewQuantity(quantity);
        },
        editCatalogQuantity(p, value) {
            if (this.locked || this.accountLoading) return;
            this.rebuildPresentationIndex();
            if (!this.catalogCountsReady()) return;
            const entry = this.catalogEntry(p);
            if (entry.lines.length > 1) {
                this.presentationEditLines = entry.lines;
                this.showDialog("presentationLinesDialog");
                return;
            }
            this.setCardQuantity(entry.lines[0] || p, value);
        },
        decreaseCatalogQuantity(p) {
            if (this.locked || this.accountLoading) return;
            this.rebuildPresentationIndex();
            this.editCatalogQuantity(
                p,
                Math.max(0, this.catalogSelectedQuantity(p) - 1),
            );
        },
        increaseCatalogQuantity(p) {
            if (this.locked || this.accountLoading) return;
            this.rebuildPresentationIndex();
            if (!this.catalogCountsReady()) return;
            if (this.catalogEntry(p).lines.length > 1) {
                this.editCatalogQuantity(p, 0);
                return;
            }
            this.add(p);
        },
        displayPresentations(p) {
            return this.presentationOptions(p).slice(0, 4);
        },
        otherPresentations(p) {
            return this.presentationOptions(p).slice(4);
        },
        selectedAdditional(p) {
            return this.otherPresentations(p).some(
                (o) =>
                    this.presentationKey(p, o) ===
                    this.presentationKey(p, this.offer(p)),
            );
        },
        viewClientTypeName(type) {
            return (type?.name || "")
                .normalize("NFD")
                .replace(/[\u0300-\u036f]/g, "")
                .toLowerCase() === "publico general"
                ? "Público general"
                : type?.name || "";
        },
        pluralQuantity(value, singular, plural) {
            return (
                this.viewQuantity(value) +
                " " +
                (Number(value) === 1 ? singular : plural)
            );
        },
        refreshVisualSync() {
            const now = Date.now(),
                active = this.activeAccountUuid || this.draftUuid,
                rows = {};
            const ids = this.accountsEnabled
                ? [...new Set([...this.accountRows.map((r) => r.uuid), active])]
                : [active];
            for (const id of ids) {
                if (!id) continue;
                const frame = this.accountsEnabled
                    ? posAccountFrame(this.$root, id)
                    : this;
                if (this.accountsEnabled && !frame) {
                    rows[id] = {
                        key: "neutral",
                        label: "Sin comprobar",
                        detail: "Abre la cuenta para consultar su estado local.",
                    };
                    continue;
                }
                const protection = posProtectionSnapshot(
                    this.$root,
                    id,
                    frame.form,
                );
                const current = id === active,
                    saving = !!(
                        frame.saving ||
                        frame.draftSaving ||
                        frame.paying ||
                        (!this.accountsEnabled && this.draftSavePromise)
                    );
                if (saving && !this.visualSyncAges.has(id))
                    this.visualSyncAges.set(id, now);
                if (!saving) this.visualSyncAges.delete(id);
                const ops = (this.posPendingOperations || []).filter(
                        (o) => o.account === id,
                    ),
                    unknown =
                        !!frame.pending ||
                        ops.some(
                            (o) =>
                                o.state === "UNKNOWN_RESULT" ||
                                ([
                                    "NETWORK_ERROR",
                                    "TIMEOUT",
                                    "SERVER_ERROR",
                                    "SERVICE_UNAVAILABLE",
                                    "UNKNOWN_CONFIRMATION",
                                ].includes(o.lastError) &&
                                    o.state === "RETRY_PENDING"),
                        );
                let dirty = true;
                try {
                    dirty = this.accountsEnabled
                        ? this.snapshotJson(frame) !== frame.draftSavedJson
                        : JSON.stringify(this.draftSnapshot()) !==
                          this.draftSavedJson;
                } catch {
                    /* A neutral pending state is safer than inventing a successful save. */
                }
                const pendingPrices = (this.priceReviews || []).some(
                    (o) =>
                        o.origin.account === id &&
                        o.request &&
                        o.state !== "CONFIRMED",
                );
                const pendingCaptures = (this.captureOperations || []).some(
                    (o) =>
                        o.origin.account === id && o.request && !o.handedToCart,
                );
                const input = {
                    loading:
                        current && (this.accountLoading || !this.draftReady),
                    conflict:
                        !!frame.conflict ||
                        (current &&
                            (this.accountConflict ||
                                this.posLegacyConflict ||
                                this.recoveryRequired)),
                    backupError: current && !!this.posBackupError,
                    unknown,
                    saving,
                    error: !!frame.draftError,
                    online: this.online !== false,
                    backup: protection.latest,
                    dirty,
                    request: !!frame.draftRequest,
                    operations:
                        pendingPrices ||
                        pendingCaptures ||
                        ops.some((o) => o.state !== "CONFIRMED"),
                    ready: current ? this.draftReady : true,
                    created: frame.draftCreated,
                    keep: frame.keepCart,
                    age: now - (this.visualSyncAges.get(id) || now),
                };
                rows[id] = {
                    ...syncAppearance(input),
                    pending: ops.length,
                    lastSync: protection.lastSync,
                    localLatest: protection.latest,
                    localAvailable: protection.available,
                };
            }
            if (JSON.stringify(rows) !== JSON.stringify(this.visualSyncRows))
                this.visualSyncRows = rows;
        },
        visualSync(uuid = this.activeAccountUuid || this.draftUuid) {
            void this.visualSyncClock;
            return (
                this.visualSyncRows[uuid] || {
                    key: "neutral",
                    label: "Sin comprobar",
                    detail: "No hay confirmación disponible.",
                }
            );
        },
        accountSyncProblem(uuid) {
            return !["saved", "neutral", "loading"].includes(
                this.visualSync(uuid).key,
            );
        },
    };
}
