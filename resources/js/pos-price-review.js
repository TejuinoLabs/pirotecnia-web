import { posPriceTier } from './pos-price-tier.js';
const inFlight = new WeakMap();
const accountOf = (m) => m.activeAccountUuid || m.draftUuid;
const sameOrigin = (m, d) =>
    accountOf(m) === d.origin.account &&
    String(m.form.warehouse_location_id) === String(d.origin.location) &&
    String(m.form.client_type_id || "") === String(d.origin.type || "");
export function posPriceReview() {
    return {
        priceReviews: [],
        rememberPriceReview(d) {
            if (this.priceDraft === d) {
                d.input = this.priceInput;
                d.reason = this.priceReason;
            }
            d.modifiedAt = Date.now();
            if (!this.priceReviews.some((r) => r.id === d.id))
                this.priceReviews.push(d);
            this.protectPosState?.();
        },
        async confirmPrice(saveCatalog = false) {
            const d = this.priceDraft;
            if (!d || this.pending) return;
            if (d.request && saveCatalog) return this.retryCatalogPrice(true);
            const raw = String(this.priceInput).trim().replace(",", ".");
            if (
                !/^\d{1,9}(?:\.\d{1,2})?$/.test(raw) ||
                (this.cents(raw) === 0n &&
                    !(
                        this.context?.can_override_prices ||
                        this.context?.can_request_exceptions
                    ))
            ) {
                this.priceError =
                    "Captura un precio válido; cero requiere autorización, con máximo dos decimales.";
                return;
            }
            const price = this.money(this.cents(raw)).slice(1),
                configured = this.cents(d.offer.unit_price || "0") > 0n;
            if (
                configured &&
                this.cents(price) !== this.cents(d.offer.unit_price) &&
                !(
                    this.context?.can_override_prices ||
                    this.context?.can_request_exceptions
                )
            ) {
                this.priceError =
                    "La modificación del precio requiere autorización.";
                return;
            }
            this.rememberPriceReview(d);
            if (!saveCatalog)
                return this.finishPriceReview(d, {
                    price,
                    manual:
                        !configured ||
                        this.cents(price) !== this.cents(d.offer.unit_price),
                    notes: d.reason || null,
                });
            if (!this.context?.can_save_prices) {
                this.priceError =
                    "No tienes permiso para modificar precios del catálogo.";
                return;
            }
            d.request = {
                ...(d.origin.type ? { client_type_id: d.origin.type } : {}),
                request_id: crypto.randomUUID(),
                location_id: d.origin.location,
                product_id:
                    d.offer.product_id || d.product.product_id || d.product.id,
                ...(d.offer.presentation_id
                    ? { presentation_id: d.offer.presentation_id }
                    : {}),
                price_tier: posPriceTier(d.offer),
                expected_price: d.offer.unit_price || "0.00",
                unit_price: price,
            };
            d.state = "LOCAL_PENDING";
            d.createdAt = Date.now();
            d.attempts = 0;
            return this.retryCatalogPrice(true);
        },
        async retryCatalogPrice(addAfter = false, review = null) {
            const d = review || this.priceDraft;
            if (!d?.request) return;
            if (addAfter && sameOrigin(this, d) && this.priceDraft === d)
                d.autoAdd = true;
            if (d.state === "CONFIRMED" && d.result) {
                if (addAfter && this.priceDraft === d && sameOrigin(this, d))
                    return this.finishPriceReview(
                        d,
                        {
                            price: d.result.unit_price,
                            manual: false,
                            notes: d.reason || null,
                        },
                        d.savedOffer,
                    );
                return;
            }
            if (inFlight.has(d)) return inFlight.get(d);
            const pending = (async () => {
                d.state = "SYNCING";
                d.attempts = (d.attempts || 0) + 1;
                if (this.priceDraft === d) {
                    this.priceSaving = true;
                    this.priceError = "";
                }
                this.rememberPriceReview(d);
                this.recordPosAction?.("price_save_started", {
                    operationId: d.request.request_id,
                    account: d.origin.account,
                });
                try {
                    await this.protectPosState?.();
                    const result = (
                        await this.api("/prices", "POST", d.request)
                    ).data;
                    d.result = result;
                    d.state = "CONFIRMED";
                    d.lastError = null;
                    d.savedOffer = {
                        ...d.offer,
                        unit_price: result.unit_price,
                        requires_price: false,
                        ...(result.presentation_id
                            ? { presentation_id: result.presentation_id }
                            : {}),
                    };
                    // A catalog acknowledgement never edits a captured cart price. Each cart keeps its own quote.
                    if (
                        String(this.form.client_type_id || "") ===
                        String(d.origin.type || "")
                    )
                        for (const p of this.visibleProducts || [])
                            for (const o of p.price_options || [])
                                if (
                                    (o.product_id || p.product_id || p.id) ===
                                        result.product_id &&
                                    (o.price_tier || o.key) ===
                                        result.price_tier
                                ) {
                                    o.unit_price = result.unit_price;
                                    o.requires_price = false;
                                }
                    this.recordPosAction?.("price_save_confirmed", {
                        operationId: d.request.request_id,
                        account: d.origin.account,
                    });
                    this.completeSafeRetry?.("price:" + d.id);
                    if (
                        d.autoAdd &&
                        !d.added &&
                        this.priceDraft === d &&
                        sameOrigin(this, d)
                    )
                        this.finishPriceReview(
                            d,
                            {
                                price: result.unit_price,
                                manual: false,
                                notes: d.reason || null,
                            },
                            d.savedOffer,
                        );
                    else
                        this.posNotice =
                            "Precio de catálogo confirmado. El carrito conserva su precio capturado.";
                } catch (e) {
                    d.lastError = {
                        kind: e.kind || "UNKNOWN_CONFIRMATION",
                        status: e.status || 0,
                        correlationId: e.correlationId,
                    };
                    d.state =
                        e.confirmation === "rejected"
                            ? "REJECTED"
                            : "UNKNOWN_RESULT";
                    d.autoAdd = false;
                    if (this.priceDraft === d)
                        this.priceError =
                            e.message +
                            " El carrito se conserva. Puedes usar un precio temporal, dejarlo pendiente o cerrar.";
                    this.reportPosError?.(e, "save_price", d.origin.account);
                    this.scheduleSafeRetry?.(
                        "price:" + d.id,
                        d.origin.account,
                        "price",
                        d.request,
                        () => this.retryCatalogPrice(false, d),
                        e,
                    );
                    if (
                        e.confirmation === "rejected" &&
                        ![429].includes(e.status)
                    ) {
                        d.rejectedRequest = d.request;
                        d.request = null;
                    }
                    await this.protectPosState?.();
                } finally {
                    if (this.priceDraft === d) this.priceSaving = false;
                    await this.protectPosState?.();
                }
            })();
            inFlight.set(d, pending);
            try {
                return await pending;
            } finally {
                inFlight.delete(d);
            }
        },
        finishPriceReview(d, options, offer = d.offer) {
            if (d.added) return;
            if (!sameOrigin(this, d)) {
                d.autoAdd = false;
                this.posNotice =
                    "El precio sigue ligado a su cuenta de origen. No agregamos productos a otra cuenta.";
                return;
            }
            const line = this.form.items.find(
                (l) => l.line_uuid && l.line_uuid === d.originalLineUuid,
            );
            if (
                d.edit &&
                line &&
                d.originalLineCount !== undefined &&
                line.count !== d.originalLineCount
            ) {
                this.priceError =
                    "La cantidad del carrito cambió. Cierra esta revisión y revisa la partida actual.";
                return;
            }
            d.autoAdd = false;
            const result = this.appendLine(d.product, offer, d.amount, {
                ...options,
                edit: d.edit,
            });
            if (result?.status !== "added") return;
            d.added = true;
            d.addedAt = Date.now();
            this.recordPosAction?.("price_line_added", {
                account: d.origin.account,
                operationId: d.id,
            });
            if (this.priceDraft === d) {
                this.priceDraft = null;
                this.priceSaving = false;
                this.$refs.priceDialog.close();
            }
            this.queueDraftSave();
            this.protectPosState?.();
        },
        existingPrice() {
            const d = this.priceDraft;
            if (d && !d.offer.requires_price)
                this.finishPriceReview(d, {
                    price: d.offer.unit_price,
                    manual: false,
                });
        },
        pendingPrice() {
            const d = this.priceDraft;
            if (d) {
                this.rememberPriceReview(d);
                this.finishPriceReview(d, { pending: true });
            }
        },
        onPriceDialogClosed() {
            if (this.priceDraft && !this.$refs.priceDialog?.open) {
                this.recordPosAction?.("price_dialog_closed", {
                    account: this.priceDraft.origin.account,
                });
                this.cancelPrice();
            }
        },
        cancelPrice() {
            const d = this.priceDraft;
            if (d) {
                this.rememberPriceReview(d);
                d.autoAdd = false;
            }
            this.finishScannerReview?.({
                status: "cancelled",
                message:
                    "Revisión cerrada. El carrito y las operaciones pendientes se conservan.",
            });
            this.priceDraft = null;
            this.priceSaving = false;
            this.priceError = "";
            this.$refs.priceDialog.close();
            this.protectPosState?.();
        },
        reopenPriceReview(d) {
            if (!sameOrigin(this, d)) {
                this.posNotice =
                    "Selecciona primero la cuenta de origen para revisar este precio.";
                return;
            }
            this.priceDraft = d;
            this.priceInput = d.input || d.request?.unit_price || "";
            this.priceReason = d.reason || "";
            this.priceSaving = inFlight.has(d);
            this.priceError = d.lastError
                ? "El guardado de catálogo sigue pendiente. Reintenta la misma operación."
                : "";
            this.showDialog("priceDialog");
        },
    };
}
