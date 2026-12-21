const origin = (m) => ({
    account: m.activeAccountUuid || m.draftUuid,
    location: m.form.warehouse_location_id,
    type: m.form.client_type_id || null,
});
const same = (m, d) => JSON.stringify(origin(m)) === JSON.stringify(d.origin);
const flights = new WeakMap();
export function posCatalogCapture() {
    return {
        captureDraft: null,
        captureRequest: null,
        captureResult: null,
        captureSaving: false,
        captureError: "",
        captureCandidates: [],
        captureSequence: 0,
        captureOperations: [],
        async openCapture(product = null) {
            if (
                this.locked ||
                !(
                    this.context?.can_capture_products ??
                    this.context?.can_configure_products
                )
            )
                return;
            this.captureDraft = {
                id: crypto.randomUUID(),
                origin: origin(this),
                product_id: product?.id || null,
                name: product ? "" : this.q.trim(),
                sku: "",
                unit: "",
                unit_price: "",
                quantity: 1,
                product_role_id: "",
                identity_confirmed: false,
                duplicate_reviewed: false,
                save_price: false,
            };
            this.captureError = "";
            this.captureCandidates = [];
            this.captureRequest = null;
            this.captureResult = null;
            this.showDialog("captureDialog", "captureName");
            await this.captureMatches();
        },
        async captureMatches() {
            const sequence = ++this.captureSequence,
                d = this.captureDraft;
            if (!d || d.product_id || !d.name.trim()) {
                this.captureCandidates = [];
                return;
            }
            d.duplicate_reviewed = false;
            try {
                const r = await this.api(
                    "/catalog-candidates?q=" +
                        encodeURIComponent(d.name.trim()),
                );
                if (
                    sequence === this.captureSequence &&
                    this.captureDraft === d
                )
                    this.captureCandidates = r.data;
            } catch (e) {
                if (sequence === this.captureSequence)
                    this.captureError = e.message;
            }
        },
        rememberCapture(d) {
            if (!this.captureOperations.some((o) => o.id === d.id))
                this.captureOperations.push(d);
            void this.protectPosState?.();
        },
        onCaptureDialogClosed() {
            if (this.captureDraft && !this.$refs.captureDialog?.open)
                this.closeCapture();
        },
        closeCapture() {
            const d = this.captureDraft;
            if (d) {
                d.autoAdd = false;
                this.rememberCapture(d);
            }
            this.captureDraft = null;
            this.captureSaving = false;
            this.captureRequest = null;
            this.captureResult = null;
            this.captureSequence++;
            this.closeDialog("captureDialog");
        },
        async reuseCapture(candidate, presentation = false) {
            if (this.captureSaving || this.captureRequest) return;
            if (presentation) {
                this.captureDraft.product_id = candidate.id;
                this.captureDraft.name = "";
                this.captureCandidates = [];
                this.captureDraft.duplicate_reviewed = false;
                return;
            }
            this.closeCapture();
            this.q = candidate.sku || candidate.name;
            await this.search();
        },
        reopenCaptureOperation(d) {
            if (!same(this, d)) {
                this.posNotice =
                    "Selecciona primero la cuenta de origen de esta alta.";
                return;
            }
            this.captureDraft = d;
            this.captureRequest = d.request || null;
            this.captureResult = d.result || null;
            this.captureSaving = flights.has(d);
            this.showDialog("captureDialog");
        },
        async saveCapture() {
            const d = this.captureDraft;
            if (!d || flights.has(d)) return;
            if (
                !Number.isInteger(Number(d.quantity)) ||
                Number(d.quantity) < 1 ||
                Number(d.quantity) > 999999
            ) {
                this.captureError =
                    "Captura una cantidad entera entre 1 y 999999.";
                return;
            }
            d.autoAdd = true;
            d.request ??= {
                save_price: d.save_price,
                ...(d.origin.type ? { client_type_id: d.origin.type } : {}),
                request_id: crypto.randomUUID(),
                location_id: d.origin.location,
                ...(d.product_id ? { product_id: d.product_id } : {}),
                name: d.name.trim(),
                sku: d.sku.trim(),
                unit: d.unit.trim(),
                unit_price: String(d.unit_price).trim().replace(",", "."),
                ...(!d.product_id
                    ? { product_role_id: Number(d.product_role_id) }
                    : {}),
                identity_confirmed: d.identity_confirmed,
                duplicate_reviewed: d.duplicate_reviewed,
            };
            this.captureRequest = d.request;
            this.captureSaving = true;
            this.captureError = "";
            this.rememberCapture(d);
            const request = (async () => {
                try {
                    d.result ??= (
                        await this.api("/catalog-capture", "POST", d.request)
                    ).data;
                    if (this.captureDraft === d) this.captureResult = d.result;
                    d.state = "CONFIRMED";
                    this.rememberCapture(d);
                    const result = d.result,
                        context = (
                            await this.api(
                                "/context?" +
                                    new URLSearchParams({
                                        q: result.sku,
                                        location_id: d.origin.location,
                                        ...(d.origin.type
                                            ? { client_type_id: d.origin.type }
                                            : {}),
                                    }),
                            )
                        ).data;
                    const card = context.products.data.find(
                            (p) => p.id === result.catalog_product_id,
                        ),
                        offer = card?.price_options?.find(
                            (o) =>
                                (o.product_id || card.id) ===
                                    result.product_id &&
                                (o.price_tier || o.key) === "unit",
                        );
                    if (!card || !offer)
                        throw Error(
                            "El artículo se guardó. Reintenta para recuperar su presentación.",
                        );
                    if (
                        !same(this, d) ||
                        this.captureDraft !== d ||
                        !d.autoAdd ||
                        d.handedToCart
                    ) {
                        this.posNotice =
                            "Alta de catálogo confirmada. No se agregó a otra cuenta.";
                        return;
                    }
                    d.handedToCart = true;
                    this.captureDraft = null;
                    this.captureRequest = null;
                    this.captureResult = null;
                    this.captureSequence++;
                    this.closeDialog("captureDialog");
                    if (result.price_saved === false)
                        this.appendLine(
                            { ...card, selected_tier: offer.key },
                            offer,
                            Number(d.quantity),
                            {
                                price:
                                    result.unit_price || String(d.unit_price),
                                manual: true,
                            },
                        );
                    else
                        this.add(
                            { ...card, selected_tier: offer.key },
                            Number(d.quantity),
                        );
                } catch (e) {
                    d.autoAdd = false;
                    d.state = d.result
                        ? "CONFIRMED"
                        : e.confirmation === "rejected"
                          ? "REJECTED"
                          : "UNKNOWN_RESULT";
                    d.lastError = {
                        kind: e.kind || "UNKNOWN_CONFIRMATION",
                        status: e.status || 0,
                    };
                    if (
                        !d.result &&
                        (e.confirmation === "rejected" ||
                            (e.status >= 400 &&
                                e.status < 500 &&
                                ![408, 429].includes(e.status))) &&
                        e.status !== 429
                    ) {
                        d.rejectedRequest = d.request;
                        d.request = null;
                    }
                    if (this.captureDraft === d) {
                        this.captureRequest = d.request;
                        this.captureError =
                            e.message ||
                            "Reintenta para recuperar la misma alta.";
                    }
                    this.reportPosError?.(
                        e,
                        "catalog_capture",
                        d.origin.account,
                    );
                } finally {
                    if (this.captureDraft === d) this.captureSaving = false;
                    await this.protectPosState?.();
                }
            })();
            flights.set(d, request);
            try {
                await request;
            } finally {
                flights.delete(d);
            }
        },
    };
}
