import { accountDisplayName as displayAccount } from './pos-account-label.js';
import { posToday } from './pos-date.js';
import {accessHeaders} from "./access-context.js";
import { posDraft } from "./pos-draft.js";
import { posDeviceId } from "./pos-device.js";
import { accountVault } from "./pos-account-vault.js";

const sessions = new WeakMap();
const legacy = posDraft();
const fields = [
    "form",
    "totalDiscountType",
    "totalDiscountValue",
    "consignmentPreview",
    "consignmentPreviewError",
    "consignmentForm",
    "draftUuid",
    "draftRevision",
    "draftCreated",
    "draftClosed",
    "draftSavedJson",
    "draftRequest",
    "draftOnlinePayment",
    "draftPromotion",
    "draftPromotionSummary",
    "draftPromotionCodeResult",
    "draftIds",
    "promotionFeedback",
    "promotionFeedbackSnapshot",
    "pending",
    "selected",
    "cashReceived",
    "paymentMethod",
    "paymentError",
    "transferReceived",
    "transferReference",
    "physicalConfirmed",
    "commercialAccountId",
    "customerEditId",
    "customerRequest",
    "consignmentMode",
    "consignmentSelected",
    "consignment",
    "consignmentRows",
    "consignmentPending",
    "consignmentIntent",
    "consignmentDocument",
    "consignmentProof",
    "consignmentReceipt",
    "consignmentAction",
    "consignmentMoney",
    "consignmentMethod",
    "consignmentReference",
    "consignmentCash",
    "consignmentOverpay",
    "consignmentClosed",
    "consignmentReason",
    "consignmentItems",
    "consignmentQuery",
    "keepCart",
];
const blankForm = (current) => ({
    date: posToday(),
    total_weight_kg: "",
    shipping_cost: "0.00",
    client_name: "",
    client_address: "",
    client_phone: "",
    client_email: "",
    client_permit: "",
    warehouse_location_id: current.warehouse_location_id,
    method: "cash",
    items: [],
    product_id: null,
    location_id: null,
    quantity: "",
    expected_quantity: "",
    purpose: "correction",
    notes: "",
    customer_id: null,
    client_type_id: null,
    season_id: null,
    sale_mode: "cash",
    mode_amounts: {},
    discounts: {},
    promotion_code: "",
});
const serverFields = new Set([
    "draftRevision",
    "draftCreated",
    "draftClosed",
    "draftSavedJson",
    "draftRequest",
    "draftPromotion",
    "draftPromotionSummary",
    "draftPromotionCodeResult",
    "pending",
    "selected",
]);
const defaults = () => ({
    totalDiscountType: "",
    totalDiscountValue: "",
    consignmentPreview: null,
    consignmentPreviewError: "",
    consignmentForm: {
        separate_account: false,
        account_name: "",
        kind: "person",
        name: "",
        year: new Date().getFullYear(),
    },
    draftRevision: 0,
    draftCreated: false,
    draftClosed: false,
    draftSavedJson: "",
    draftRequest: null,
    draftOnlinePayment:null,
    draftPromotion: null,
    draftPromotionSummary: null,
    draftPromotionCodeResult: null,
    draftIds: new Map(),
    promotionFeedback: null,
    promotionFeedbackSnapshot: "",
    pending: null,
    selected: null,
    cashReceived: "",
    paymentMethod: "cash",
    paymentError: "",
    transferReceived: "0.00",
    transferReference: "",
    physicalConfirmed: false,
    commercialAccountId: null,
    customerEditId: null,
    customerRequest: null,
    consignmentMode: false,
    consignmentSelected: "",
    consignment: null,
    consignmentRows: [],
    consignmentPending: null,
    consignmentIntent: null,
    consignmentDocument: null,
    consignmentProof: null,
    consignmentReceipt: null,
    consignmentAction: "payment",
    consignmentMoney: "",
    consignmentMethod: "cash",
    consignmentReference: "",
    consignmentCash: "",
    consignmentOverpay: false,
    consignmentClosed: false,
    consignmentReason: "",
    consignmentItems: [],
    consignmentQuery: "",
    keepCart: true,
});

