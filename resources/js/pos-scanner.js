import {PosScannerCart} from './pos-scanner-cart.js';
// Shell adapter: identification is independent; optional cart handling lives in PosScannerCart.
const controllers = new WeakMap();
const cartConsumers = new WeakMap();
export function posScanner(user) {
    return {
        scannerOpen: false, consignmentScanning:false, scannerCartBeforeConsignment:false,
        scannerLoad: 0,
        scannerCartEnabled: false, scannerCartPending: false, scannerCartReview: null,
        scanner: {
            starting: false,
            cameraActive: false,
            busy: false,
            error: "",
            message: "",
            status: "IDLE",
            progress: 0,
            cameras: [],
            deviceId: "",
            torchSupported: false,
            torchOn: false,
            zoomSupported: false,
            zoom: 1,
            zoomMin: 1,
            zoomMax: 1,
            zoomStep: 0.1,
            manual: "",
            last: null,
            history: [],
            reviewPending: false,
        },
        async openScanner() {
            if (this.scannerOpen || (this.scannerCartEnabled && (this.locked || this.priceDraft))) return;
            this.prepareScannerAudio();
            const mine = ++this.scannerLoad;
            this.scannerOpen = true;
            this.scanner.error = "";
            this.scanner.manual = "";
            this.dialogTrigger = document.activeElement;
            this.$refs.scannerDialog.showModal();
            this.$refs.scannerTitle.focus();
            try {
                const { ScannerUI } =
                    await import("./product-identification/ScannerUI.js");
                if (
                    !this.scannerOpen ||
                    mine !== this.scannerLoad ||
                    !this.$root.isConnected
                )
                    return;
                let controller = controllers.get(this.$root);
                if (!controller) {
                    controller = new ScannerUI({
                        video: this.$refs.scannerVideo,
                        guide: this.$refs.scannerGuide,
                        root: this.$root,
                        resolve: (code, signal, format) =>
                            this.resolveScannerCode(code, signal, format),
                        state: (change) => {
                            Object.assign(this.scanner, change);
                            if (change.reviewPending && change.last && this.scannerCartEnabled && change.last.cart_eligible === true) {
                                const entry = change.last, load = this.scannerLoad;
                                queueMicrotask(() => { if (load === this.scannerLoad && this.scannerOpen) void this.addScannerIdentification(entry); });
                            }
                        },
                        feedback: () => { if (!this.scannerCartEnabled) this.scannerFeedback(); },
                        onClose: () => {
                            this.scannerOpen = false;
                            if(this.consignmentScanning){this.consignmentScanning=false;this.scannerCartEnabled=this.scannerCartBeforeConsignment;}
                            cartConsumers.get(this.$root)?.cancel();
                            this.finishScannerReview({status: 'cancelled', message: 'Escaneo cerrado.'});
                            this.scannerCartPending = false;
                            this.closeDialog("scannerDialog");
                            this.$root
                                .querySelector(".scanner-launch")
                                ?.focus({ preventScroll: true });
                        },
                    });
                    controllers.set(this.$root, controller);
                }
                await controller.open(this.scanner.deviceId);
            } catch {
                if (mine === this.scannerLoad)
                    this.scanner.error =
                        "No se pudo cargar el módulo de identificación. Cierra y vuelve a abrirlo.";
            }
        },
        closeScanner() {
            if(this.consignmentScanning){this.consignmentScanning=false;this.scannerCartEnabled=this.scannerCartBeforeConsignment;}
            ++this.scannerLoad;
            cartConsumers.get(this.$root)?.cancel();
            this.finishScannerReview({status: 'cancelled', message: 'Escaneo cerrado.'});
            this.scannerCartPending = false;
            controllers.get(this.$root)?.close();
            this.scannerOpen = false;
            this.closeDialog("scannerDialog");
        },
        destroyScanner() {
            cartConsumers.get(this.$root)?.cancel();
            this.identificationAudio?.close();
            this.identificationAudio = null;
            ++this.scannerLoad;
            controllers.get(this.$root)?.destroy();
            controllers.delete(this.$root);
            cartConsumers.delete(this.$root);
        },
        scannerCamera() {
            if (!this.scanner.busy && !this.scanner.reviewPending)
                return controllers.get(this.$root)?.open(this.scanner.deviceId);
        },
        scannerZoom() {
            return controllers.get(this.$root)?.zoom(this.scanner.zoom);
        },
        scannerTorch() {
            return controllers.get(this.$root)?.torch();
        },
        scannerReview(outcome) {
            if (this.scannerCartPending) return;
            return controllers.get(this.$root)?.review(outcome);
        },
        async resolveScannerCode(code, signal, format = "exact") {
            if(String(code).startsWith('PSR-POS-TOKEN:')){if(!this.accountsEnabled||!this.accountsTokensEnabled)return {status:'blocked',cart_eligible:false,message:'Las fichas de cuentas no están habilitadas.'};return this.scanAccountToken(String(code));}
            const origin=this.activeAccountUuid||this.draftUuid;
            if(this.consignmentScanning) return this.resolveConsignmentScan(code,signal,format);
            const base = this.base.replace(/\/cashier\/?$/, '');
            const response = await fetch(base + '/products/identify?' + new URLSearchParams({scan_code: code, scan_format: format}), {signal, credentials: 'same-origin', headers: {Accept: 'application/json'}});
            const result = await response.json();
            if (!response.ok) throw new Error(({401: 'Tu sesión expiró. Inicia sesión nuevamente.', 403: 'No tienes permiso para consultar productos.', 429: 'Espera un momento antes de volver a identificar.'})[response.status] || 'No se pudo consultar el identificador. Revisa la conexión.');
            if(origin!==(this.activeAccountUuid||this.draftUuid))return {status:'blocked',cart_eligible:false,message:'La cuenta cambió. Vuelve a escanear el producto.'};
            return result.data;
        },
        scannerManual() {
            return controllers.get(this.$root)?.submit(this.scanner.manual);
        },
        finishScannerReview(result) {
            const pending = this.scannerCartReview;
            if (pending) { this.scannerCartReview = null; pending.resolve(result); }
        },
        scannerLineProcessed(id, tier, result) {
            if (this.scannerCartReview?.id === id && this.scannerCartReview.tier === tier) this.finishScannerReview(result);
        },
        async addScannerIdentification(entry) {
            if (!this.scannerCartEnabled || this.scannerCartPending || this.locked || !this.canRecord) return;
            const load = this.scannerLoad, active = () => this.scannerOpen && load === this.scannerLoad && this.scanner.last?.id === entry.id && this.$root.isConnected !== false;
            let consumer = cartConsumers.get(this.$root);
            if (!consumer) {
                consumer = new PosScannerCart({
                context: () => ({account: this.activeAccountUuid||this.draftUuid, location: this.form.warehouse_location_id, type: this.form.client_type_id || null}),
                resolve: async (identified, context, signal) => {
                    if (!context.location) return {status: 'blocked', message: 'Selecciona un punto de venta antes de agregar al carrito.'};
                    return (await this.api('/barcode?' + new URLSearchParams({scan_code: identified.code, scan_format: identified.scanFormat || 'exact', identification_cart: '1', location_id: context.location, ...(context.type ? {client_type_id: context.type} : {})}), 'GET', undefined, signal)).data;
                },
                add: async (result, current) => {
                    if (!current() || this.locked) return {status: 'blocked', message: 'El POS no está disponible para agregar el producto.'};
                    const product = {...result.product}, offer = product.price_options[0]; product.selected_tier = offer.key;
                    const added = this.add(product, 1);
                    if (this.priceDraft) return new Promise(resolve => { this.scannerCartReview = {id: offer.product_id || product.id, tier: offer.price_tier || offer.key, resolve}; });
                    return added || {status: 'blocked', message: this.error || 'El producto requiere revisión.'};
                },
                afterAdd: async () => { if (this.keepCart) await this.flushDraft(); },
            });
                cartConsumers.set(this.$root, consumer);
            }
            this.scannerCartPending = true; this.scanner.message = 'Revisando la presentación para agregar al carrito…';
            try {
                const result = await consumer.handle(entry, active);
                if (!active()) return;
                if (result.status === 'added') {
                    controllers.get(this.$root)?.review('identified');
                    this.scanner.message = result.message || 'Se agregó una unidad de la presentación al carrito.';
                    this.scanner.error = result.warning || ''; if (!result.duplicate) this.scannerFeedback();
                } else { this.scanner.error = result.message || 'No se agregó el producto.'; }
            } finally { if (load === this.scannerLoad) this.scannerCartPending = false; }
        },
        prepareScannerAudio() {
            if (!this.prefs.sound) return;
            try {
                const Audio = window.AudioContext || window.webkitAudioContext;
                if (Audio) {
                    this.identificationAudio ??= new Audio();
                    void this.identificationAudio.resume().catch(() => {});
                }
            } catch {
                /* Optional feedback. */
            }
        },
        scannerFeedback() {
            try {
                if (this.prefs.haptic) navigator.vibrate?.(60);
            } catch {
                /* Optional feedback. */
            }
            if (!this.prefs.sound) return;
            try {
                const Audio = window.AudioContext || window.webkitAudioContext;
                if (!Audio) return;
                this.identificationAudio ??= new Audio();
                const context = this.identificationAudio;
                const play = () => {
                    const oscillator = context.createOscillator(),
                        gain = context.createGain();
                    gain.gain.value = 0.08;
                    oscillator.frequency.value = 740;
                    oscillator.connect(gain);
                    gain.connect(context.destination);
                    oscillator.start();
                    oscillator.stop(context.currentTime + 0.1);
                    oscillator.onended = () => {
                        oscillator.disconnect();
                        gain.disconnect();
                    };
                };
                if (context.state === "suspended")
                    void context
                        .resume()
                        .then(play)
                        .catch(() => {});
                else play();
            } catch {
                /* Identification remains valid without sound. */
            }
        },
    };
}
