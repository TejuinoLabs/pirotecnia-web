import { accountVault } from "./pos-account-vault.js";
import { posDeviceId } from "./pos-device.js";
import { posRequest, PosHttpError } from "./pos-http.js";
import { accessHeaders } from "./access-context.js";
import { PosSyncQueue } from "./pos-sync-queue.js";
import { posAccountFrame, restorePosAccountVault } from "./pos-accounts.js";
const runtimes = new WeakMap(),
    VERSION = "2026.12.20-p0.1",
    TTL = 24 * 60 * 60 * 1000;
const accountOf = (m) => m.activeAccountUuid || m.draftUuid;
const clone = (value) => JSON.parse(JSON.stringify(value));
function minimalForm(form) {
    const copy = clone(form);
    for (const k of [
        "client_phone",
        "client_address",
        "client_email",
        "client_permit",
    ])
        delete copy[k];
    return copy;
}
function priceRecord(d) {
    const out = {};
    for (const k of [
        "id",
        "origin",
        "product",
        "offer",
        "amount",
        "edit",
        "input",
        "reason",
        "request",
        "result",
        "savedOffer",
        "state",
        "lastError",
        "attempts",
        "createdAt",
        "modifiedAt",
        "added",
        "addedAt",
        "autoAdd",
        "originalLineUuid",
        "originalLineCount",
    ])
        if (d[k] !== undefined) out[k] = d[k];
    out.autoAdd = false;
    return clone(out);
}
function safeEvent(action, m, data = {}) {
    const allowed = [
        "account",
        "operationId",
        "endpoint",
        "method",
        "status",
        "kind",
        "confirmation",
        "durationMs",
        "attempt",
        "correlationId",
        "items",
    ];
    const e = {
        at: Date.now(),
        action,
        online: globalThis.navigator?.onLine !== false,
        visible: globalThis.document?.visibilityState !== "hidden",
        items: m.form.items.reduce((n, l) => n + Number(l.count || 0), 0),
        pending: m.posPendingOperations?.length || 0,
        sinceSync: m.posLastSync
            ? Math.min(2592000000, Date.now() - m.posLastSync)
            : 0,
        frontend: VERSION,
        locks: {},
    };
    for (const k of allowed) if (data[k] !== undefined) e[k] = data[k];
    for (const k of [
        "busy",
        "priceSaving",
        "priceDraft",
        "draftSaving",
        "draftReady",
        "draftClosed",
        "recoveryRequired",
        "accountLoading",
        "catalogLoading",
        "customerRequest",
        "promotionApplying",
    ])
        e.locks[k] = !!m[k];
    return e;
}
export function posContinuity(user, { vaultFactory = accountVault } = {}) {
    return {
        posNotice: "",
        posSyncState: "UNPROTECTED",
        posBackupAvailable: false,
        posBackupError: "",
        posSessionError: "",
        posIncident: "",
        posLastSync: 0,
        posPendingOperations: [],
        posRecoveryRows: [],
        posRecovery: null,
        posRecoveryServer: null,
        posContextChanged: false,
        posLegacyConflict: false,
        posRecoveryChecked: false,
        setupPosContinuity() {
            this.deviceId = this.deviceId || posDeviceId();
            const runtime = {
                vault: null,
                saves: new Map(),
                lastSync: new Map(),
                records: new Map(),
                backups: new Map(),
                pageId: crypto.randomUUID(),
                previousPage: null,
                initialRecords: new Map(),
                archived: new Set(),
                events: [],
                listeners: [],
                refresh: null,
                uploading: false,
                uploadAttempts: 0,
                uploadTimer: null,
                restoring: false,
                disposed: false,
                user,
                queue: null,
            };
            try {
                runtime.previousPage = sessionStorage.getItem(
                    "psr.pos.continuity.page." + user + "." + this.deviceId,
                );
                sessionStorage.setItem(
                    "psr.pos.continuity.page." + user + "." + this.deviceId,
                    runtime.pageId,
                );
            } catch {}
            this.posPageId = runtime.pageId;
            runtime.queue = new PosSyncQueue({
                changed: () => {
                    this.posPendingOperations = runtime.queue.snapshot();
                    this.protectPosState();
                },
            });
            runtimes.set(this.$root, runtime);
            const listen = (target, event, fn) => {
                target?.addEventListener(event, fn);
                runtime.listeners.push(() =>
                    target?.removeEventListener(event, fn),
                );
            };
            listen(document, "visibilitychange", () => {
                void this.protectPosState();
                this.recordPosAction("visibility_changed");
                if (!document.hidden) this.resumePosContinuity();
            });
            listen(window, "pagehide", () => {
                void this.protectPosState();
            });
            listen(window, "pageshow", () => this.resumePosContinuity());
            listen(window, "online", () => this.resumePosContinuity());
            listen(window, "offline", () => {
                this.posSyncState = this.posBackupAvailable
                    ? "LOCAL_PENDING"
                    : "UNPROTECTED";
                this.recordPosAction("offline");
                void this.protectPosState();
            });
            listen(window, "access:recovery-required", (event) => {
                event.preventDefault();
                this.posSessionError =
                    "Tu sesión o tus accesos cambiaron. El carrito sigue aquí; protege los cambios antes de iniciar sesión.";
                this.posContextChanged = event.detail?.reason === "permissions";
                void this.protectPosState();
                this.recordPosAction("session_changed");
            });
            try {
                const record = JSON.parse(
                    localStorage.getItem(
                        "psr.pos.incidents." + user + "." + this.deviceId,
                    ) || "null",
                );
                if (record?.at > Date.now() - TTL) {
                    runtime.events = record.events.slice(-30);
                    if (/^POS-[A-F0-9]{8,16}$/.test(record.incident || ""))
                        this.posIncident = record.incident;
                }
            } catch {}
            this.$watch("activeAccountUuid", (uuid) => {
                this.posLastSync = runtime.lastSync.get(uuid) || 0;
                this.posSyncState = "LOCAL_PENDING";
                void this.protectPosState();
            });
            this.$watch("form", () => {
                void this.protectPosState();
            });
            this.$watch("priceInput", () => {
                if (this.priceDraft) this.rememberPriceReview(this.priceDraft);
            });
            this.$watch("priceReason", () => {
                if (this.priceDraft) this.rememberPriceReview(this.priceDraft);
            });
        },
        async openContinuityVault() {
            const runtime = runtimes.get(this.$root);
            if (!runtime) return;
            if (runtime.opening) return runtime.opening;
            if (runtime.vault) return;
            runtime.opening = this.loadContinuityVault();
            try {
                return await runtime.opening;
            } finally {
                runtime.opening = null;
            }
        },
        async loadContinuityVault() {
            const runtime = runtimes.get(this.$root);
            if (!runtime) return;
            try {
                const data = (await this.api("/recovery/bootstrap")).data;
                if (!data.available) throw Error(data.reason);
                if (Number(data.user_id) !== Number(user))
                    throw Error(
                        "La sesión no corresponde al usuario del carrito.",
                    );
                runtime.vault = await vaultFactory(
                    user,
                    this.deviceId,
                    data.vault_key,
                );
                await restorePosAccountVault(this.$root, () =>
                    vaultFactory(user, this.deviceId, data.vault_key),
                );
                this.posBackupAvailable = true;
                this.posBackupError = "";
                for (const key of await runtime.vault.keys())
                    if (
                        key.startsWith("continuity:") ||
                        key.startsWith("archive:")
                    ) {
                        const record = await runtime.vault.get(key);
                        if (
                            record &&
                            Number(record.user) === Number(user) &&
                            record.device === this.deviceId &&
                            !record.closed
                        ) {
                            runtime.backups.set(key, record);
                            if (record.syncedAt)
                                runtime.lastSync.set(
                                    record.account,
                                    Math.max(
                                        runtime.lastSync.get(record.account) ||
                                            0,
                                        record.syncedAt,
                                    ),
                                );
                            const selected = runtime.records.get(
                                record.account,
                            );
                            if (
                                !selected ||
                                (record.pageId === runtime.previousPage &&
                                    selected.pageId !== runtime.previousPage) ||
                                ((record.pageId === runtime.previousPage) ===
                                    (selected.pageId ===
                                        runtime.previousPage) &&
                                    record.updatedAt > selected.updatedAt)
                            ) {
                                runtime.records.set(record.account, record);
                                runtime.initialRecords.set(
                                    record.account,
                                    record,
                                );
                            }
                            if (
                                record.form?.items.length &&
                                !this.posRecoveryRows.some(
                                    (row) => row.backupKey === key,
                                )
                            )
                                this.posRecoveryRows.push({
                                    uuid: record.account,
                                    backupKey: key,
                                    revision: record.revision,
                                    items: record.form.items.length,
                                    units: record.form.items.reduce(
                                        (n, l) => n + Number(l.count || 0),
                                        0,
                                    ),
                                    updatedAt: record.updatedAt,
                                });
                        }
                    }
                let pointer;
                try {
                    pointer = sessionStorage.getItem(
                        "psr.pos.continuity.active." +
                            user +
                            "." +
                            this.deviceId,
                    );
                } catch {}
                const current =
                    runtime.records.get(accountOf(this)) ||
                    (!this.accountsEnabled &&
                    !this.form.items.length &&
                    !this.draftCreated
                        ? runtime.records.get(pointer)
                        : null);
                if (current) {
                    this.posLastSync =
                        runtime.lastSync.get(current.account) || 0;
                    this.restorePriceReviews(current);
                    this.posSyncState =
                        current.dirty ||
                        (current.prices || []).some(
                            (d) => d.request && d.state !== "CONFIRMED",
                        ) ||
                        (current.captures || []).some(
                            (d) => d.request && !d.handedToCart,
                        )
                            ? "LOCAL_PENDING"
                            : "CONFIRMED";
                    if (current.dirty && current.form.items.length) {
                        this.posRecovery = current;
                        const recovery = (runtime.recovery =
                            crypto.randomUUID());
                        let server =
                            this.recoveryDraft?.uuid === current.account
                                ? this.recoveryDraft
                                : null;
                        try {
                            server = (
                                await this.api(
                                    (this.accountsEnabled
                                        ? "/accounts/"
                                        : "/drafts/") + current.account,
                                )
                            ).data;
                        } catch (e) {
                            if (runtime.recovery !== recovery) return;
                            if (e.status !== 404) {
                                this.posNotice =
                                    "Hay cambios locales pendientes. Conecta para comparar la cuenta antes de cobrar.";
                                this.posLegacyConflict = true;
                                return;
                            }
                        }
                        if (runtime.recovery !== recovery) return;
                        this.posRecoveryServer = server;
                        this.posRecoveryChecked = true;
                        if (
                            server?.last_save_id &&
                            server.last_save_id === current.request?.request_id
                        ) {
                            current.revision = server.revision;
                            current.request = null;
                        }
                        if (
                            this.accountsEnabled &&
                            server &&
                            ![
                                "confirmed",
                                "cancelled",
                                "merged",
                                "consigned",
                            ].includes(server.status)
                        ) {
                            await this.useLocalPosRecovery();
                        } else if (
                            !server ||
                            (![
                                "confirmed",
                                "cancelled",
                                "merged",
                                "consigned",
                            ].includes(server.status) &&
                                Number(server.revision) ===
                                    Number(current.revision))
                        ) {
                            this.closeDialog("recoveryDialog");
                            await this.useLocalPosRecovery();
                        } else {
                            this.posLegacyConflict = true;
                            this.posSyncState = "CONFLICT";
                            this.posNotice =
                                "Hay cambios locales pendientes y otra versión en el servidor. Usa Recuperar carrito para compararlos.";
                        }
                    }
                } else await this.protectPosState();
            } catch (e) {
                this.posBackupError =
                    e.message || "No se pudo abrir el respaldo local.";
                this.posSyncState = "UNPROTECTED";
                this.reportPosError(e, "local_backup");
            }
        },
        async protectPosState() {
            const runtime = runtimes.get(this.$root),
                uuid = accountOf(this);
            if (!runtime || runtime.disposed || runtime.restoring || !uuid)
                return false;
            if (!runtime.vault) {
                this.posBackupAvailable = false;
                return false;
            }
            const frame = this.accountsEnabled
                ? posAccountFrame(this.$root, uuid)
                : this;
            if (!frame) return false;
            const record = {
                version: 2,
                pageId: runtime.pageId,
                user,
                device: this.deviceId,
                branch: frame.form.warehouse_location_id,
                account: uuid,
                draft: uuid,
                revision: frame.draftRevision,
                created: frame.draftCreated,
                closed: frame.draftClosed,
                updatedAt: Date.now(),
                syncedAt: runtime.lastSync.get(uuid) || 0,
                totalCents: this.total == null ? null : String(this.total),
                form: minimalForm(frame.form),
                saved: frame.draftSavedJson,
                request: frame.draftRequest,
                keepCart: frame.keepCart,
                financialPending: !!frame.pending,
                customerRequest: frame.customerRequest || null,
                captures: this.captureOperations
                    .filter((d) => d.origin.account === uuid)
                    .map((d) => clone({ ...d, autoAdd: false })),
                prices: this.priceReviews
                    .filter((d) => d.origin.account === uuid)
                    .map(priceRecord),
                operations: this.posPendingOperations
                    .filter((o) => o.account === uuid)
                    .map((o) => ({
                        ...o,
                        payload: o.type === "draft" ? undefined : o.payload,
                    })),
            };
            // A frozen draft request must remain byte-equivalent for idempotency. Contact data appears only while that exact request is pending.
            if (!record.request) {
                try {
                    record.saved = JSON.stringify(
                        minimalForm(JSON.parse(record.saved || "{}")),
                    );
                } catch {
                    record.saved = "";
                }
            }
            const dirty =
                JSON.stringify(
                    this.accountsEnabled
                        ? this.snapshotAccount(frame)
                        : this.draftSnapshot(),
                ) !== frame.draftSavedJson;
            const initial = runtime.initialRecords.get(uuid);
            record.dirty = dirty;
            try {
                sessionStorage.setItem(
                    "psr.pos.continuity.active." + user + "." + this.deviceId,
                    uuid,
                );
            } catch {}
            const snapshot = clone(record),
                previous = runtime.saves.get(uuid) || Promise.resolve();
            const writing = previous
                .catch(() => {})
                .then(async () => {
                    if (initial && !runtime.archived.has(uuid)) {
                        await runtime.vault.put(
                            "archive:" + uuid + ":" + initial.updatedAt,
                            initial,
                        );
                        runtime.archived.add(uuid);
                    }
                    return runtime.vault.put(
                        "continuity:" + runtime.pageId + ":" + uuid,
                        snapshot,
                    );
                });
            runtime.saves.set(uuid, writing);
            try {
                await writing;
                runtime.records.set(uuid, snapshot);
                this.posBackupAvailable = true;
                this.posBackupError = "";
                if (
                    accountOf(this) === uuid &&
                    (frame.conflict || this.posLegacyConflict)
                )
                    this.posSyncState = "CONFLICT";
                else if (
                    accountOf(this) === uuid &&
                    !["CONFLICT", "SYNCING"].includes(this.posSyncState)
                )
                    this.posSyncState =
                        dirty ||
                        !frame.keepCart ||
                        this.priceReviews.some(
                            (d) =>
                                d.origin.account === uuid &&
                                d.request &&
                                d.state !== "CONFIRMED",
                        ) ||
                        this.captureOperations.some(
                            (d) =>
                                d.origin.account === uuid &&
                                d.request &&
                                !d.handedToCart,
                        )
                            ? "LOCAL_PENDING"
                            : "CONFIRMED";
                return true;
            } catch (e) {
                this.posBackupAvailable = false;
                this.posBackupError =
                    "No se pudieron proteger los últimos cambios. Conserva abierta esta pantalla.";
                this.posSyncState = "UNPROTECTED";
                this.reportPosError(e, "local_backup");
                return false;
            }
        },
        restorePriceReviews(record) {
            if (record.customerRequest && record.account === accountOf(this))
                this.customerRequest = record.customerRequest;
            for (const d of record.captures || [])
                if (!this.captureOperations.some((o) => o.id === d.id))
                    this.captureOperations.push({ ...d, autoAdd: false });
            for (const d of record.prices || [])
                if (!this.priceReviews.some((r) => r.id === d.id)) {
                    d.autoAdd = false;
                    this.priceReviews.push(d);
                    if (
                        d.request &&
                        ["UNKNOWN_RESULT", "RETRY_PENDING", "SYNCING"].includes(
                            d.state,
                        )
                    )
                        this.scheduleSafeRetry(
                            "price:" + d.id,
                            d.origin.account,
                            "price",
                            d.request,
                            () => this.retryCatalogPrice(false, d),
                            { kind: "UNKNOWN_CONFIRMATION" },
                        );
                }
        },
        async refreshPosSession() {
            const runtime = runtimes.get(this.$root);
            if (runtime?.refresh) return runtime.refresh;
            const task = (async () => {
                const reply = await posRequest(this.base + "/session", {
                    headers: {
                        ...accessHeaders(),
                        Accept: "application/json",
                        ...(this.deviceId
                            ? { "X-POS-Device": this.deviceId }
                            : {}),
                    },
                    csrfRetry: false,
                    timeoutMs: 12000,
                });
                const data = reply.data;
                if (Number(data?.user_id) !== Number(user))
                    throw new PosHttpError(
                        "Inicia sesión con el mismo usuario para recuperar este carrito.",
                        { kind: "SESSION_EXPIRED", confirmation: "rejected" },
                    );
                if (data.csrf_token) {
                    const meta = document.querySelector(
                        "meta[name=csrf-token]",
                    );
                    if (meta) meta.content = data.csrf_token;
                    const node = document.querySelector("[data-workflow-csrf]");
                    if (node) node.dataset.workflowCsrf = data.csrf_token;
                }
                if (data.access_revision) {
                    const revision = document.querySelector(
                        "meta[name=access-revision]",
                    );
                    if (revision) revision.content = data.access_revision;
                }
                this.posSessionError = "";
                return { csrfToken: data.csrf_token };
            })();
            if (runtime) runtime.refresh = task;
            try {
                return await task;
            } catch (e) {
                this.posSessionError = e.message;
                throw e;
            } finally {
                if (runtime) runtime.refresh = null;
            }
        },
        posSyncLabel() {
            return (
                {
                    CONFIRMED: "Todos los cambios guardados",
                    SYNCING: "Guardando cambios",
                    LOCAL_PENDING:
                        "Cambios protegidos en este dispositivo; pendientes de sincronización",
                    UNPROTECTED:
                        "No hay respaldo local confirmado. Conserva abierta esta pantalla.",
                    CONFLICT: "Revisa el conflicto de actualización",
                }[this.posSyncState] || "Pendiente de sincronizar"
            );
        },
        async retryPosSynchronization() {
            try {
                await this.refreshPosSession();
                if (this.accountsEnabled || this.keepCart)
                    await this.flushDraft(true);
                for (const d of this.priceReviews.filter(
                    (d) => d.request && d.origin.account === accountOf(this),
                ))
                    await this.retryCatalogPrice(false, d);
            } catch (e) {
                this.posNotice = e.message;
            }
        },
        async resumePosContinuity() {
            const runtime = runtimes.get(this.$root);
            if (
                !runtime ||
                runtime.disposed ||
                navigator.onLine === false ||
                document.hidden
            )
                return;
            try {
                await this.protectPosState();
                if (this.priceDraft && !this.$refs.priceDialog?.open)
                    this.onPriceDialogClosed();
                if (this.captureDraft && !this.$refs.captureDialog?.open)
                    this.onCaptureDialogClosed();
                await this.refreshPosSession();
                runtime.queue.wake();
                if (!runtime.vault) await this.openContinuityVault();
                void this.uploadPosIncident();
            } catch {
                /* Explicit banner and user action; never reload an unprotected cart. */
            }
        },
        scheduleSafeRetry(id, account, type, payload, run, error) {
            const runtime = runtimes.get(this.$root);
            runtime?.queue.schedule(id, account, type, payload, run, error);
        },
        completeSafeRetry(id) {
            runtimes.get(this.$root)?.queue.complete(id);
        },
        markPosSyncing(uuid) {
            if (uuid === accountOf(this)) this.posSyncState = "SYNCING";
        },
        markPosSynced(uuid) {
            runtimes.get(this.$root)?.lastSync.set(uuid, Date.now());
            if (uuid === accountOf(this)) {
                this.posLastSync = Date.now();
                this.posSyncState = "CONFIRMED";
            }
            this.recordPosAction("autosave_confirmed", { account: uuid });
        },
        recordPosAction(action, data = {}) {
            const runtime = runtimes.get(this.$root);
            if (!runtime) return;
            const frame =
                data.account && this.accountsEnabled
                    ? posAccountFrame(this.$root, data.account)
                    : null;
            runtime.events.push(
                safeEvent(action, this, {
                    ...data,
                    ...(frame
                        ? {
                              items: frame.form.items.reduce(
                                  (n, l) => n + Number(l.count || 0),
                                  0,
                              ),
                          }
                        : {}),
                }),
            );
            runtime.events = runtime.events
                .filter((e) => e.at > Date.now() - TTL)
                .slice(-30);
            try {
                localStorage.setItem(
                    "psr.pos.incidents." + user + "." + this.deviceId,
                    JSON.stringify({
                        at: Date.now(),
                        events: runtime.events,
                        incident: this.posIncident,
                    }),
                );
            } catch {}
        },
        recordPosRequest(path, event) {
            if (path === "/incidents") return;
            this.recordPosAction("http_result", {
                ...event,
                endpoint: path.split("?")[0].slice(0, 180),
            });
        },
        reportPosError(error, action = "request", account = accountOf(this)) {
            if (error.kind === "REQUEST_ABORTED") return;
            const id = error.correlationId || crypto.randomUUID();
            this.posIncident =
                "POS-" + id.replaceAll("-", "").slice(0, 12).toUpperCase();
            this.recordPosAction(action, {
                account,
                correlationId: id,
                kind:
                    error.kind ||
                    (action === "local_backup"
                        ? "LOCAL_STORAGE_ERROR"
                        : "INVALID_RESPONSE"),
                status: error.status || 0,
            });
            if (
                [
                    "SESSION_EXPIRED",
                    "CSRF_EXPIRED",
                    "UNAUTHORIZED",
                    "FORBIDDEN",
                ].includes(error.kind)
            )
                this.posSessionError = error.message;
            const runtime = runtimes.get(this.$root);
            if (runtime && !runtime.uploadTimer && runtime.uploadAttempts < 3) {
                runtime.uploadAttempts++;
                runtime.uploadTimer = setTimeout(() => {
                    runtime.uploadTimer = null;
                    if (!runtime.disposed) void this.uploadPosIncident();
                }, 1500);
            }
            if (account !== accountOf(this)) return;
            if (error.status === 409) this.posSyncState = "CONFLICT";
            else if (this.posBackupAvailable)
                this.posSyncState = "LOCAL_PENDING";
            else this.posSyncState = "UNPROTECTED";
        },
        async uploadPosIncident() {
            const runtime = runtimes.get(this.$root);
            if (
                !runtime ||
                runtime.uploading ||
                !this.posIncident ||
                navigator.onLine === false ||
                !runtime.events.length
            )
                return;
            runtime.uploading = true;
            try {
                await this.api("/incidents", "POST", {
                    incident_id: this.posIncident,
                    device: this.deviceId,
                    events: runtime.events,
                });
            } catch {
                /* Bounded ring remains for explicit/online retry. */
            } finally {
                runtime.uploading = false;
            }
        },
        async copyPosIncident() {
            try {
                await navigator.clipboard.writeText(this.posIncident);
                this.posNotice = "Referencia copiada.";
            } catch {
                this.posNotice = "Referencia para soporte: " + this.posIncident;
            }
        },
        async inspectPosRecovery(uuid = accountOf(this), backupKey = null) {
            const runtime = runtimes.get(this.$root);
            const record =
                (backupKey ? runtime?.backups.get(backupKey) : null) ||
                runtime?.initialRecords.get(uuid) ||
                runtime?.records.get(uuid);
            if (!runtime) return;
            const recovery = (runtime.recovery = crypto.randomUUID());
            await this.protectPosState();
            if (runtime.recovery !== recovery) return;
            if (!record) {
                this.posNotice =
                    "No hay un respaldo local confirmado de esta cuenta.";
                return;
            }
            this.posRecovery = record;
            this.posRecoveryServer = null;
            this.posRecoveryChecked = false;
            try {
                const server = (
                    await this.api(
                        (this.accountsEnabled ? "/accounts/" : "/drafts/") +
                            record.account,
                    )
                ).data;
                if (runtime.recovery !== recovery) return;
                this.posRecoveryServer = server;
                this.posRecoveryChecked = true;
            } catch (e) {
                if (runtime.recovery !== recovery) return;
                if (e.status === 404) this.posRecoveryChecked = true;
                if (e.status !== 404) this.posNotice = e.message;
            }
            this.showDialog("posRecoveryDialog");
        },
        async useLocalPosRecovery() {
            const runtime = runtimes.get(this.$root),
                record = this.posRecovery,
                server = this.posRecoveryServer;
            if (!runtime || !record) return;
            if (!this.posRecoveryChecked) {
                this.posNotice =
                    "Conecta para comprobar si la cuenta ya fue cobrada o finalizada antes de recuperar este respaldo.";
                return;
            }
            if (
                ["confirmed", "cancelled", "merged", "consigned"].includes(
                    server?.status,
                )
            ) {
                this.posNotice =
                    "La cuenta ya fue finalizada en el servidor. El respaldo se conserva para revisión.";
                return;
            }
            if (server?.status === "payment_pending") {
                if (this.accountsEnabled)
                    await this.selectAccount(record.account);
                else await this.applyDraft(server);
                this.posNotice =
                    "Hay un cobro pendiente de reconciliar. Conservamos el respaldo local; continúa únicamente con la confirmación registrada por el servidor.";
                return;
            }
            if (this.accountsEnabled) {
                await this.selectAccount(record.account);
                const frame = posAccountFrame(this.$root, record.account);
                if (!frame || accountOf(this) !== record.account) return;
                runtime.restoring = true;
                try {
                    runtime.initialRecords.delete(record.account);
                    Object.assign(frame.form, record.form);
                    frame.draftRevision = record.revision;
                    frame.draftRequest = record.request;
                    frame.draftSavedJson = record.saved;
                    frame.conflict =
                        !!server &&
                        Number(server.revision) !== Number(record.revision);
                    this.form = frame.form;
                    this.draftRevision = frame.draftRevision;
                    this.draftRequest = frame.draftRequest;
                    this.draftSavedJson = frame.draftSavedJson;
                    this.accountConflict = frame.conflict;
                    this.posSyncState = frame.conflict
                        ? "CONFLICT"
                        : "LOCAL_PENDING";
                    this.restorePriceReviews(record);
                    this.closeDialog("posRecoveryDialog");
                    this.posNotice = frame.conflict
                        ? "Tus cambios locales se conservan. Compara con la otra versión antes de sincronizar."
                        : "Carrito local recuperado.";
                } finally {
                    runtime.restoring = false;
                    await this.protectPosState();
                }
                return;
            }
            if (
                accountOf(this) !== record.account &&
                this.form.items.length &&
                !window.confirm(
                    "El carrito actual quedará protegido por separado. ¿Abrir este respaldo?",
                )
            )
                return;
            await this.protectPosState();
            runtime.restoring = true;
            try {
                runtime.initialRecords.delete(record.account);
                const contact = {};
                for (const key of [
                    "client_phone",
                    "client_email",
                    "client_address",
                    "client_permit",
                ])
                    contact[key] = server?.[key] || "";
                this.form = { ...this.form, ...contact, ...record.form };
                this.draftUuid = record.draft;
                this.draftRevision = record.revision;
                this.draftCreated = record.created;
                this.draftClosed = false;
                this.draftReady = true;
                this.keepCart = record.keepCart;
                this.draftRequest = record.request;
                this.draftIds = new Map();
                this.draftSavedJson = record.saved;
                this.recoveryRequired = false;
                this.restorePriceReviews(record);
                const conflict =
                    server &&
                    Number(server.revision) !== Number(record.revision);
                this.posLegacyConflict = !!conflict;
                this.posSyncState = conflict ? "CONFLICT" : "LOCAL_PENDING";
                this.posNotice = conflict
                    ? "Hay una versión distinta en el servidor. Conservamos tus cambios; compara antes de sincronizar."
                    : "Carrito recuperado. Revisa cliente y operaciones pendientes antes de cobrar.";
                this.closeDialog("posRecoveryDialog");
            } finally {
                runtime.restoring = false;
                await this.protectPosState();
            }
        },
        async finishServerCartRecovery(uuid) {
            if (accountOf(this) !== uuid) return;
            const runtime = runtimes.get(this.$root);
            if (runtime) {
                runtime.initialRecords.delete(uuid);
                runtime.recovery = crypto.randomUUID();
            }
            this.posLegacyConflict = false;
            this.posSyncState = "CONFIRMED";
            this.completeSafeRetry("draft:" + uuid);
            if (this.posRecovery?.account === uuid) {
                if (this.$refs?.posRecoveryDialog?.open)
                    this.closeDialog("posRecoveryDialog");
                this.posRecovery = null;
                this.posRecoveryServer = null;
                this.posRecoveryChecked = false;
            }
            await this.protectPosState();
        },
        async useServerPosRecovery() {
            const record = this.posRecovery,
                d = this.posRecoveryServer;
            if (!record || !d) return;
            const runtime = runtimes.get(this.$root);
            await runtime.vault.put(
                "archive:" + record.account + ":" + Date.now(),
                clone(record),
            );
            if (this.accountsEnabled) {
                await this.selectAccount(record.account);
                this.accountConflictServer = d;
                await this.useServerAccountVersion();
                return;
            }
            await this.applyDraft(d);
            await this.finishServerCartRecovery(d.uuid);
        },
        async authenticatePos() {
            const protectedNow = await this.protectPosState();
            if (!protectedNow) {
                this.posSessionError =
                    "No hay respaldo local confirmado. Conserva esta pestaña y abre el inicio de sesión en otra pestaña.";
                return;
            }
            window.open("/login", "_blank", "noopener");
            this.posSessionError =
                "Inicia sesión con el mismo usuario en la otra pestaña y vuelve aquí. No cierres este carrito.";
        },
        destroyPosContinuity() {
            const runtime = runtimes.get(this.$root);
            if (!runtime) return;
            void this.protectPosState();
            runtime.disposed = true;
            runtime.queue.close();
            clearTimeout(runtime.uploadTimer);
            for (const stop of runtime.listeners) stop();
            Promise.allSettled([...runtime.saves.values()]).finally(() =>
                runtime.vault?.close(),
            );
            runtimes.delete(this.$root);
        },
    };
}

/** Read-only UI projection of completed local writes and confirmed sync times. */
export function posProtectionSnapshot(root, uuid, form) {
    const runtime = runtimes.get(root),
        record = runtime?.records.get(uuid);
    let latest = false;
    try {
        latest =
            !!record &&
            !record.closed &&
            JSON.stringify(record.form) === JSON.stringify(minimalForm(form));
    } catch {}
    return {
        latest,
        available: !!record && !record.closed,
        lastSync: runtime?.lastSync.get(uuid) || 0,
    };
}
