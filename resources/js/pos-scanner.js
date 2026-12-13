const controllers = new WeakMap();
export function posScanner(user) {
    return {
        scannerOpen: false, scannerReview: null, scannerLoad: 0,
        scanner: {starting: false, cameraActive: false, busy: false, queued: 0, error: '', message: '', cameras: [], deviceId: '', torchSupported: false, torchOn: false, zoomSupported: false, zoom: 1, zoomMin: 1, zoomMax: 1, zoomStep: .1, repeatAvailable: false, continuous: true, manual: '', last: null},
        scannerPreference() {
            try { localStorage.setItem(`pos.scanner.${user}`, JSON.stringify({continuous: this.scanner.continuous})); } catch { /* A preference is optional; the active cart is unaffected. */ }
            const controller = controllers.get(this.$root); if (controller) controller.continuous = this.scanner.continuous;
        },
        async openScanner() {
            if (this.scannerOpen || this.locked || !this.canRecord) return;
            if (!this.form.warehouse_location_id) { this.error = 'Selecciona el punto de venta antes de escanear.'; return; }
            try { this.scanner.continuous = JSON.parse(localStorage.getItem(`pos.scanner.${user}`) || '{}').continuous !== false; } catch { this.scanner.continuous = true; }
            const mine = ++this.scannerLoad; this.scannerOpen = true; this.scanner.error = ''; this.scanner.manual = '';
            this.dialogTrigger = document.activeElement;
            if (!this.$refs.scannerDialog.open) this.$refs.scannerDialog.showModal();
            this.$refs.scannerTitle.focus();
            try {
                const {PosCameraScanner} = await import('./pos-camera-scanner.js');
                if (!this.scannerOpen || mine !== this.scannerLoad || !this.$root.isConnected) return;
                let controller = controllers.get(this.$root);
                if (!controller) {
                    controller = new PosCameraScanner({video: this.$refs.scannerVideo, root: this.$root,
                        resolve: (code, signal, format) => this.resolveScannerCode(code, signal, format),
                        process: (result, active, pause) => this.processScannedProduct(result, active, pause),
                        state: change => Object.assign(this.scanner, change),
                        onPause: () => this.finishScannerReview({status: 'cancelled', message: 'Escaneo cerrado. El carrito se conserva.'}),
                        onClose: () => { this.scannerOpen = false; if (this.$refs.scannerDialog) this.closeDialog('scannerDialog'); if (!this.priceDraft && document.visibilityState !== 'hidden' && this.$root.isConnected) { const target = window.matchMedia('(pointer:coarse)').matches ? this.$root.querySelector('.scanner-launch') : this.$refs.searchInput; target?.focus({preventScroll: true}); } },
                    }); controllers.set(this.$root, controller);
                }
                controller.continuous = this.scanner.continuous;
                await controller.open(this.scanner.deviceId);
            } catch { if (mine === this.scannerLoad) this.scanner.error = 'No se pudo cargar el lector de cámara. Escribe el código manualmente o vuelve a abrirlo.'; }
        },
        closeScanner() {
            ++this.scannerLoad; controllers.get(this.$root)?.close(); this.scannerOpen = false;
            this.finishScannerReview({status: 'cancelled', message: 'Escaneo cerrado. El carrito se conserva.'}); if (this.$refs.scannerDialog) this.closeDialog('scannerDialog');
        },
        destroyScanner() { ++this.scannerLoad; controllers.get(this.$root)?.destroy(); controllers.delete(this.$root); },
        scannerCamera() { if (this.scanner.busy) return; const controller = controllers.get(this.$root); if (controller) return controller.open(this.scanner.deviceId); this.closeScanner(); return this.openScanner(); },
        scannerZoom() { return controllers.get(this.$root)?.zoom(this.scanner.zoom); },
        scannerRepeat() { return controllers.get(this.$root)?.repeat(); },
        scannerTorch() { return controllers.get(this.$root)?.torch(); },
        async resolveScannerCode(code, signal, format = '') {
            const context = {location: this.form.warehouse_location_id, type: this.form.client_type_id};
            const response = await this.api('/barcode?' + new URLSearchParams({scan_code: code, ...(format ? {scan_format: format} : {}), location_id: context.location, ...(context.type ? {client_type_id: context.type} : {})}), 'GET', undefined, signal);
            return {...response.data, scanContext: context};
        },
        async scannerManual() {
            if (!this.scanner.manual.length || this.scanner.manual.length > 255) { this.scanner.error = 'Escribe un código de hasta 255 caracteres.'; return; }
            const controller = controllers.get(this.$root);
            if (controller) return controller.submit(this.scanner.manual, true);
            if (this.scanner.busy) return;
            ++this.scannerLoad; // A pending camera-module import must not race manual processing.
            this.scanner.busy = true; this.scanner.error = '';
            try {
                const result = await this.resolveScannerCode(this.scanner.manual);
                if (!this.scannerOpen) return;
                const processed = result.status === 'recognized' ? await this.processScannedProduct(result, () => this.scannerOpen, () => {}) : result;
                if (!this.scannerOpen) return;
                if (processed.status === 'added') { this.scanner.last = processed; this.scanner.message = processed.message; this.scanner.error = processed.warning || ''; if (!this.scanner.continuous) this.closeScanner(); }
                else this.scanner.error = processed.message;
            } catch (error) { this.scanner.error = error.status ? error.message : 'Sin conexión al servidor. Conservamos el carrito; vuelve a intentar cuando tengas red.'; }
            finally { this.scanner.busy = false; }
        },
        finishScannerReview(result) { const pending = this.scannerReview; if (pending) { this.scannerReview = null; pending.resolve(result); } },
        scannerLineProcessed(id, tier, result) { if (this.scannerReview?.id === id && this.scannerReview.tier === tier) this.finishScannerReview(result); },
        async processScannedProduct(result, active, pause) {
            if (!active() || this.locked || result.scanContext.location !== this.form.warehouse_location_id || result.scanContext.type !== this.form.client_type_id) return {status: 'blocked', message: 'La operación requiere revisión. Espera a que el POS esté disponible y vuelve a escanear.'};
            const product = {...result.product}, offer = product.price_options[0]; product.selected_tier = offer.key;
            let processed = this.add(product);
            if (this.priceDraft) {
                pause();
                processed = await new Promise(resolve => { this.scannerReview = {id: offer.product_id || product.id, tier: offer.price_tier || offer.key, resolve}; });
            }
            if (processed?.status !== 'added') return processed || {status: 'blocked', message: this.error || 'La operación requiere revisión. No se agregó el producto.'};
            // The mutation already succeeded in the existing cart. A draft-save failure must never replay the addition.
            if (this.keepCart) {
                try { await this.flushDraft(); }
                catch { processed.warning = 'El producto está en el carrito, pero su guardado está pendiente. Reintenta Guardar desde el POS; no vuelvas a agregarlo por ese motivo.'; }
            }
            if (active()) this.scannerFeedback();
            return processed;
        },
        scannerFeedback() {
            try { if (this.prefs.haptic) navigator.vibrate?.(80); } catch { /* Optional device feedback cannot invalidate an added item. */ }
            if (!this.prefs.sound) return;
            try {
                const Audio = window.AudioContext || window.webkitAudioContext; if (!Audio) return;
                const context = new Audio(); if (context.state === 'suspended') { void context.close(); return; } const oscillator = context.createOscillator(), gain = context.createGain(); gain.gain.value = .08;
                oscillator.frequency.value = 880; oscillator.connect(gain); gain.connect(context.destination); oscillator.start(); oscillator.stop(context.currentTime + .1); oscillator.onended = () => void context.close();
            } catch { /* Optional feedback must never affect the cart result. */ }
        },
    };
}
