import { posMobileUi } from "./pos-mobile-ui.js";
import { posConsignments } from './pos-consignments.js';
import { posOperations } from './pos-operations.js';
import {accessHeaders,requestAccessRefresh} from './access-context.js';
import "./administrative-workflows.js";
import { posCommercial } from "./pos-commercial.js";
import { posDraft } from "./pos-draft.js";
import { posCatalogCapture } from "./pos-catalog-capture.js";
import { posCatalogColumns, watchCatalogWidth } from "./pos-layout.js";
import { watchPosViewport } from "./pos-viewport.js";
import { posPreferences } from "./pos-preferences.js";
import { createLiveSearch } from "./live-search.js";
import { posScanner } from "./pos-scanner.js";

// Preferences contain only accessibility options, keyed to the signed-in user.
window.cashierPOS = (user, review, own, record) => ({
    ...window.administrativeWorkflow("cashier", review, own),
    ...posCatalogCapture(),
    ...posScanner(user),
    scannerCartEnabled: true,
    ...posDraft(),
    ...posCommercial(),
    ...posOperations(),
    ...posConsignments(),
    ...posMobileUi(),
    get transferCents() {
        return this.computeTransferCents();
    },
    get discountSummary() {
        return this.computeDiscountSummary();
    },
    get allocationDifference() {
        return this.computeAllocationDifference();
    },
    get dueNow() {
        return this.computeDueNow();
    },
    get draftUnsaved() {
        return this.hasUnsavedDraft();
    },
    async run(f) {
        if (this.busy) return;
        this.busy = true;
        this.error = "";
        try {
            await f();
        } catch (e) {
            this.error = e.status
                ? e.message
                : "Sin conexión o respuesta no válida. No hay confirmación del servidor; reintenta la misma operación.";
        } finally {
            this.busy = false;
        }
    },
    viewportCleanup: null,
    catalogWidthCleanup: null,
    catalogWidth: 0,
    fontScale: 1,
    online: navigator.onLine !== false,
    keyboardOpen: false,
    searchKeyboard: false,
    physicalConfirmed: false,
    paymentOpen: false,
    cashReceived: "",
    paymentError: "",
    mobilePane: "catalog",
    category: "",
    viewport: window.innerWidth,
    dialogTrigger: null,
    pdfBusy: false,
    pdfError: "",
    productInfo: null,
    stockSaving: false,
    stockCount: "",
    stockReason: "",
    stockStatus: "",
    priceSaving: false,
    priceDraft: null,
    priceInput: "",
    priceError: "",
    blockedProduct: null,
    canRecord: record,
    saleMode: false,
    group: "all",
    settings: false,
    history: false,
    confirming: false,
    pending: null,
    catalogPage: 1,
    catalogSearch: null,
    catalogLoading: false,
    visibleProducts: [],
    catalogLocation: null,
    prefs: posPreferences(),
    prefError: "",
    status: "",
    async init() {
        this.form.sale_mode = "cash";
        this.$watch("form.customer_id", () => this.refreshConsignments());
        this.$watch("consignmentMoney",()=>this.queueConsignmentPreview());
        this.$watch("consignmentItems",()=>this.queueConsignmentPreview());
        this.form.mode_amounts = {};
        try {
            const p = JSON.parse(
                localStorage.getItem("pos.accessibility." + user) || "{}",
            );
            this.prefs = posPreferences(p);
        } catch (e) {
            this.prefError = "No se pudo leer la configuración local.";
        }
        document.body.classList.add("pos-workspace");
        this.$nextTick(() => {
            if (!this.$root?.isConnected) return;
            this.initMobileUi();
            this.viewportCleanup = watchPosViewport(this.$root, (state) => {
                this.updateMobileUi();
                this.keyboardOpen = state.keyboard;
                this.searchKeyboard = state.searchKeyboard;
            });
            this.catalogWidthCleanup = watchCatalogWidth(
                this.$root.querySelector(".catalog"),
                (width, scale) => {
                    this.catalogWidth = width;
                    this.fontScale = scale;
                },
            );
        });
        const d = new Date();
        this.form.date = [
            d.getFullYear(),
            String(d.getMonth() + 1).padStart(2, "0"),
            String(d.getDate()).padStart(2, "0"),
        ].join("-");
        await this.run(async () => {
            if (this.canRecord) {
                await this.initDraft();
                await this.catalog();
            } else this.draftReady = true;
            await this.load();
            if (this.canRecord) {
                await this.pollPublicRequests();
                this.requestTimer = setInterval(
                    () => this.pollPublicRequests(),
                    5000,
                );
            }
        });
        if (this.canRecord && this.draftReady) { await this.openRequestSale(); await this.refreshConsignments(); await this.loadConsignmentLink(); }
    },
    preference() {
        try {
            localStorage.setItem(
                "pos.accessibility." + user,
                JSON.stringify(this.prefs),
            );
            this.prefError = "";
        } catch (e) {
            this.prefError =
                "No se pudo guardar la configuración en este navegador.";
        }
    },
    get visualMode() {
        return !this.prefs.enabled
            ? "standard"
            : this.prefs.size === 2
              ? "xl"
              : "accessible";
    },
    matchLabel(p) {
        const m = p.search_match;
        if (!m || m.kind === "name") return "";
        return (
            (m.exact_code
                ? "Código de presentación"
                : {
                      alias: "Coincide con",
                      family: "Familia",
                      keyword: "Palabra clave",
                      category: "Categoría",
                      presentation: "Presentación",
                  }[m.kind] || "Coincidencia") +
            ": " +
            m.term
        );
    },
    get itemCount() {
        return this.form.items.reduce((sum, line) => sum + line.count, 0);
    },
    get density() {
        return this.prefs.enabled
            ? "accessible"
            : this.prefs.density === "accessible"
              ? "normal"
              : this.prefs.density;
    },
    get columns() {
        return posCatalogColumns({
            width: this.catalogWidth || this.viewport,
            density: this.density,
            textScale:
                this.fontScale *
                (this.prefs.enabled ? this.prefs.text : 1) *
                (this.visualMode === "xl" ? 1.25 : 1),
            columns: this.prefs.columns,
        });
    },
    get lineCount() {
        return this.form.items.length;
    },
    get contextRequirement() {
        const point = !this.form.warehouse_location_id,
            type =
                !!this.context?.client_types?.length &&
                !this.form.client_type_id;
        return point && type
            ? "Selecciona punto de venta y tipo de cliente para continuar."
            : point
              ? "Selecciona el punto de venta para continuar."
              : type
                ? "Selecciona el tipo de cliente para continuar."
                : "";
    },
    setDensity(value) {
        if (!["compact", "normal", "accessible", "list"].includes(value))
            return;
        this.prefs.density = value;
        this.prefs.enabled = value === "accessible";
        if (value === "accessible") this.prefs.size = 1;
        this.preference();
    },
    openProductInfo(p) {
        this.productInfo = p;
        this.showDialog("productInfoDialog");
    },
    openFilters() {
        this.showDialog("filtersDialog");
    },
    get activeFilterCount() {
        return (
            (this.group !== "all" ? 1 : 0) +
            (this.category ? 1 : 0) +
            (this.q.trim() ? 1 : 0)
        );
    },
    get cashCents() {
        const raw = this.cashReceived.trim().replace(",", ".");
        return /^\d{1,9}(?:\.\d{1,2})?$/.test(raw) ? this.cents(raw) : 0n;
    },
    get change() {
        return this.cashCents + this.transferCents > this.dueNow
            ? this.cashCents + this.transferCents - this.dueNow
            : 0n;
    },
    get cashShortage() {
        return this.dueNow > this.cashCents + this.transferCents
            ? this.dueNow - this.cashCents - this.transferCents
            : 0n;
    },
    get cashSuggestions() {
        const needed =
            this.dueNow > this.transferCents
                ? this.dueNow - this.transferCents
                : 0n;
        return [
            ...new Set(
                [
                    needed,
                    ...[5000n, 10000n, 20000n, 50000n].map(
                        (step) => ((needed + step - 1n) / step) * step,
                    ),
                ].map(String),
            ),
        ];
    },
    setPreset(mode) {
        this.prefs.enabled = mode !== "standard";
        this.prefs.density = mode === "standard" ? "normal" : "accessible";
        this.prefs.size = mode === "xl" ? 2 : 1;
        this.prefs.text = 1;
        this.prefs.image = 1;
        this.prefs.buttons = 1;
        this.prefs.columns = 0;
        this.preference();
    },
    toggleAccessibility() {
        this.prefs.enabled = !this.prefs.enabled;
        this.preference();
    },
    showDialog(name, focus) {
        const current = this.$root.querySelector("dialog[open]");
        if (!current?.contains(document.activeElement)) this.dialogTrigger = document.activeElement;
        current?.close();
        this.$nextTick(() => {
            this.$refs[name].showModal();
            if (focus) this.$refs[focus]?.focus();
        });
    },
    closeDialog(name) {
        this.$refs[name].close();
        if (this.dialogTrigger?.isConnected) this.dialogTrigger.focus();
    },
    openSettings() {
        this.settings = true;
        this.showDialog("settingsDialog");
    },
    closeSettings() {
        this.settings = false;
        this.closeDialog("settingsDialog");
    },
    openClient() {
        if (!this.locked) this.showDialog("clientDialog", "clientInput");
    },
    clearSearch() {
        this.q = "";
        this.$refs.searchInput?.focus({ preventScroll: true });
        return this.search();
    },
    changeCategory() {
        return this.search();
    },
    openPayment() {
        if (this.pending) {
            this.paymentOpen = true;
            this.showDialog("paymentDialog");
            return;
        }
        if (this.locked) return;
        if (this.allocationDifference !== 0n) {
            this.error =
                "La distribución debe sumar el total neto de la venta.";
            return;
        }
        if (
            (this.context?.client_types?.length && !this.form.client_type_id) ||
            (this.hasPendingPrices && this.form.sale_mode !== "consignment") ||
            !this.form.items.length ||
            !this.form.warehouse_location_id
        ) {
            this.error = this.hasPendingPrices
                ? "Asigna los precios pendientes desde el carrito."
                : "Selecciona tipo de cliente, punto de venta y agrega al menos un artículo.";
            this.mobilePane = "cart";
            return;
        }
        if (
            this.form.sale_mode !== "cash" &&
            !this.form.customer_id &&
            !this.form.client_name.trim()
        ) {
            this.error = "Identifica al cliente o responsable.";
            this.openClient();
            return;
        }
        if (this.form.sale_mode === "cash")
            this.form.client_name =
                this.form.client_name.trim() || "Venta al público";
        this.physicalConfirmed = false;
        this.paymentMethod = "cash";
        this.transferReceived = "0.00";
        this.cashReceived = this.money(this.dueNow).slice(1);
        this.paymentError = "";
        this.paymentOpen = true;
        this.showDialog("paymentDialog", "cashInput");
    },
    closePayment() {
        if (this.pending || this.busy) {
            this.paymentError =
                "Recupera el comprobante de la misma operación antes de cerrar.";
            return;
        }
        this.paymentOpen = false;
        this.closeDialog("paymentDialog");
    },
    async confirmPayment() {
        if(this.consignmentMode){await this.openConsignment();return;}
        if (!this.pending && this.transferCents > this.dueNow) {
            this.paymentError =
                "La transferencia excede lo exigible de contado; registra el abono por separado.";
            return;
        }
        if (!this.pending && this.cashShortage > 0n) {
            this.paymentError = "El efectivo recibido no cubre el total.";
            return;
        }
        await this.save(true);
        if (!this.pending && this.selected?.receipt) {
            this.paymentOpen = false;
            this.closeDialog("paymentDialog");
            this.$nextTick(() => this.$refs.receiptTitle?.focus());
        }
    },
    async newSale() {
        if (this.pending || this.busy) return;
        this.selected = null;
        this.history = false;
        this.mobilePane = "catalog";
        if (this.draftCreated && !this.draftClosed) {
            this.$nextTick(() => this.$refs.searchInput?.focus());
            return;
        }
        if (!this.form.items.length) {
            this.form.client_name = "";
            this.cashReceived = "";
        }
        await this.run(() => this.resetDraft());
        this.$nextTick(() => this.$refs.searchInput?.focus());
    },
    get locked() {
        return (
            this.consignmentPending !== null || this.consignmentIntent !== null ||
            this.promotionApplying ||
            this.recoveryRequired ||
            !this.draftReady ||
            this.catalogLoading ||
            this.busy ||
            this.pending !== null ||
            this.customerRequest !== null ||
            this.priceDraft !== null ||
            this.captureDraft !== null
        );
    },
    get hasPendingPrices() {
        return this.form.items.some(
            (l) => l.price_pending === true || l.unit_price == null,
        );
    },
    get cartSubtotal() {
        return this.discountSummary.gross.reduce((sum, amount) => sum + amount, 0n);
    },
    get cartDiscount() {
        return this.discountSummary.discount.reduce((sum, amount) => sum + amount, 0n);
    },
    get total() {
        return this.discountSummary.total;
    },
    cents(price) {
        const [whole, decimal = ""] = String(price).split(".");
        return (
            BigInt(whole) * 100n + BigInt(decimal.padEnd(2, "0").slice(0, 2))
        );
    },
    priceOptions(p) {
        return p.price_options?.length
            ? p.price_options
            : [
                  {
                      key: "unit",
                      label: "Unidad",
                      unit_price: p.unit_price,
                      unit_name: p.unit,
                      units: 1,
                  },
              ];
    },
    presentationKey(p, o) {
        return o.presentation_id
            ? "presentation:" + o.presentation_id
            : "product:" + (o.product_id || p.product_id || p.id);
    },
    presentationOptions(p) {
        const seen = new Set();
        return this.priceOptions(p).filter((o) => {
            const key = this.presentationKey(p, o);
            if (seen.has(key)) return false;
            seen.add(key);
            return true;
        });
    },
    presentationName(p, o = this.offer(p)) {
        return o.presentation_name || p.unit || o.presentation || o.label;
    },
    rateLabel(o) {
        return (
            o.price_tier_label ||
            {
                unit: "Precio base",
                package: "Paquete",
                wholesale_package: "Paquete mayoreo",
                distributor: "Distribuidor",
            }[o.price_tier || o.key] ||
            o.label
        );
    },
    presentationRates(p) {
        const key = this.presentationKey(p, this.offer(p));
        return this.priceOptions(p).filter(
            (o) => this.presentationKey(p, o) === key,
        );
    },
    selectPresentation(p, key) {
        if (this.locked) return;
        const options = this.priceOptions(p).filter(
            (o) => this.presentationKey(p, o) === key,
        );
        p.selected_tier = (
            options.find((o) => (o.price_tier || o.key) === "unit") ||
            options[0]
        )?.key;
        this.error = "";
        this.blockedProduct = null;
    },
    refreshCatalog() {
        if (
            !this.canRecord ||
            !this.context ||
            this.locked ||
            document.visibilityState === "hidden"
        )
            return;
        return this.search();
    },
    offer(p) {
        return (
            this.priceOptions(p).find(
                (o) =>
                    o.key ===
                    (p.selection_key || p.price_tier || p.selected_tier),
            ) || this.priceOptions(p)[0]
        );
    },
    count(id, tier = "unit") {
        return (
            this.form.items.find(
                (l) => l.product_id === id && (l.price_tier || "unit") === tier,
            )?.count || 0
        );
    },
    cardCount(p) {
        const o = this.offer(p);
        return this.count(
            o.product_id || p.product_id || p.id,
            o.price_tier || o.key,
        );
    },
    setCardQuantity(p, value) {
        if (this.locked) return;
        const quantity = Number(value);
        if (
            String(value).trim() === "" ||
            !Number.isInteger(quantity) ||
            quantity < 0 ||
            quantity > 999999
        ) {
            this.error = "Ingresa una cantidad entera entre 0 y 999999.";
            return;
        }
        const current = this.cardCount(p);
        if (quantity > current) {
            this.add(p, quantity - current);
            return;
        }
        if (quantity === current) return;
        const o = this.offer(p),
            id = o.product_id || p.product_id || p.id,
            tier = o.price_tier || o.key,
            line = this.form.items.find(
                (l) => l.product_id === id && (l.price_tier || "unit") === tier,
            );
        if (!line) return;
        if (quantity === 0)
            this.form.items = this.form.items.filter((l) => l !== line);
        else line.count = quantity;
        this.error = "";
        this.status =
            quantity === 0
                ? "✓ " +
                  p.name +
                  " · " +
                  (o.presentation || o.label) +
                  " retirado del carrito."
                : "✓ " +
                  p.name +
                  " · " +
                  (o.presentation || o.label) +
                  ": " +
                  quantity +
                  " en el carrito.";
    },
    catalogQuery(page = 1) {
        return {
            q: this.q.trim(),
            category: this.category,
            group: this.group,
            page,
            location: this.form.warehouse_location_id,
            clientType: this.form.client_type_id,
            saleDate: this.form.date,
        };
    },
    searchController() {
        if (!this.catalogSearch)
            this.catalogSearch = createLiveSearch({
                request: (query, {signal}) =>
                    this.api(
                        "/context?" +
                            new URLSearchParams({
                                group: query.group,
                                q: query.q,
                                page: query.page,
                                ...(query.recordMiss ? { record_miss: 1 } : {}),
                                sale_date: query.saleDate,
                                ...(query.category
                                    ? { category_id: query.category }
                                    : {}),
                                ...(query.location
                                    ? { location_id: query.location }
                                    : {}),
                                ...(query.clientType
                                    ? { client_type_id: query.clientType }
                                    : {}),
                            }), 'GET', undefined, signal,
                    ),
                apply: (c, query) => {
                    this.context = c.data;
                    if (
                        !this.form.client_type_id &&
                        !this.form.items.length &&
                        !this.form.customer_id &&
                        !this.draftClosed &&
                        !this.pending
                    )
                        this.form.client_type_id =
                            this.context.selected_client_type_id ??
                            this.context.default_client_type_id ??
                            null;
                    this.syncCurrentSeason();
                    this.visibleProducts = this.context.products.data.map(
                        (p) => ({
                            ...p,
                            selected_tier:
                                (p.search_match?.exact_code &&
                                p.search_match.presentation_id
                                    ? p.price_options?.find(
                                          (o) =>
                                              Number(o.presentation_id) ===
                                                  Number(
                                                      p.search_match
                                                          .presentation_id,
                                                  ) &&
                                              (o.price_tier || o.key) ===
                                                  "unit",
                                      )?.key
                                    : null) ||
                                p.price_options?.[0]?.key ||
                                "unit",
                            photoFailed: false,
                        }),
                    );
                    this.catalogPage = query.page;
                    this.catalogLocation =
                        this.context.selected_location_id ??
                        (this.context.locations.length === 1
                            ? this.context.locations[0].id
                            : null);
                    if (this.context.selected_location_id)
                        this.form.warehouse_location_id =
                            this.context.selected_location_id;
                    if (this.context.locations.length === 1)
                        this.form.warehouse_location_id ??=
                            this.context.locations[0].id;
                },
                error: (e) => {
                    this.error =
                        e.message ||
                        "No se pudo actualizar el catálogo. Vuelve a buscar.";
                },
                busy: (value) => {
                    this.catalogLoading = value;
                },
            });
        return this.catalogSearch;
    },
    catalog(page = 1) {
        return this.searchController().run(this.catalogQuery(page));
    },
    queueSearch() {
        if (this.busy || this.pending || this.priceDraft) return;
        this.error = "";
        this.blockedProduct = null;
        this.searchController().schedule(this.catalogQuery());
    },
    destroy() {
        clearTimeout(this.consignmentPreviewTimer);
        this.destroyScanner();
        clearInterval(this.requestTimer);
        clearTimeout(this.draftTimer);
        this.destroyMobileUi();
        this.viewportCleanup?.();
        this.catalogWidthCleanup?.();
        this.catalogSearch?.dispose();
        document.body.classList.remove("pos-workspace", "pos-sale-mode");
    },
    async changeLocation(id) {
        if (this.locked) {
            this.form.warehouse_location_id = this.catalogLocation;
            return;
        }
        if (
            this.form.items.length &&
            !window.confirm(
                "Cambiar de punto descartará este borrador. ¿Continuar?",
            )
        ) {
            this.form.warehouse_location_id = this.catalogLocation;
            return;
        }
        this.form.items = [];
        this.form.warehouse_location_id = id;
        this.visibleProducts = [];
        await this.run(() => this.catalog());
    },
    async changeClientType(value, keepCustomer = false) {
        if (this.locked) return;
        await this.run(async () => {
            if (!keepCustomer) this.form.customer_id = null;
            this.form.discounts = {};
            this.form.client_type_id = value ? Number(value) : null;
            for (const l of this.form.items) {
                if (l.entered_price != null) continue;
                l.price_pending = false;
            }
            await this.flushDraft(true);
            await this.applyDraft(
                (await this.api("/drafts/" + this.draftUuid)).data,
            );
            await this.catalog();
            this.status =
                "Revisa los precios del carrito para el tipo de cliente seleccionado.";
        });
    },
    async changeGroup(value) {
        if (this.busy) return;
        this.group = value;
        await this.search();
    },
    async toggleSaleMode() {
        this.saleMode = !this.saleMode;
        document.body.classList.toggle("pos-sale-mode", this.saleMode);
        if (!this.saleMode && document.fullscreenElement) {
            try {
                await document.exitFullscreen();
            } catch {}
        }
    },
    async fullscreen() {
        this.saleMode = true;
        document.body.classList.add("pos-sale-mode");
        try {
            await document.documentElement.requestFullscreen();
        } catch {
            this.status =
                "Modo venta activado. El navegador no permitió ocultar sus controles.";
        }
    },
    async search(scan = false) {
        if (this.busy || this.pending || this.priceDraft) return;
        this.error = "";
        const query = { ...this.catalogQuery(), recordMiss: scan };
        const applied = await this.searchController().run(query);
        if (!applied || !scan || this.locked) return;
        const matches = [];
        for (const p of this.visibleProducts)
            for (const o of this.priceOptions(p))
                if (
                    [o.reference, o.barcode, o.qr_code].includes(query.q) &&
                    !matches.some(
                        (m) =>
                            (m.o.product_id || m.p.id) ===
                            (o.product_id || p.id),
                    )
                )
                    matches.push({ p, o });
        if (matches.length === 1) {
            const { p, o } = matches[0];
            p.selected_tier = o.key;
            this.add(p);
        } else if (matches.length > 1)
            this.status =
                "Varias referencias coinciden con el código; selecciona la presentación.";
    },
    async catalogNext(delta) {
        await this.run(() => this.catalog(this.catalogPage + delta));
    },
    stockState(p, o, amount = 0, editing = false) {
        const tracks = (o.tracks_inventory ?? p.tracks_inventory) === true,
            untracked = (o.tracks_inventory ?? p.tracks_inventory) === false,
            stockId = o.product_id || p.product_id || p.id,
            tier = o.price_tier || o.key;
        const units = Number(o.units || 1),
            availableUnits =
                o.available_units == null ? null : Number(o.available_units);
        const requestedUnits =
            this.form.items
                .filter(
                    (l) =>
                        l.product_id === stockId &&
                        !(editing && (l.price_tier || "unit") === tier),
                )
                .reduce(
                    (n, l) => n + Number(l.count) * Number(l.offer_units || 1),
                    0,
                ) +
            Number(amount) * units;
        const available =
                availableUnits === null ? null : availableUnits / units,
            requested = requestedUnits / units,
            missing =
                available === null ? 0 : Math.max(0, requested - available);
        return {
            tracks,
            untracked,
            available,
            requested,
            missing,
            warning: tracks && available !== null && missing > 0,
            unregistered: tracks && o.inventory_registered === false,
            location:
                this.context?.locations?.find(
                    (l) => l.id === this.form.warehouse_location_id,
                )?.name || "Punto de venta seleccionado",
        };
    },
    stockMessage(s) {
        if (s.untracked)
            return (
                "Sin control de stock; existencias no verificables. " +
                s.location
            );
        if (!s.tracks || s.available === null) return "";
        return (
            (s.unregistered ? "Inventario no registrado. " : "") +
            (s.missing > 0
                ? `Existencias insuficientes: tienes ${Number(s.available.toFixed(3))} presentaciones registradas y solicitas ${Number(s.requested.toFixed(3))}. Faltan ${Number(s.missing.toFixed(3))}. `
                : `Disponibles: ${Number(s.available.toFixed(3))}. `) +
            s.location
        );
    },
    lineStock(l) {
        return this.stockState(l, this.offer(l));
    },
    add(p, amount = 1) {
        if (this.locked) return;
        const o = this.offer(p),
            id = o.product_id || p.product_id || p.id;
        if (p.can_sell === false || o.can_sell === false) {
            this.error =
                p.name +
                " · " +
                this.presentationName(p, o) +
                ": " +
                (o.sale_blockers?.length
                    ? o.sale_blockers
                    : p.sale_blockers || [
                          "Selecciona el punto de venta y revisa la configuración del producto.",
                      ]
                ).join(" ");
            this.blockedProduct = id;
            return;
        }
        amount = Number(amount);
        if (!Number.isInteger(amount) || amount < 1 || amount > 999999) {
            this.error = "Ingresa una cantidad entera entre 1 y 999999.";
            return;
        }
        const line = this.form.items.find(
            (l) =>
                l.product_id === id &&
                (l.price_tier || "unit") === (o.price_tier || o.key),
        );
        if ((line?.count || 0) + amount > 999999) {
            this.error = "Máximo 999999 por presentación.";
            return;
        }
        if (line?.price_pending)
            return this.appendLine(p, o, amount, { pending: true });
        const missing = this.cents(o.unit_price || "0") <= 0n,
            stock = this.stockState(p, o, amount);
        if ((missing && !line?.entered_price) || stock.warning) {
            this.openResolution(p, o, amount, false);
            return;
        }
        return this.appendLine(p, o, amount);
    },
    openResolution(p, o, amount, edit = false) {
        const id = o.product_id || p.product_id || p.id,
            line = this.form.items.find(
                (l) =>
                    l.product_id === id &&
                    (l.price_tier || "unit") === (o.price_tier || o.key),
            );
        if (line && !edit) {
            amount += line.count;
            edit = true;
        }
        this.stockCount = "";
        this.stockReason = "";
        this.stockStatus = "";
        this.priceReason = line?.notes || "";
        this.priceDraft = {
            current_price: line?.unit_price ?? null,
            product: { ...p },
            offer: { ...o },
            amount,
            edit,
            stock: this.stockState(p, o, amount, edit),
            request: null,
        };
        this.priceInput =
            (this.cents(o.unit_price || "0") <= 0n ||
            (this.context?.can_override_prices || this.context?.can_request_exceptions)
                ? line?.entered_price
                : null) ||
            (this.cents(o.unit_price || "0") > 0n ? o.unit_price : "");
        this.priceError = "";
        this.$nextTick(() => {
            this.$refs.priceDialog.showModal();
            this.$refs.priceInput.focus();
        });
    },
    editPrice(l) {
        if (!this.locked) this.openResolution(l, this.offer(l), l.count, true);
    },
    appendLine(p, o, amount, options = {}) {
        const id = o.product_id || p.product_id || p.id,
            tier = o.price_tier || o.key,
            l = this.form.items.find(
                (l) => l.product_id === id && (l.price_tier || "unit") === tier,
            );
        if (!l && this.form.items.length >= 50) {
            this.error = "Máximo 50 presentaciones distintas por venta.";
            const result = { status: "blocked", message: this.error };
            this.scannerLineProcessed?.(id, tier, result);
            return result;
        }
        const count = options.edit ? amount : (l?.count || 0) + amount;
        if (count > 999999) {
            this.error = "Máximo 999999 por presentación.";
            const result = { status: "blocked", message: this.error };
            this.scannerLineProcessed?.(id, tier, result);
            return result;
        }
        const next = {
            ...p,
            ...(l || {}),
            line_uuid: l?.line_uuid || crypto.randomUUID(),
            commercial_mode: p.commercial_mode || "cash",
            id,
            product_id: id,
            selection_key: o.key,
            price_tier: tier,
            ...(o.presentation_id
                ? { presentation_id: o.presentation_id }
                : {}),
            presentation_label: o.presentation || o.label,
            unit: o.label,
            offer_units: Number(o.units || 1),
            count,
        };
        if (options.pending) {
            next.price_pending = true;
            next.unit_price = null;
            delete next.entered_price;
            delete next.price_override;
            delete next.expected_unit_price;
        } else if (options.price !== undefined) {
            next.price_pending = false;
            next.unit_price = options.price;
            delete next.entered_price;
            delete next.price_override;
            delete next.expected_unit_price;
            if (options.manual) {
                next.entered_price = options.price;
                if (this.cents(o.unit_price || "0") > 0n) {
                    next.price_override = true;
                    next.expected_unit_price = o.unit_price;
                }
            }
        } else if (!l) {
            next.unit_price = o.unit_price;
            next.price_pending = false;
        }
        if (l) Object.assign(l, next);
        else this.form.items.push(next);
        if (this.hasPendingPrices) {
            this.form.sale_mode = "consignment";
            this.form.mode_amounts = {};
        }
        if (options.notes !== undefined) next.notes = options.notes;
        if (l) Object.assign(l, next);
        if (l) {
            for (const key of [
                "entered_price",
                "price_override",
                "expected_unit_price",
            ])
                if (!(key in next)) delete l[key];
        }
        this.error = "";
        this.blockedProduct = null;
        this.status =
            "✓ " +
            p.name +
            " · " +
            (o.presentation || o.label) +
            ": " +
            count +
            " en el carrito.";
        const result = {
            status: "added",
            product: p.name,
            presentation: this.presentationName(p, o),
            quantity: count,
            message: this.status,
        };
        this.scannerLineProcessed?.(id, tier, result);
        return result;
    },
    async requestStockCount() {
        if (
            !this.priceDraft ||
            this.stockSaving ||
            !this.context?.can_request_stock
        )
            return;
        if (
            !/^\d{1,9}(?:\.\d{1,3})?$/.test(this.stockCount.trim()) ||
            this.stockReason.trim().length < 5
        ) {
            this.stockStatus =
                "Captura el conteo físico real y un motivo de al menos cinco caracteres.";
            return;
        }
        this.stockSaving = true;
        const d = this.priceDraft;
        try {
            d.stockRequest ??= {
                request_id: crypto.randomUUID(),
                product_id:
                    d.offer.product_id || d.product.product_id || d.product.id,
                location_id: this.form.warehouse_location_id,
                quantity: this.stockCount.trim(),
                expected_quantity: String(d.offer.physical_stock || 0),
                purpose: "correction",
                notes: this.stockReason.trim(),
            };
            const result = (
                await this.api("/stock-requests", "POST", d.stockRequest)
            ).data;
            this.stockStatus =
                "Solicitud #" +
                result.id +
                " enviada para revisión independiente. Las existencias no se modificaron.";
        } catch (e) {
            this.stockStatus = e.message;
        } finally {
            this.stockSaving = false;
        }
    },
    async confirmPrice(saveCatalog = false) {
        if (!this.priceDraft || this.priceSaving || this.pending) return;
        const raw = String(this.priceInput).trim().replace(",", ".");
        if (
            !/^\d{1,9}(?:\.\d{1,2})?$/.test(raw) ||
            (this.cents(raw) === 0n && !(this.context?.can_override_prices || this.context?.can_request_exceptions))
        ) {
            this.priceError =
                "Captura un precio válido; cero requiere autorización, con máximo dos decimales.";
            return;
        }
        const draft = this.priceDraft,
            o = draft.offer,
            price = this.money(this.cents(raw)).slice(1),
            configured = this.cents(o.unit_price || "0") > 0n;
        if (
            configured &&
            this.cents(price) !== this.cents(o.unit_price) &&
            !(this.context?.can_override_prices || this.context?.can_request_exceptions)
        ) {
            this.priceError =
                "Tu perfil permite usar el precio configurado; su modificación requiere autorización.";
            return;
        }
        if (saveCatalog) {
            if (!this.context?.can_save_prices) {
                this.priceError =
                    "No tienes permiso para modificar precios del catálogo.";
                return;
            }
            this.priceSaving = true;
            try {
                draft.request ??= {
                    ...(this.form.client_type_id
                        ? { client_type_id: this.form.client_type_id }
                        : {}),
                    request_id: crypto.randomUUID(),
                    location_id: this.form.warehouse_location_id,
                    product_id:
                        o.product_id ||
                        draft.product.product_id ||
                        draft.product.id,
                    ...(o.presentation_id
                        ? { presentation_id: o.presentation_id }
                        : {}),
                    price_tier: o.price_tier || o.key,
                    expected_price: o.unit_price || "0.00",
                    unit_price: price,
                };
                const result = (
                    await this.api("/prices", "POST", draft.request)
                ).data;
                for (const p of [...this.visibleProducts, ...this.form.items])
                    for (const offer of p.price_options || []) {
                        if (
                            (offer.product_id || p.product_id || p.id) ===
                                result.product_id &&
                            (offer.price_tier || offer.key) ===
                                result.price_tier
                        ) {
                            offer.unit_price = result.unit_price;
                            offer.requires_price = false;
                        }
                    }
                o.unit_price = result.unit_price;
                if (result.presentation_id)
                    o.presentation_id = result.presentation_id;
            } catch (e) {
                this.priceError =
                    e.message +
                    " Puedes volver a pulsar Guardar para recuperar la misma operación.";
                return;
            } finally {
                this.priceSaving = false;
            }
        }
        const manual =
            !saveCatalog &&
            (!configured || this.cents(price) !== this.cents(o.unit_price));
        this.priceDraft = null;
        this.$refs.priceDialog.close();
        this.appendLine(draft.product, o, draft.amount, {
            edit: draft.edit,
            price: saveCatalog ? o.unit_price : price,
            manual,
            notes: this.priceReason || null,
        });
    },
    pendingPrice() {
        if (!this.priceDraft || this.priceSaving) return;
        const d = this.priceDraft;
        this.priceDraft = null;
        this.$refs.priceDialog.close();
        this.appendLine(d.product, d.offer, d.amount, {
            edit: d.edit,
            pending: true,
        });
    },
    cancelPrice() {
        if (this.priceSaving) return;
        this.finishScannerReview({
            status: "cancelled",
            message: "Revisión cancelada. No se agregó el producto.",
        });
        this.priceDraft = null;
        this.priceInput = "";
        this.priceError = "";
        this.$refs.priceDialog.close();
    },
    decrease(l) {
        if (!this.locked && l.count > 1) l.count--;
    },
    remove(l) {
        if (
            !this.locked &&
            window.confirm("¿Quitar " + l.name + " del borrador?")
        )
            this.form.items = this.form.items.filter((v) => v !== l);
    },
    async downloadReceipt() {
        if (this.pdfBusy || !this.selected?.receipt) return;
        const sale = this.selected.sale,
            receipt = this.selected.receipt;
        this.pdfBusy = true;
        this.pdfError = "";
        try {
            const r = await fetch(
                this.base +
                    (this.selected.checkout
                        ? "/checkouts/" + this.selected.checkout.uuid
                        : "/sales/" + sale.id) +
                    "/receipt.pdf",
                {
                    credentials: "same-origin",
                    headers: { Accept: "application/pdf" },
                },
            );
            if (
                !r.ok ||
                !r.headers.get("Content-Type")?.includes("application/pdf")
            )
                throw Error("PDF no disponible");
            const url = URL.createObjectURL(await r.blob()),
                a = document.createElement("a");
            a.href = url;
            a.download = "Nota-" + receipt.folio + ".pdf";
            document.body.append(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 30000);
        } catch (e) {
            this.pdfError =
                "La venta está confirmada. No se pudo descargar la nota PDF; pulsa Descargar nota PDF para reintentar.";
        } finally {
            this.pdfBusy = false;
        }
    },
    async save(fromPayment = false) {
        if (this.busy) return;
        if (
            !this.pending &&
            ((this.hasPendingPrices && this.form.sale_mode !== "consignment") ||
                !this.form.items.length)
        ) {
            this.error = "Agrega artículos y resuelve los precios pendientes.";
            return;
        }
        if (
            !this.pending &&
            !fromPayment &&
            !window.confirm(
                "Confirma únicamente si recibiste el efectivo. Total: " +
                    this.money(this.total) +
                    " MXN.",
            )
        )
            return;
        await this.run(async () => {
            if (!this.pending) {
                await this.flushDraft(true);
                this.pending = {
                    revision: this.draftRevision,
                    date: this.form.date,
                    cash_received_cents: Number(
                        fromPayment ? this.cashCents : this.dueNow,
                    ),
                    expected_total_cents: Number(this.total),
                    physical_stock_confirmed: this.physicalConfirmed,
                    method: this.paymentMethod,
                    transfer_received_cents: Number(this.transferCents),
                    transfer_reference: this.transferReference || null,
                };
            }
            try {
                const r = await this.api(
                    "/drafts/" + this.draftUuid + "/confirm",
                    "POST",
                    this.pending,
                );
                this.selected = r.data;
                this.draftClosed = true;
                this.pending = null;
                this.form.items = [];
                this.form.client_address = "";
                this.form.client_phone = "";
                this.form.client_permit = "";
                this.status = "✓ Operación confirmada. Comprobante disponible.";
                if (
                    (r.data.stock_reconciliation || []).some(
                        (p) => p.status === "pending",
                    )
                )
                    this.status +=
                        " Hay cantidades por conciliar mediante conteo físico.";
            } catch (e) {
                if (e.status === 422) this.pending = null;
                throw e;
            }
            await this.downloadReceipt();
            await this.catalog();
            await this.load();
        });
    },
    async api(path = "", method = "GET", body, signal) {
        const r = await fetch(this.base + path, {
            method,
            signal,
            headers: {
                ...accessHeaders(),
                Accept: "application/json",
                "Content-Type": "application/json",
                ...(this.deviceId ? { "X-POS-Device": this.deviceId } : {}),
                "X-CSRF-TOKEN": document.querySelector("[data-workflow-csrf]")
                    .dataset.workflowCsrf,
            },
            body: body ? JSON.stringify(body) : undefined,
        });
        requestAccessRefresh(r.status);
        const j = await r.json();
        if (!r.ok) {
            const detail =
                Object.values(j.errors || {})
                    .flat()
                    .join(" ") ||
                j.message ||
                "";
            const messages = {
                401: "Tu sesión expiró. Inicia sesión nuevamente y consulta el historial antes de volver a cobrar.",
                403: "Ya no tienes permiso para esta operación. Consulta a tu responsable.",
                404: "El registro o punto de venta ya no está disponible para tu cuenta.",
                409: "La operación cambió. Recupera su comprobante antes de volver a cobrar.",
                429: "Hay demasiadas solicitudes. Espera un momento y vuelve a intentar.",
                500: "El servidor no pudo completar la solicitud. Consulta al administrador; si estabas cobrando, recupera la misma operación antes de reintentar.",
            };
            const e = Error(
                messages[r.status] ||
                    (r.status === 422
                        ? detail && !detail.startsWith("The ")
                            ? detail
                            : "Revisa cliente, fecha, punto de venta y cantidades antes de confirmar."
                        : "No se pudo comunicar con el punto de venta. No hay confirmación del servidor; reintenta la misma operación."),
            );
            e.status = r.status;
            e.code = j.code;
            throw e;
        }
        return j;
    },
    async cancel() {
        if (
            !window.confirm(
                "¿Solicitar la cancelación a otra persona autorizada?",
            )
        )
            return;
        await this.run(async () => {
            await this.api(
                "/sales/" + this.selected.sale.id + "/cancellation-requests",
                "POST",
                { request_id: crypto.randomUUID(), reason: this.reason },
            );
            this.status =
                "✓ Cancelación solicitada. Pendiente de revisión independiente.";
            await this.load();
        });
    },
    async review(id, action) {
        if (!window.confirm("¿Confirmar esta decisión de cancelación?")) return;
        await this.run(async () => {
            await this.api(
                "/cancellation-requests/" + id + "/" + action,
                "POST",
                { reason: this.reason },
            );
            this.status = "✓ Decisión registrada.";
            await this.load();
        });
    },
    beforeLeave(e) {
        if (this.pending || this.draftUnsaved || this.draftSaving) {
            e.preventDefault();
            e.returnValue = "";
        }
    },
});