export function posAccounts(
    user,
    { vaultFactory = accountVault, deviceId = posDeviceId } = {},
) {
    return {
        accountsEnabled: false,
        accountsCanCreate: false,
        accountsTokensEnabled: false,
        activeAccountUuid: null,
        accountRows: [],
        accountTotal: 0,
        accountReadyCount: 0,
        accountPage: 1,
        accountLastPage: 1,
        accountScope: "mine",
        accountFilter: "",
        accountQuery: "",
        accountLoading: false,
        accountReceiptBusy: false,
        accountCreating: false,
        accountError: "",
        accountSync: "Guardado",
        accountConflict: false,
        accountToast: "",
        accountAlias: "",
        accountReason: "",
        accountTargetUser: "",
        accountMeta: null,
        accountShortcuts: true,
        accountInventory: null,
        accountRecipients: [],
        accountMoveOperation: "move",
        accountMoveTarget: "",
        accountMoveSources: [],
        accountMoveQuantities: {},
        accountMovePrice: "catalog",
        accountMovePromotion: "target",
        accountMoveReason: "",
        accountMovePreview: null,
        accountMoveRequest: null,
        accountMoveBusy: false,
        receiptShare: null,
        receiptSharePhone: '',
        receiptShareBusy: false,
        receiptShareError: "",
        accountConflictServer: null,
        accountToken: null,
        accountTokenScan: "",
        accountTokenRows: [],
        accountTokenFrom: 1,
        accountTokenTo: 20,
        accountTokenBusy: false,
        accountTokenReason: "",
        accountDisplayName(account) {
            const current = account.uuid && account.uuid === this.activeAccountUuid;
            return displayAccount(current ? {...account, customer_name:this.form?.client_name ?? account.customer_name} : account);
        },
        computeActiveAccountLabel() {
            return this.accountMeta
                ? this.accountDisplayName({...this.accountMeta,customer_name:this.form?.client_name ?? this.accountMeta.customer_name})
                : 'Cuenta nueva';
        },
        computeAccountState() {
            return this.accountMeta?.state || "OPEN";
        },
        computeAccountEditable() {
            return (
                !this.accountsEnabled ||
                (!this.accountLoading &&
                    this.accountMeta?.permissions?.edit !== false &&
                    ![
                        "READY_FOR_CHECKOUT",
                        "CHECKOUT_IN_PROGRESS",
                        "COMPLETED",
                        "CANCELLED",
                        "MERGED",
                    ].includes(this.accountState))
            );
        },
        accountStateLabel(state) {
            return (
                {
                    OPEN: "En selección",
                    READY_FOR_CHECKOUT: "Lista para cobrar",
                    CHECKOUT_IN_PROGRESS: "Cobro por recuperar",
                    COMPLETED: "Finalizada",
                    CANCELLED: "Cancelada",
                    MERGED: "Fusionada",
                }[state] || state
            );
        },
        async initDraft() {
            this.deviceId = deviceId();
            const boot = (await this.api("/accounts/bootstrap")).data;
            if (!boot.enabled) return legacy.initDraft.call(this);
            try {
                this.accountShortcuts =
                    localStorage.getItem("psr.pos.shortcuts." + user) !==
                    "false";
            } catch {}
            this.$watch("accountShortcuts", (value) => {
                try {
                    localStorage.setItem(
                        "psr.pos.shortcuts." + user,
                        String(value),
                    );
                } catch {}
            });
            this.accountsEnabled = true;
            this.accountsCanCreate = boot.can_create;
            this.accountsTokensEnabled = boot.tokens_enabled;
            const manager = {
                frames: new Map(),
                vault: await vaultFactory(user, this.deviceId, boot.vault_key).catch(error=>{this.posBackupError=error.message;return {failed:true,keys:async()=>[],get:async()=>null,put:async()=>{throw error;},close(){}};}),
                initial: null,
                disposed: false,
                poll: null,
            };
            sessions.set(this.$root, manager);
            this.receiveAccountRows(boot.accounts);
            this.draftReady = true;
            const operation = await manager.vault.get("operation");
            if (operation?.request) {
                this.accountMoveRequest = operation.request;
                this.accountMovePreview = operation.preview;
            }
            let pointer;
            try {
                pointer = sessionStorage.getItem(
                    "psr.pos.active." + user + "." + this.deviceId,
                );
            } catch {}
            const pendingKeys = await manager.vault.keys();
            for (const uuid of pendingKeys) {
                const record = await manager.vault.get(uuid);
                if (
                    record?.createRequest &&
                    !this.accountRows.some((r) => r.uuid === uuid)
                )
                    this.accountRows.push(record.meta);
            }
            const selected =
                this.accountRows.find((r) => r.uuid === pointer) ||
                this.accountRows.find((r) => r.uuid === boot.active_uuid) ||
                this.accountRows[0];
            if (selected)
                await this.selectAccount(selected.uuid, { initial: true });
            if (!this.activeAccountUuid && this.accountRows[0])
                await this.selectAccount(this.accountRows[0].uuid, {
                    initial: true,
                });
            this.$watch("form", () => this.queueDraftSave());
            manager.poll = setInterval(
                () => {
                    if (
                        !document.hidden &&
                        navigator.onLine !== false &&
                        !this.accountLoading
                    )
                        this.refreshAccounts().catch(() => {});
                },
                Math.max(10, boot.poll_seconds) * 1000,
            );
            this.$nextTick(() => {
                if (
                    !this.activeAccountUuid &&
                    this.accountsCanCreate &&
                    !this.busy
                )
                    this.newAccount();
            });
        },
        receiveAccountRows(result) {
            this.receiveQrPayments?.(result.qr_payments, result.qr_enabled ?? this.qrEnabled);
            this.accountRows = result.data || [];
            this.accountTotal = result.total || 0;
            this.accountReadyCount = result.ready_count || 0;
            this.accountLastPage = result.last_page || 1;
        },
        captureAccount() {
            const m = sessions.get(this.$root);
            if (!m || !this.activeAccountUuid) return null;
            const frame = m.frames.get(this.activeAccountUuid);
            if (!frame) return null;
            for (const key of fields)
                if (!(frame.saving || frame.paying) || !serverFields.has(key))
                    frame[key] = this[key];
            frame.meta = this.accountMeta;
            frame.draftError = this.draftError;
            return frame;
        },
        snapshotAccount(frame) {
            return legacy.draftSnapshot.call({
                ...frame,
                offer: (l) => this.offer(l),
            });
        },
        async persistAccount(frame) {
            const m = sessions.get(this.$root);
            if (!m) return;
            const record = {
                meta: frame.meta,
                schemaVersion:2,
                canonical: frame.canonical?{uuid:frame.canonical.uuid,revision:frame.canonical.revision,status:frame.canonical.status,account:frame.canonical.account,totals:frame.canonical.totals}:null,
                form: Object.fromEntries(Object.entries(frame.form).filter(([key])=>!['client_phone','client_address','client_email','client_permit'].includes(key))),
                saved: frame.draftSavedJson?JSON.stringify(Object.fromEntries(Object.entries(JSON.parse(frame.draftSavedJson)).filter(([key])=>!['client_phone','client_address','client_email','client_permit'].includes(key)))):'',
                customerRequest:frame.customerRequest,
                revision: frame.draftRevision,
                request: frame.draftRequest,
                createRequest: frame.createRequest,
                pending: frame.pending?{...frame.pending,transfer_reference:null}:null,
                financialPending:!!frame.pending,
                consignmentSelected: frame.consignmentSelected,
                consignmentMode: frame.consignmentMode,
                consignmentPending: frame.consignmentPending?{path:frame.consignmentPending.path,body:{request_id:frame.consignmentPending.body.request_id},requires_reconciliation:true,location_id:frame.form.warehouse_location_id}:null,
                consignmentIntent: frame.consignmentIntent,
                cashReceived: frame.cashReceived,
                paymentMethod: frame.paymentMethod,
                transferReceived: frame.transferReceived,
                transferReference: undefined,
                actionRequest: frame.actionRequest,
                tokenRequest: frame.tokenRequest,
            };
            try {
                const snapshot = JSON.parse(JSON.stringify(record));
                frame.localSave = (frame.localSave || Promise.resolve())
                    .catch(() => {})
                    .then(() => m.vault.put(frame.draftUuid, snapshot));
                await frame.localSave;
            } catch (e) {
                frame.draftError =
                    "No se pudo proteger el respaldo local. Conserva esta pestaña y reintenta guardar.";
                this.showAccountSync(frame);
                throw e;
            }
        },
        showAccountSync(frame) {
            if (frame.draftUuid !== this.activeAccountUuid) return;
            for (const key of [
                "draftRevision",
                "draftCreated",
                "draftClosed",
                "draftSavedJson",
                "draftRequest",
                "draftPromotion",
                "draftPromotionSummary",
                "draftPromotionCodeResult",
                "pending",
                "selected",
            ])
                this[key] = frame[key];
            this.accountMeta = frame.meta;
            this.draftError = frame.draftError || "";
            this.accountConflict = !!frame.conflict;
            this.accountSync = frame.conflict
                ? "Conflicto de actualización"
                : frame.draftError
                  ? "Error de sincronización"
                  : frame.saving
                    ? "Guardando"
                    : navigator.onLine === false
                      ? "Sin conexión"
                      : this.snapshotJson(frame) !== frame.draftSavedJson
                        ? "Pendiente de sincronizar"
                        : "Guardado";
        },
        snapshotJson(frame) {
            return JSON.stringify(this.snapshotAccount(frame));
        },
        queueDraftSave() {
            if (!this.accountsEnabled) return legacy.queueDraftSave.call(this);
            if (this.accountLoading) return;
            const frame = this.captureAccount();
            if (
                !frame ||
                frame.draftClosed ||
                frame.meta?.state === "READY_FOR_CHECKOUT" ||
                frame.meta?.state === "CHECKOUT_IN_PROGRESS"
            )
                return;
            const json = this.snapshotJson(frame);
            if (json === frame.draftSavedJson && !frame.draftRequest) return;
            clearTimeout(frame.timer);
            this.accountSync =
                navigator.onLine === false
                    ? "Sin conexión"
                    : "Pendiente de sincronizar";
            void this.persistAccount(frame).catch(() => {});
            frame.timer = setTimeout(
                () => this.saveAccountFrame(frame).catch(() => {}),
                350,
            );
        },
        async flushDraft(force = false, refresh = false) {
            if (!this.accountsEnabled)
                return legacy.flushDraft.call(this, force, refresh);
            const frame = this.captureAccount();
            if (!frame) throw Error("Selecciona una cuenta.");
            await this.persistAccount(frame).catch(()=>{});
            return this.saveAccountFrame(frame, refresh);
        },
        async saveAccountFrame(frame, refresh = false) {
            clearTimeout(frame.timer);
            if (
                frame.draftClosed ||
                ["READY_FOR_CHECKOUT", "CHECKOUT_IN_PROGRESS"].includes(
                    frame.meta?.state,
                )
            )
                return;
            if (frame.conflict)
                throw Error(
                    "Resuelve el conflicto de esta cuenta antes de cobrar.",
                );
            if (frame.saving) {
                await frame.saving;
                return this.saveAccountFrame(frame, refresh);
            }
            const body = this.snapshotAccount(frame),
                json = JSON.stringify(body);
            if (
                frame.draftCreated &&
                !frame.draftRequest &&
                json === frame.draftSavedJson &&
                !refresh
            )
                return;
            this.markPosSyncing?.(frame.draftUuid);
            frame.saving = (async () => {
                try {
                    if (frame.createRequest) {
                        const d = (
                            await this.api(
                                "/accounts",
                                "POST",
                                frame.createRequest,
                            )
                        ).data;
                        frame.draftCreated = true;
                        frame.draftRevision = d.revision;
                        frame.meta = d.account;
                        frame.canonical = d;
                        frame.createRequest = null;
                        if (this.activeAccountUuid === frame.draftUuid)
                            this.accountMeta = d.account;
                    }
                    frame.draftRequest ??= {
                        ...body,
                        preserve_cart: true,
                        request_id: crypto.randomUUID(),
                        revision: frame.draftRevision,
                    };
                    await this.persistAccount(frame).catch(()=>{});
                    const request = frame.draftRequest,
                        d = (
                            await this.api(
                                "/accounts/" + frame.draftUuid,
                                "PUT",
                                request,
                            )
                        ).data;
                    const { request_id, revision, ...saved } = request;
                    frame.draftSavedJson = JSON.stringify(saved);
                    frame.draftRequest = null;
                    frame.draftRevision = d.revision;
                    frame.canonical = d;
                    frame.meta = d.account;
                    frame.draftClosed = [
                        "COMPLETED",
                        "CANCELLED",
                        "MERGED",
                    ].includes(d.account.state);
                    frame.draftError = "";
                    frame.draftPromotion = d.promotion_summary;
                    frame.draftPromotionSummary = d.discount_summary;
                    frame.draftPromotionCodeResult = d.promotion_code_result;
                    this.updateAccountSummary(frame);
                    this.markPosSynced?.(frame.draftUuid);
                    this.completeSafeRetry?.('draft:'+frame.draftUuid);
                    await this.persistAccount(frame).catch(()=>{});
                } catch (e) {
                    this.scheduleSafeRetry?.('draft:'+frame.draftUuid,frame.draftUuid,'draft',frame.draftRequest||body,()=>this.saveAccountFrame(frame),e);
                this.reportPosError?.(e,'autosave_failed',frame.draftUuid);
                frame.draftError = e.message || "No se guardó esta cuenta.";
                    if (e.status === 409) frame.conflict = true;
                    if (e.status === 422) frame.draftRequest = null;
                    throw e;
                }
            })();
            this.showAccountSync(frame);
            try {
                await frame.saving;
            } finally {
                frame.saving = null;
                this.showAccountSync(frame);
            }
            if (this.snapshotJson(frame) !== frame.draftSavedJson)
                return this.saveAccountFrame(frame, false);
        },
        updateAccountSummary(frame) {
            const row = {
                ...this.accountRows.find((r) => r.uuid === frame.draftUuid),
                ...frame.meta,
                uuid: frame.draftUuid,
                items: frame.form.items.length,
                units: frame.form.items.reduce(
                    (n, l) => n + Number(l.count),
                    0,
                ),
                customer_name: frame.form.client_name || "",
                total_cents: frame.canonical?.totals.known_total_cents ?? 0,
                revision: frame.draftRevision,
            };
            const i = this.accountRows.findIndex((r) => r.uuid === row.uuid);
            if (i < 0) this.accountRows.push(row);
            else this.accountRows.splice(i, 1, row);
        },
        async selectAccount(uuid, { initial = false } = {}) {
            if (
                !this.accountsEnabled ||
                this.accountLoading ||
                uuid === this.activeAccountUuid
            )
                return;
            if (
                !initial &&
                (this.busy ||
                    this.accountMoveBusy ||
                    this.accountTokenBusy ||
                    this.priceDraft ||
                    this.captureDraft ||
                    this.paymentOpen)
            ) {
                this.accountError =
                    "Termina o cierra el diálogo actual antes de cambiar de cuenta.";
                return;
            }
            const manager = sessions.get(this.$root),
                old = this.captureAccount();
            if (old) {
                void this.persistAccount(old).catch(() => {});
                if (!old.draftClosed && !old.conflict)
                    void this.saveAccountFrame(old).catch(() => {});
            }
            ++this.consignmentGeneration;
            ++this.consignmentSelectionGeneration;
            ++this.consignmentPreviewGeneration;
            clearTimeout(this.consignmentPreviewTimer);
            this.accountLoading = true;
            this.accountError = "";
            const previousContext = [
                this.form.warehouse_location_id,
                this.form.client_type_id,
            ];
            try {
                let frame = manager.frames.get(uuid);
                const wasCached = !!frame;
                if (
                    frame?.remoteStale &&
                    !frame.saving &&
                    !frame.paying &&
                    this.snapshotJson(frame) === frame.draftSavedJson
                ) {
                    manager.frames.delete(uuid);
                    frame = null;
                }
                if (!frame) {
                    const local = await manager.vault.get(uuid);
                    let d;
                    if (local?.createRequest) {
                        frame = {
                            ...defaults(),
                            draftUuid: uuid,
                            form: local.form,
                            meta: local.meta,
                            createRequest: local.createRequest,
                            draftError: "Creación pendiente",
                        };
                    } else {
                        d = (await this.api("/accounts/" + uuid)).data;
                        if (
                            initial &&
                            ["COMPLETED", "CANCELLED", "MERGED"].includes(
                                d.account.state,
                            )
                        ) {
                            this.accountRows = this.accountRows.filter(
                                (r) => r.uuid !== uuid,
                            );
                            this.accountError =
                                "La cuenta fue cerrada desde otro dispositivo.";
                            return;
                        }
                        this.activeAccountUuid = uuid;
                        const clean = defaults();
                        this.form = blankForm(this.form);
                        for (const key of fields)
                            if (key !== "form") this[key] = clean[key] ?? null;
                        await legacy.applyDraft.call(this, d);
                        frame = { ...defaults() };
                        for (const key of fields) frame[key] = this[key];
                        frame.canonical = d;
                        frame.meta = d.account;
                        frame.draftClosed = [
                            "COMPLETED",
                            "CANCELLED",
                            "MERGED",
                        ].includes(d.account.state);
                        if (local?.schemaVersion === 2) {
                            // Redacted backups hydrate contact only from this account's authenticated projection.
                            for (const key of ['client_phone','client_address','client_email','client_permit']) {
                                if (!Object.hasOwn(local.form,key)) local.form[key] = frame.form[key] || '';
                            }
                            if (local.saved) local.saved = JSON.stringify({...JSON.parse(frame.draftSavedJson),...JSON.parse(local.saved)});
                        }
                        if (
                            local &&
                            (JSON.stringify(local.form) !==
                                JSON.stringify(frame.form) ||
                                local.request ||
                                local.customerRequest || local.actionRequest ||
                                local.tokenRequest ||
                                local.pending ||
                                local.consignmentPending)
                        ) {
                            const dirty =
                                JSON.stringify(
                                    legacy.draftSnapshot.call({
                                        ...frame,
                                        form: local.form,
                                        offer: (l) => this.offer(l),
                                    }),
                                ) !== local.saved;
                            if (
                                d.last_save_id &&
                                d.last_save_id === local.request?.request_id
                            ) {
                                frame.draftRevision = d.revision;
                                const { request_id, revision, ...saved } =
                                    local.request;
                                frame.draftSavedJson = JSON.stringify(saved);
                                frame.form = local.form;
                            } else if (dirty || local.request) {
                                Object.assign(frame, {
                                    form: local.form,
                                    draftSavedJson: local.saved,
                                    draftRevision: local.revision,
                                    draftRequest: local.request,
                                    conflict:
                                        Number(local.revision) !==
                                        Number(d.revision),
                                });
                            }
                            for (const key of [
                                "pending",
                                "consignmentMode",
                                "consignmentSelected",
                                "consignmentPending",
                                "consignmentIntent",
                                "cashReceived",
                                "paymentMethod",
                                "transferReceived",
                                "transferReference",
                                "actionRequest",
                                "tokenRequest",
                                "customerRequest",
                            ])
                                if (local[key] != null && key!=='pending' && key!=='transferReference') frame[key] = local[key];
                        }
                    }
                    manager.frames.set(uuid, frame);
                }
                this.activeAccountUuid = uuid;
                this.recordPosAction?.('account_selected',{account:uuid});
                for (const key of fields)
                    this[key] = frame[key] ?? defaults()[key] ?? null;
                this.form = frame.form;
                if (!frame.pending && !frame.draftClosed) this.form.date=posToday();
                this.accountMeta = frame.meta;
                this.accountAlias = frame.meta?.alias || "";
                this.recoveryRequired = false;
                this.draftReady = true;
                this.draftError = frame.draftError || "";
                this.accountConflict = !!frame.conflict;
                frame.form = this.form;
                frame.draftIds = this.draftIds;
                try {
                    sessionStorage.setItem(
                        "psr.pos.active." + user + "." + this.deviceId,
                        uuid,
                    );
                } catch {}
                void this.api(
                    "/accounts/" + uuid + "/activate",
                    "POST",
                    {},
                ).catch(() => {});
                if (
                    !initial &&
                    (this.catalogLoading ||
                        String(previousContext) !==
                            String([
                                this.form.warehouse_location_id,
                                this.form.client_type_id,
                            ]))
                )
                    await this.catalog();
                this.showAccountSync(frame);
                this.$nextTick(() => {
                    const strip = this.$root.querySelector?.(".account-strip"),
                        card = strip?.querySelector(
                            '[data-account-uuid="' + uuid + '"]',
                        );
                    if (strip && card) {
                        const parent = strip.getBoundingClientRect(),
                            rect = card.getBoundingClientRect();
                        if (rect.left < parent.left)
                            strip.scrollLeft -= parent.left - rect.left;
                        else if (rect.right > parent.right)
                            strip.scrollLeft += rect.right - parent.right;
                    }
                });
                if (!initial && !wasCached) await this.refreshConsignments();
            } catch (e) {
                if (old) {
                    this.activeAccountUuid = old.draftUuid;
                    for (const key of fields) this[key] = old[key];
                    this.accountMeta = old.meta;
                }
                this.accountError = e.message;
            } finally {
                this.accountLoading = false;
            }
        },
        async newAccount(internal = false) {
            if (
                !this.accountsCanCreate ||
                this.accountCreating ||
                this.accountLoading ||
                this.accountMoveBusy ||
                this.priceDraft ||
                this.captureDraft ||
                (!internal && this.accountTokenBusy) ||
                (!internal && this.busy) ||
                this.paymentOpen
            )
                return;
            const manager = sessions.get(this.$root),
                pendingCreation = [...manager.frames.values()].find(
                    (f) => f.createRequest,
                );
            if (pendingCreation) {
                await this.selectAccount(pendingCreation.draftUuid);
                try {
                    await this.saveAccountFrame(pendingCreation);
                } catch (e) {
                    this.accountError = e.message;
                }
                return;
            }
            const old = this.captureAccount();
            if (old) {
                void this.persistAccount(old).catch(() => {});
                void this.saveAccountFrame(old).catch(() => {});
            }
            const uuid = crypto.randomUUID(),
                location =
                    this.form.warehouse_location_id ||
                    this.context?.selected_location_id ||
                    (this.context?.locations?.length === 1
                        ? this.context.locations[0].id
                        : null);
            const frame = {
                ...defaults(),
                draftUuid: uuid,
                form: {
                    ...blankForm(this.form),
                    warehouse_location_id: location,
                    client_type_id:
                        this.context?.default_client_type_id ?? null,
                    customer_id: null,
                    shipping_cost: "0.00",
    client_name: "",
                    client_address: "",
                    client_phone: "",
                    client_email: "",
                    client_permit: "",
                    sale_mode: "cash",
                    mode_amounts: {},
                    discounts: {},
                    promotion_code: "",
                    season_id: null,
                },
                meta: {
                    uuid,
                    number: null,
                    alias: "",
                    color: 0,
                    state: "OPEN",
                },
                createRequest: {
                    request_id: uuid,
                    uuid,
                    location_id: location,
                },
            };
            manager.frames.set(uuid, frame);
            this.accountRows.push({
                ...frame.meta,
                total_cents: 0,
                items: 0,
                units: 0,
            });
            this.accountCreating = true;
            await this.selectAccount(uuid, { initial: internal });
            await this.persistAccount(frame);
            try {
                await this.saveAccountFrame(frame);
                await this.refreshAccounts();
            } catch (e) {
                this.accountError = e.message;
            } finally {
                this.accountCreating = false;
            }
        },
        async refreshAccounts() {
            const result = (
                await this.api(
                    "/accounts?" +
                        new URLSearchParams({
                            scope: this.accountScope,
                            q: this.accountQuery,
                            state: this.accountFilter,
                            page: this.accountPage,
                        }),
                )
            ).data;
            this.receiveAccountRows(result);
            const manager = sessions.get(this.$root);
            for (const frame of manager?.frames.values() || [])
                if (
                    frame.createRequest &&
                    !this.accountRows.some((r) => r.uuid === frame.draftUuid)
                )
                    this.accountRows.push(frame.meta);
            const current = this.accountRows.find(
                    (r) => r.uuid === this.activeAccountUuid,
                ),
                frame = manager?.frames.get(this.activeAccountUuid);
            for (const cached of manager?.frames.values() || []) {
                const remote = this.accountRows.find(
                    (r) => r.uuid === cached.draftUuid,
                );
                if (
                    remote &&
                    Number(remote.revision) > Number(cached.draftRevision)
                )
                    cached.remoteStale = true;
            }
            if (
                !current &&
                frame &&
                !frame.draftClosed &&
                !frame.createRequest &&
                !frame.saving &&
                !frame.paying
            ) {
                try {
                    const remote = (
                        await this.api("/accounts/" + frame.draftUuid)
                    ).data;
                    if (
                        ["COMPLETED", "CANCELLED", "MERGED"].includes(
                            remote.account.state,
                        )
                    ) {
                        frame.meta = remote.account;
                        frame.draftClosed = true;
                        frame.draftError =
                            "La cuenta se cerró desde otro dispositivo. Tus partidas locales siguen en el respaldo.";
                        this.accountMeta = remote.account;
                        this.showAccountSync(frame);
                    }
                } catch (e) {
                    if (e.status === 404) {
                        frame.conflict = true;
                        frame.draftError =
                            "La cuenta dejó de estar disponible para tu usuario. Conservamos el respaldo local.";
                        this.showAccountSync(frame);
                    }
                }
            }
            if (
                current &&
                frame &&
                Number(current.revision) > Number(frame.draftRevision) &&
                !frame.saving
            ) {
                if (this.snapshotJson(frame) !== frame.draftSavedJson) {
                    frame.conflict = true;
                    frame.draftError = "La cuenta cambió en otro dispositivo.";
                    this.showAccountSync(frame);
                } else {
                    frame.remoteStale = true;
                    if (
                        !this.busy &&
                        !this.paymentOpen &&
                        !this.priceDraft &&
                        !this.captureDraft &&
                        !document.querySelector?.(".pos dialog[open]")
                    ) {
                        this.activeAccountUuid = null;
                        await this.selectAccount(frame.draftUuid);
                        this.accountToast =
                            "Cuenta actualizada desde otro dispositivo.";
                    }
                }
            }
        },
        openAccountShipping() {
            if (!this.activeAccountUuid || this.accountLoading || this.busy) return;
            this.accountError = this.accountEditable && !this.consignmentMode ? '' : 'Vuelve a selección de una cuenta de venta para modificar el envío.';
            this.showDialog('accountOptionsDialog');
            if (this.accountEditable && !this.consignmentMode) this.$nextTick(()=>{this.$refs.accountShipping?.focus();this.$refs.accountShipping?.select();});
        },
        printAccountReceipt() {
            return this.downloadAccountReceipt(true);
        },
        async downloadAccountReceipt(print = false) {
            const uuid = this.activeAccountUuid, number = this.accountMeta?.number || uuid;
            if (!uuid || this.accountLoading || this.busy || this.accountReceiptBusy) return;
            // Open during the user's gesture so printing survives asynchronous saving/fetching.
            const preview = print ? window.open('about:blank', '_blank') : null;
            if (print && !preview) {
                this.accountError = 'Permite las ventanas emergentes de este sitio para imprimir la nota. También puedes descargar el PDF.';
                return;
            }
            if (preview) {
                preview.opener = null;
                preview.document.title = 'Nota de cuenta '+number;
                preview.document.body.textContent = 'Preparando nota para imprimir…';
            }
            this.accountReceiptBusy = true;
            this.accountError = '';
            let url;
            try {
                if (this.accountEditable) await this.flushDraft(true);
                if (this.activeAccountUuid !== uuid) { preview?.close(); return; }
                const response = await fetch(this.base+'/accounts/'+uuid+'/receipt.pdf', {credentials:'same-origin',headers:{...accessHeaders(),Accept:'application/json, application/pdf'}});
                if (!response.ok || !response.headers.get('content-type')?.includes('application/pdf')) {
                    let message = response.status === 401 || response.redirected ? 'Tu sesión venció. Inicia sesión de nuevo para obtener la nota.' : 'No se pudo generar la nota. Reintenta; si continúa, revisa el error del servidor.';
                    try { message = (await response.json()).message || message; } catch {}
                    throw Error(message);
                }
                url = URL.createObjectURL(await response.blob());
                if (preview) {
                    if (preview.closed) return;
                    const frame = preview.document.createElement('iframe');
                    frame.title = 'Nota de cuenta '+number;
                    frame.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;border:0';
                    frame.addEventListener('load', () => {
                        try { frame.contentWindow.focus(); frame.contentWindow.print(); }
                        catch { this.accountError = 'La nota está abierta. Usa el botón Imprimir del visor PDF.'; }
                    }, {once:true});
                    frame.src = url;
                    preview.document.body.replaceChildren(frame);
                } else {
                    const anchor = document.createElement('a');
                    anchor.href = url; anchor.download = 'Nota-cuenta-'+number+'.pdf'; anchor.click();
                }
            } catch (error) {
                preview?.close();
                this.accountError = error.message;
            } finally {
                this.accountReceiptBusy = false;
                if (url) setTimeout(() => URL.revokeObjectURL(url), print ? 600000 : 60000);
            }
        },
        async closeCurrentAccount() {
            if (!this.accountMeta?.permissions?.cancel || this.accountLoading || this.busy) return;
            if (this.form.items.length && !window.confirm(this.activeAccountLabel+' · '+this.itemCount+' unidades · '+this.money(this.total)+' ¿Cerrar esta cuenta sin realizar una venta?')) return;
            return this.accountAction('cancel');
        },
        async accountAction(action) {
            const frame = this.captureAccount();
            if (!frame || frame.actionBusy) return;
            frame.actionBusy = true;
            const values = {
                alias: this.accountAlias,
                reason: action === "cancel" ? null : this.accountReason,
                user_id: this.accountTargetUser || null,
            };
            try {
                await this.persistAccount(frame);
                await this.saveAccountFrame(frame);
                frame.actionRequest ??= {
                    action,
                    body: {
                        request_id: crypto.randomUUID(),
                        revision: frame.draftRevision,
                        ...values,
                    },
                };
                if (frame.actionRequest.action !== action)
                    throw Error(
                        "Reintenta primero la acción pendiente de esta cuenta.",
                    );
                await this.persistAccount(frame);
                const d = (
                    await this.api(
                        "/accounts/" + frame.draftUuid + "/" + action,
                        "POST",
                        frame.actionRequest.body,
                    )
                ).data;
                frame.actionRequest = null;
                if (d.transferred || action === "cancel") {
                    frame.draftClosed = true;
                    if (d.account) frame.meta = d.account;
                    await this.persistAccount(frame);
                    if (this.activeAccountUuid !== frame.draftUuid) {
                        await this.refreshAccounts();
                        return;
                    }
                    this.closeDialog("accountOptionsDialog");
                    this.activeAccountUuid = null;
                    await this.refreshAccounts();
                    const next = this.accountRows.find(
                        (r) => r.uuid !== frame.draftUuid,
                    );
                    if (next) await this.selectAccount(next.uuid);
                    else await this.newAccount();
                    return;
                }
                frame.meta = d.account;
                frame.draftRevision = d.revision;
                frame.canonical = d;
                if (this.activeAccountUuid === frame.draftUuid) {
                    this.accountMeta = d.account;
                    this.draftRevision = d.revision;
                    this.accountAlias = d.account.alias || "";
                }
                await this.persistAccount(frame);
                await this.refreshAccounts();
            } catch (e) {
                if (e.status === 422 || e.status === 403 || e.status === 404)
                    frame.actionRequest = null;
                if (e.status === 409) frame.conflict = true;
                this.accountError = e.message;
            } finally {
                frame.actionBusy = false;
            }
        },
        async loadAccountInventory() {
            const uuid = this.activeAccountUuid;
            try {
                const result = (
                    await this.api("/accounts/" + uuid + "/inventory")
                ).data;
                if (this.activeAccountUuid === uuid) {
                    this.accountInventory = result;
                    this.showDialog("accountInventoryDialog");
                }
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async loadAccountRecipients() {
            try {
                this.accountRecipients = (
                    await this.api(
                        "/accounts/" + this.activeAccountUuid + "/recipients",
                    )
                ).data;
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async openAccountMove(operation = null) {
            if (!this.accountEditable) return;
            if (this.accountMoveRequest?.preview === false) {
                this.showDialog("accountMoveDialog");
                return;
            }
            if (operation && (!['move', 'split', 'merge'].includes(operation) || !this.accountMeta?.permissions?.[operation])) {
                this.accountError = 'No tienes permiso para esta operación entre cuentas.';
                return;
            }
            this.accountMovePreview = null;
            this.accountMoveRequest = null;
            this.accountMoveOperation = operation ||
                ["move", "split", "merge"].find(
                    (action) => this.accountMeta?.permissions?.[action],
                ) || "move";
            this.accountMoveSources = [];
            this.accountMoveQuantities = {};
            this.accountMoveTarget = "";
            this.accountMoveReason = "";
            this.accountError = '';
            try {
                await this.refreshAccounts();
                this.showDialog("accountMoveDialog");
            } catch (error) {
                this.accountError = error.message;
            }
        },
        async previewAccountMove() {
            if (this.accountMoveBusy) return;
            this.accountMoveBusy = true;
            this.accountError = "";
            try {
                await this.flushDraft(true);
                const manager = sessions.get(this.$root);
                const sourceUuids =
                    this.accountMoveOperation === "merge"
                        ? [this.activeAccountUuid, ...this.accountMoveSources]
                        : [this.activeAccountUuid];
                const sources = [];
                for (const uuid of [...new Set(sourceUuids)]) {
                    const cached = manager.frames.get(uuid);
                    if (cached) await this.saveAccountFrame(cached);
                    const d = (await this.api("/accounts/" + uuid)).data;
                    sources.push({
                        uuid,
                        revision: d.revision,
                        lines:
                            uuid === this.activeAccountUuid
                                ? Object.fromEntries(
                                      Object.entries(this.accountMoveQuantities)
                                          .filter(([, n]) => Number(n) > 0)
                                          .map(([k, n]) => [k, Number(n)]),
                                  )
                                : {},
                    });
                }
                const newTarget = !this.accountMoveTarget;
                let target = null;
                if (!newTarget) {
                    const cached = manager.frames.get(this.accountMoveTarget);
                    if (cached) await this.saveAccountFrame(cached);
                    target = (
                        await this.api("/accounts/" + this.accountMoveTarget)
                    ).data;
                }
                this.accountMoveRequest = {
                    request_id: crypto.randomUUID(),
                    operation: this.accountMoveOperation,
                    sources,
                    target_uuid: target?.uuid || crypto.randomUUID(),
                    target_revision: target?.revision ?? null,
                    new_target: newTarget,
                    price_policy: this.accountMovePrice,
                    promotion_policy: this.accountMovePromotion,
                    reason: this.accountMoveReason,
                    preview: true,
                };
                this.accountMovePreview = (
                    await this.api(
                        "/accounts/reorganize",
                        "POST",
                        this.accountMoveRequest,
                    )
                ).data;
            } catch (e) {
                this.accountError = e.message;
                this.accountMovePreview = null;
            } finally {
                this.accountMoveBusy = false;
            }
        },
        async commitAccountMove() {
            if (!this.accountMovePreview || this.accountMoveBusy) return;
            this.accountMoveBusy = true;
            try {
                this.accountMoveRequest.preview = false;
                this.accountMoveRequest.preview_hash =
                    this.accountMovePreview.preview_hash;
                await sessions.get(this.$root).vault.put("operation", {
                    request: JSON.parse(
                        JSON.stringify(this.accountMoveRequest),
                    ),
                    preview: this.accountMovePreview,
                });
                const result = (
                    await this.api(
                        "/accounts/reorganize",
                        "POST",
                        this.accountMoveRequest,
                    )
                ).data;
                const manager = sessions.get(this.$root);
                for (const uuid of result.affected) {
                    const frame = manager.frames.get(uuid);
                    if (frame) clearTimeout(frame.timer);
                    manager.frames.delete(uuid);
                    await manager.vault.put(uuid, null);
                }
                this.activeAccountUuid = null;
                await this.refreshAccounts();
                await this.selectAccount(result.target_uuid, { initial: true });
                this.closeDialog("accountMoveDialog");
                this.accountMovePreview = null;
                this.accountMoveRequest = null;
                await manager.vault.put("operation", null);
                this.accountToast =
                    "Operación completada. Revisa los importes y promociones de las cuentas.";
            } catch (e) {
                if ([403, 404, 409, 422].includes(e.status)) {
                    this.accountMoveRequest = null;
                    this.accountMovePreview = null;
                    await sessions.get(this.$root).vault.put("operation", null);
                }
                this.accountError = e.message;
            } finally {
                this.accountMoveBusy = false;
            }
        },
        async shareAccountReceipt() {
            const uuid=this.activeAccountUuid;
            if (!uuid || this.receiptShareBusy || this.accountLoading || this.busy) return;
            this.receiptShareBusy=true;this.receiptShareError='';this.accountError='';this.receiptShare=null;
            this.receiptSharePhone = this.form.client_phone || '';
            try {
                if (this.accountEditable) await this.flushDraft(true);
                if (uuid!==this.activeAccountUuid) return;
                const link=(await this.api('/receipt-share','POST',{type:'account',id:uuid})).data;
                if (uuid!==this.activeAccountUuid) return;
                this.receiptShare=link;
                this.closeDialog('accountOptionsDialog');
                this.showDialog('receiptShareDialog');
            } catch(error) {this.accountError=error.message;this.receiptShareError=error.message;}
            finally {this.receiptShareBusy=false;}
        },
        async shareReceipt() {
            if (!this.selected?.receipt || this.receiptShareBusy) return;
            this.receiptShareBusy = true;
            this.receiptShareError = "";
            this.receiptShare = null;
            const selected = this.selected;
            this.receiptSharePhone = selected.receipt.customer?.phone || selected.customer?.phone || selected.sale?.client_phone || '';
            try {
                const type = selected.checkout ? "checkout" : "sale",
                    id = String(
                        selected.checkout?.uuid ||
                            selected.sale?.id ||
                            selected.receipt.sale_id ||
                            "",
                    );
                const link = (
                    await this.api("/receipt-share", "POST", { type, id })
                ).data;
                if (this.selected === selected) {
                    this.receiptShare = link;
                    this.showDialog("receiptShareDialog");
                }
            } catch (e) {
                this.receiptShareError = e.message;
            } finally {
                this.receiptShareBusy = false;
            }
        },
        async copyReceiptLink() {
            try {
                await navigator.clipboard.writeText(this.receiptShare.url);
                this.accountToast = "Enlace de la nota copiado.";
            } catch {
                this.$refs.receiptShareUrl?.select();
                this.receiptShareError = "Selecciona y copia el enlace.";
            }
        },
        receiptWhatsapp() {
            const raw = this.receiptSharePhone.trim();
            const international = /^(\+|00)/.test(raw);
            let phone = raw.replace(/[\s()+.-]/g, '').replace(/^00/, '');
            if (phone.length === 10 && !international) phone = '52' + phone;
            if (raw && !(international ? /^[1-9]\d{7,14}$/ : /^[1-9]\d{10,14}$/).test(phone)) return null;
            return (
                "https://wa.me/" + phone + "?text=" +
                encodeURIComponent(
                    "Pirotecnia San Rafael · Tu nota de venta " +
                        (this.receiptShare?.folio || "") +
                        " " +
                        (this.receiptShare?.url || ""),
                )
            );
        },
        async resolveAccountConflict() {
            const frame = this.captureAccount();
            if (!frame) return;
            try {
                this.accountConflictServer = (
                    await this.api("/accounts/" + frame.draftUuid)
                ).data;
                this.showDialog("accountConflictDialog");
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async useServerAccountVersion() {
            const frame = this.captureAccount(),
                d = this.accountConflictServer;
            if (!frame || !d || d.uuid !== frame.draftUuid) return;
            try {
                await legacy.applyDraft.call(this, d);
                frame.conflict = false;
                frame.draftError = "";
                frame.draftRequest = null;
                frame.actionRequest = null;
                for (const key of fields) frame[key] = this[key];
                frame.meta = d.account;
                frame.canonical = d;
                this.accountMeta = d.account;
                this.accountConflict = false;
                await this.persistAccount(frame);
                this.closeDialog("accountConflictDialog");
                this.showAccountSync(frame);
                await this.finishServerCartRecovery?.(frame.draftUuid);
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async rebaseAccountChanges() {
            const frame = this.captureAccount(),
                d = this.accountConflictServer;
            if (!frame || !d || d.uuid !== frame.draftUuid) return;
            if (d.account.state !== "OPEN") {
                this.accountError =
                    "La cuenta del servidor ya no está en selección. Puedes conservar el respaldo o cargar su estado final.";
                return;
            }
            if (
                !window.confirm(
                    "¿Guardar tus partidas y datos locales como la nueva versión de esta cuenta? Revisa las diferencias antes de continuar.",
                )
            )
                return;
            frame.draftRevision = d.revision;
            frame.conflict = false;
            frame.draftRequest = null;
            frame.actionRequest = null;
            this.draftRevision = d.revision;
            this.accountConflict = false;
            frame.meta = d.account;
            this.accountMeta = d.account;
            try {
                await this.saveAccountFrame(frame);
                this.closeDialog("accountConflictDialog");
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async scanAccountToken(code) {
            try {
                const token = (
                    await this.api("/accounts/tokens/scan", "POST", { code })
                ).data;
                if (token.uuid) {
                    await this.selectAccount(token.uuid);
                    this.accountToast =
                        "Ficha " +
                        token.number +
                        " · " +
                        this.activeAccountLabel;
                } else {
                    this.accountToken = token;
                    this.showDialog("accountTokenDialog");
                }
                return {
                    status: "recognized",
                    cart_eligible: false,
                    message:
                        "Ficha " +
                        token.number +
                        (token.uuid
                            ? " · Cuenta seleccionada"
                            : " disponible. Elige una cuenta."),
                    identity: { kind: "pos_account_token" },
                    product: {
                        name: "Ficha " + token.number,
                        sku: "FICHA-" + token.number,
                    },
                };
            } catch (e) {
                this.accountError = e.message;
                return {
                    status: "blocked",
                    cart_eligible: false,
                    message: e.message,
                };
            }
        },
        async assignAccountToken(create = false) {
            if (!this.accountToken || this.accountTokenBusy) return;
            this.accountTokenBusy = true;
            try {
                if (create) await this.newAccount(true);
                const frame = this.captureAccount();
                if (!frame) throw Error("Selecciona una cuenta.");
                await this.flushDraft(true);
                frame.tokenRequest ??= {
                    request_id: crypto.randomUUID(),
                    action: "assign",
                    uuid: frame.draftUuid,
                    revision: frame.draftRevision,
                };
                const d = (
                    await this.api(
                        "/accounts/tokens/" + this.accountToken.id,
                        "POST",
                        frame.tokenRequest,
                    )
                ).data;
                frame.tokenRequest = null;
                frame.draftRevision = d.revision;
                this.draftRevision = d.revision;
                frame.meta = d.account;
                this.accountMeta = d.account;
                await this.persistAccount(frame);
                this.accountToast =
                    "Ficha " +
                    this.accountToken.number +
                    " asociada a " +
                    this.activeAccountLabel;
                this.closeDialog("accountTokenDialog");
                this.accountToken = null;
            } catch (e) {
                this.accountError = e.message;
            } finally {
                this.accountTokenBusy = false;
            }
        },
        async loadAccountTokens() {
            try {
                this.accountTokenRows = (
                    await this.api(
                        "/accounts/tokens?" +
                            new URLSearchParams({
                                location_id: this.form.warehouse_location_id,
                                from: this.accountTokenFrom,
                                to: this.accountTokenTo,
                            }),
                    )
                ).data.data;
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async generateAccountTokens() {
            if (this.accountTokenBusy) return;
            this.accountTokenBusy = true;
            try {
                await this.api("/accounts/tokens", "POST", {
                    request_id: crypto.randomUUID(),
                    location_id: this.form.warehouse_location_id,
                    from: Number(this.accountTokenFrom),
                    to: Number(this.accountTokenTo),
                });
                await this.loadAccountTokens();
            } catch (e) {
                this.accountError = e.message;
            } finally {
                this.accountTokenBusy = false;
            }
        },
        async setAccountTokenEnabled(token) {
            try {
                await this.api("/accounts/tokens/" + token.id, "POST", {
                    request_id: crypto.randomUUID(),
                    action: token.enabled ? "disable" : "enable",
                });
                await this.loadAccountTokens();
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async releaseAccountToken() {
            const frame = this.captureAccount(),
                token = frame?.meta?.token;
            if (!token) return;
            try {
                await this.flushDraft(true);
                const d = (
                    await this.api("/accounts/tokens/" + token.id, "POST", {
                        request_id: crypto.randomUUID(),
                        action: "release",
                        uuid: frame.draftUuid,
                        revision: frame.draftRevision,
                        reason: this.accountTokenReason,
                    })
                ).data;
                frame.draftRevision = d.revision;
                frame.meta = d.account;
                this.accountMeta = d.account;
                this.draftRevision = d.revision;
                await this.persistAccount(frame);
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async printAccountTokens() {
            try {
                const response = await fetch(
                    this.base +
                        "/accounts/tokens/pdf?" +
                        new URLSearchParams({
                            location_id: this.form.warehouse_location_id,
                            from: this.accountTokenFrom,
                            to: this.accountTokenTo,
                        }),
                    {
                        credentials: "same-origin",
                        headers: {
                            Accept: "application/pdf",
                            "X-POS-Device": this.deviceId,
                        },
                    },
                );
                if (!response.ok)
                    throw Error(
                        "No se pudieron generar las fichas. Revisa permisos y rango.",
                    );
                const url = URL.createObjectURL(await response.blob()),
                    a = document.createElement("a");
                a.href = url;
                a.download = "Fichas-POS.pdf";
                a.click();
                setTimeout(() => URL.revokeObjectURL(url), 30000);
            } catch (e) {
                this.accountError = e.message;
            }
        },
        async saveAccountPayment(fromPayment) {
            if (!this.pending) this.form.date=posToday();
            const frame = this.captureAccount();
            if (!frame || frame.paying) return;
            const payment = {
                date: this.form.date,
                cash_received_cents: Number(
                    this.paymentMethod === 'pending' ? 0n : (fromPayment ? this.cashCents : this.dueNow),
                ),
                expected_total_cents: Number(this.total),
                physical_stock_confirmed: this.physicalConfirmed,
                method: this.paymentMethod,
                transfer_received_cents: this.paymentMethod === 'pending' ? 0 : Number(this.transferCents),
                total_weight_kg: this.saleWeight(),
                transfer_reference: this.transferReference || null,
                ...(frame.meta?.state === 'READY_FOR_CHECKOUT' && !this.form.customer_id ? {customer_details: {
                    name: this.form.client_name.trim() || 'Venta al público',
                    address: this.form.client_address || '', phone: this.form.client_phone || '',
                    email: this.form.client_email || null, permit: this.form.client_permit || '',
                }} : {}),
            };
            frame.paying = true;
            try {
                if (!frame.pending) {
                    await this.saveAccountFrame(frame);
                    frame.checkoutPreviousState = frame.meta.state;
                    frame.pending = {
                        ...payment,
                        revision: frame.draftRevision,
                    };
                    frame.meta = {
                        ...frame.meta,
                        state: "CHECKOUT_IN_PROGRESS",
                    };
                    await this.persistAccount(frame);
                }
                this.showAccountSync(frame);
                const r = (
                    await this.api(
                        "/drafts/" + frame.draftUuid + "/confirm",
                        "POST",
                        frame.pending,
                    )
                ).data;
                frame.selected = r;
                frame.pending = null;
                frame.draftClosed = true;
                frame.meta = { ...frame.meta, state: "COMPLETED" };
                frame.form.items = [];
                this.updateAccountSummary(frame);
                this.markPosSynced?.(frame.draftUuid);
                this.completeSafeRetry?.('draft:'+frame.draftUuid);
                await this.persistAccount(frame);
                if (this.activeAccountUuid === frame.draftUuid) {
                    this.selected = r;
                    this.draftClosed = true;
                    this.pending = null;
                    this.accountMeta = frame.meta;
                    this.status =
                        "✓ " + this.activeAccountLabel + " finalizada.";
                }
                await this.refreshAccounts();
            } catch (e) {
                if (e.status === 422) {
                    frame.pending = null;
                    frame.meta = {
                        ...frame.meta,
                        state:
                            frame.checkoutPreviousState ||
                            frame.canonical?.account?.state ||
                            "OPEN",
                    };
                }
                if (e.status === 409) frame.conflict = true;
                frame.draftError = e.message;
                this.showAccountSync(frame);
                throw e;
            } finally {
                frame.paying = false;
            }
        },
        async resetDraft() {
            if (!this.accountsEnabled) return legacy.resetDraft.call(this);
            const frame = this.captureAccount();
            if (frame) {
                frame.draftClosed = true;
                frame.meta = { ...frame.meta, state: "COMPLETED" };
            }
            await this.refreshAccounts();
            await this.newAccount(true);
        },
        async recoverDraft() {
            if (!this.accountsEnabled) return legacy.recoverDraft.call(this);
            return this.resolveAccountConflict();
        },
        async changeCartRetention() {
            if (this.accountsEnabled) {
                this.keepCart = true;
                return;
            }
            return legacy.changeCartRetention.call(this);
        },
        async openRequestSale() {
            if (!this.accountsEnabled) return legacy.openRequestSale.call(this);
            const uuid = new URLSearchParams(window.location.search).get(
                "solicitud_venta",
            );
            if (!uuid) return;
            try {
                await this.api("/accounts/" + uuid + "/adopt", "POST", {});
                await this.selectAccount(uuid, { initial: true });
                const url = new URL(window.location.href);
                url.searchParams.delete("solicitud_venta");
                window.history.replaceState(
                    null,
                    "",
                    url.pathname + url.search + url.hash,
                );
            } catch (e) {
                this.accountError = e.message;
            }
        },
        accountProductAdded() {
            if (!this.accountsEnabled) return;
            this.accountToast =
                "✓ Producto agregado a " + this.activeAccountLabel;
            const frame = this.captureAccount();
            this.queueDraftSave();
            clearTimeout(this.accountToastTimer);
            this.accountToastTimer = setTimeout(
                () => (this.accountToast = ""),
                2200,
            );
        },
        async accountKeydown(event) {
            if (
                !this.accountsEnabled ||
                !this.accountShortcuts ||
                !event.altKey ||
                event.ctrlKey ||
                event.metaKey ||
                event.isComposing ||
                document.querySelector(".pos dialog[open]")
            )
                return;
            const k = (
                event.code?.match(/^Key([A-Z])$/)?.[1] ||
                event.code?.match(/^Digit([1-9])$/)?.[1] ||
                event.key
            ).toLowerCase();
            if (event.repeat) return;
            if (
                ["INPUT", "TEXTAREA", "SELECT"].includes(
                    event.target?.tagName,
                ) ||
                event.target?.isContentEditable
            ) {
                if (k === "arrowleft" || k === "arrowright") return;
            }
            if (
                ![
                    "n",
                    "b",
                    "c",
                    "m",
                    "l",
                    "x",
                    "p",
                    "e",
                    "arrowleft",
                    "arrowright",
                    ..."123456789",
                ].includes(k)
            )
                return;
            event.preventDefault();
            if (k === "n") return this.newAccount();
            if (k === "b") return this.$refs.searchInput?.focus();
            if (k === "c") return this.openPayment();
            if (k === "m") return this.openAccountMove();
            if (k === "l") return this.showDialog("accountsDialog");
            if (k === "x") return this.closeCurrentAccount();
            if (k === "p") return this.printAccountReceipt();
            if (k === "e") return this.openAccountShipping();
            const index = this.accountRows.findIndex(
                    (r) => r.uuid === this.activeAccountUuid,
                ),
                target = /^[1-9]$/.test(k)
                    ? Number(k) - 1
                    : (index +
                          (k === "arrowright" ? 1 : -1) +
                          this.accountRows.length) %
                      this.accountRows.length;
            if (this.accountRows[target])
                return this.selectAccount(this.accountRows[target].uuid);
        },
        destroyAccounts() {
            const m = sessions.get(this.$root);
            if (m) {
                m.disposed = true;
                clearInterval(m.poll);
                for (const f of m.frames.values()) {
                    clearTimeout(f.timer);
                    void this.persistAccount(f).catch(() => {});
                }
                Promise.allSettled(
                    [...m.frames.values()].map((f) => this.persistAccount(f)),
                ).finally(() => m.vault.close());
                sessions.delete(this.$root);
            }
            clearTimeout(this.accountToastTimer);
        },
    };
}

/** Internal frame access for recovery/scheduling; never serializes the vault key or applies another account's response. */
export function posAccountFrame(root,uuid){return sessions.get(root)?.frames.get(uuid)||null;}
export async function restorePosAccountVault(root,factory){const manager=sessions.get(root);if(manager?.vault.failed)manager.vault=await factory();}
