import { accountDisplayName } from "./pos-account-label.js";
import { accessHeaders, requestAccessRefresh } from "./access-context.js";
import { posToday } from "./pos-date.js";
const terminal = new Set(["cancelled", "expired", "refunded"]);
export function posQrPayments(user) {
    let pointLookup = null;
    let pointLookupContext = null;
    let pointLookupSequence = 0;
    return {
        decorationPaymentsEnabled: true,
        pointPaymentsEnabled: true,
        pointTerminal: null,
        pointStateLoading: false,
        pointStateError: "",
        qrCombined: false,
        setQrCombined(enabled) {
            this.qrCombined = enabled;
            if (!enabled) {
                this.qrCashPlan = "0.00";
                this.qrTransferPlan = "0.00";
                this.qrReference = "";
            }
        },
        pointElectronicAmountLabel() {
            try {
                const amount =
                    this.dueNow -
                    this.cents(this.qrCashPlan.replace(",", ".")) -
                    this.cents(this.qrTransferPlan.replace(",", "."));
                return amount >= 0n
                    ? this.money(amount) + " MXN"
                    : "Revisa la distribución";
            } catch {
                return "Revisa la distribución";
            }
        },
        pointPaymentPresentation() {
            const state = (code, title, description, tone = "warning") => ({
                code,
                title,
                description,
                tone,
            });
            if (this.qrBusy)
                return state(
                    "sending",
                    "Preparando el cobro…",
                    "Espera a que termine la operación en curso.",
                    "info",
                );
            if (this.pointStateLoading)
                return state(
                    "loading",
                    "Verificando la terminal…",
                    "Estamos consultando la configuración de tu caja.",
                    "info",
                );
            if (this.pointStateError)
                return state(
                    "error",
                    "No pudimos consultar la terminal",
                    this.pointStateError,
                );
            if (!this.pointTerminal)
                return state(
                    "missing",
                    "No hay una terminal disponible para esta caja",
                    "Revisa con administración la asignación y el modo de la terminal.",
                );
            if (
                Number(this.pointTerminal.location_id) !==
                Number(this.form.warehouse_location_id)
            )
                return state(
                    "location",
                    "La terminal pertenece a otra ubicación",
                    "La ubicación de esta venta no coincide con la del turno de la terminal.",
                );
            if (this.pointTerminal.busy)
                return state(
                    "busy",
                    "La terminal está atendiendo otro cobro",
                    "Consulta el pago pendiente antes de iniciar otro.",
                );
            if (!this.decorationPaymentsEnabled || !this.pointPaymentsEnabled)
                return state(
                    "unavailable",
                    "Cobro por terminal no disponible",
                    "Este medio no está habilitado para tu sesión. Puedes volver a consultar.",
                );
            return state(
                "available",
                "Terminal disponible según la última consulta",
                "El pago se confirmará después de verificar el resultado.",
                "success",
            );
        },
        pointPaymentNotices() {
            const state = this.pointPaymentPresentation();
            return state.code === "available" ? [] : [state];
        },
        qrImageUrl: null,
        qrImageKey: null,
        qrImageController: null,
        qrCreatingAccount: null,
        qrEnabled: false,
        qrPayments: {},
        qrSelected: null,
        qrBusy: false,
        qrError: "",
        qrImageError: "",
        qrImageLoading: false,
        qrTimer: null,
        qrPolling: false,
        qrInitialized: false,
        qrReport: null,
        qrEvents: [],
        qrFilters: {
            from: "",
            to: "",
            status: "",
            location_id: "",
            seller_id: "",
            reference: "",
            method: "",
        },
        qrSound: false,
        qrAudio: null,
        qrRefundReason: "",
        qrRefundRequest: null,
        qrCashPlan: "0.00",
        qrTransferPlan: "0.00",
        qrReference: "",
        qrCashReceived: "0.00",
        qrTransferReceived: "0.00",
        qrNotice: "",
        qrListener: null,
        qrAccountName(p) {
            return accountDisplayName({
                number: p.account_number || p.reference,
                alias: p.account_alias,
                customer_name: p.account_customer_name,
            });
        },
        currentQrHeld() {
            const p = this.qrPayments[this.draftUuid];
            return (
                this.qrCreatingAccount === this.draftUuid ||
                (!!p &&
                    !terminal.has(p.status) &&
                    !(p.payment_channel === "point" && p.status === "failed") &&
                    !p.applied_at)
            );
        },
        async initQrPayments() {
            this.$watch?.("qrSelected", () => void this.loadQrImage());
            this.qrListener = () => {
                if (!document.hidden) void this.pollQrPayments();
            };
            document.addEventListener("visibilitychange", this.qrListener);
            await this.pollQrPayments();
            await this.loadDecorationState();
        },
        async loadDecorationState() {
            const context = `${this.draftUuid || ""}:${this.form?.warehouse_location_id || ""}`;
            if (pointLookup && pointLookupContext === context)
                return pointLookup;
            const sequence = ++pointLookupSequence;
            pointLookupContext = context;
            this.pointStateLoading = true;
            this.pointStateError = "";
            pointLookup = (async () => {
                try {
                    const state = (await this.api("/decoration-payments/state"))
                        .data;
                    if (sequence !== pointLookupSequence) return;
                    this.decorationPaymentsEnabled = state.enabled;
                    this.pointPaymentsEnabled = state.point_enabled;
                    this.pointTerminal = state.terminal || null;
                } catch {
                    if (sequence !== pointLookupSequence) return;
                    this.pointStateError =
                        "Intenta nuevamente. Si el problema continúa, revisa tu conexión o sesión.";
                    this.decorationPaymentsEnabled = true;
                    this.pointPaymentsEnabled = false;
                    this.pointTerminal = null;
                } finally {
                    if (sequence === pointLookupSequence) {
                        this.pointStateLoading = false;
                        pointLookup = null;
                    }
                }
            })();
            return pointLookup;
        },
        destroyQrPayments() {
            clearTimeout(this.qrTimer);
            document.removeEventListener("visibilitychange", this.qrListener);
            this.qrListener = null;
            void this.qrAudio?.close();
            this.qrImageController?.abort();
            if (this.qrImageUrl) URL.revokeObjectURL(this.qrImageUrl);
        },
        receiveQrPayments(rows, enabled = this.qrEnabled) {
            this.qrEnabled = enabled;
            const next = { ...this.qrPayments };
            for (const p of rows || []) {
                const before = next[p.account_uuid];
                if (
                    this.qrInitialized &&
                    before &&
                    !before.paid_at &&
                    p.paid_at
                ) {
                    let seen = [];
                    try {
                        seen = JSON.parse(
                            localStorage.getItem("pos.qr.seen." + user) || "[]",
                        );
                    } catch {}
                    if (!seen.includes(p.uuid)) {
                        this.qrBeep();
                        try {
                            localStorage.setItem(
                                "pos.qr.seen." + user,
                                JSON.stringify([...seen, p.uuid].slice(-100)),
                            );
                        } catch {}
                    }
                    this.qrNotice = `Pago recibido · ${this.qrAccountName(p)} · ${this.money(BigInt(p.amount_cents))}`;
                }
                next[p.account_uuid] = p;
                if (this.qrSelected?.uuid === p.uuid) this.qrSelected = p;
            }
            this.qrPayments = next;
        },
        async pollQrPayments() {
            if (this.qrPolling || !this.qrListener) return;
            clearTimeout(this.qrTimer);
            this.qrPolling = true;
            let delay = 15000;
            try {
                const accounts = [
                    ...new Set(
                        [
                            ...(this.accountRows || []).map((a) => a.uuid),
                            this.draftUuid,
                        ].filter(Boolean),
                    ),
                ].slice(0, 50);
                if (!accounts.length) return;
                const d = (
                    await this.api("/qr-payments/state", "POST", { accounts })
                ).data;
                this.receiveQrPayments(d.payments, d.enabled);
                this.qrInitialized = true;
                if (
                    Object.values(this.qrPayments).some(
                        (p) => !p.applied_at && !terminal.has(p.status),
                    )
                )
                    delay = Math.max(5, d.polling_interval || 5) * 1000;
            } catch {
                delay = 30000;
            } finally {
                this.qrPolling = false;
                if (this.qrListener)
                    this.qrTimer = setTimeout(
                        () => this.pollQrPayments(),
                        document.hidden ? 30000 : delay,
                    );
            }
        },
        async generateQrPayment() {
            const channel =
                this.paymentMethod === "point"
                    ? "point"
                    : this.paymentMethod === "decoration_qr"
                      ? "oauth_online"
                      : "online";
            if (
                this.qrBusy ||
                (channel === "online"
                    ? !this.qrEnabled
                    : !this.decorationPaymentsEnabled) ||
                (channel === "point" && !this.pointPaymentsEnabled)
            )
                return;
            const account = this.draftUuid;
            const frame = this.accountsEnabled ? this.captureAccount() : null;
            const decimal = (value) => /^\d{1,9}(?:[.,]\d{1,2})?$/.test(value);
            if (!decimal(this.qrCashPlan) || !decimal(this.qrTransferPlan)) {
                this.paymentError =
                    "Indica importes válidos para el pago combinado.";
                return;
            }
            const components = {
                cash_component_cents: Number(
                    this.cents(this.qrCashPlan.replace(",", ".")),
                ),
                transfer_component_cents: Number(
                    this.cents(this.qrTransferPlan.replace(",", ".")),
                ),
                transfer_reference: this.qrReference,
                physical_stock_confirmed: this.physicalConfirmed,
            };
            this.qrBusy = true;
            this.qrCreatingAccount = account;
            this.paymentError = "";
            try {
                if (frame) await this.saveAccountFrame(frame);
                else await this.flushDraft();
                const p = (
                    await this.api(
                        "/drafts/" +
                            account +
                            (channel === "point"
                                ? "/point-payment"
                                : channel === "oauth_online"
                                  ? "/decoration-payment"
                                  : "/qr-payment"),
                        "POST",
                        {
                            request_id: crypto.randomUUID(),
                            revision: frame
                                ? frame.draftRevision
                                : this.draftRevision,
                            ...components,
                        },
                    )
                ).data;
                this.receiveQrPayments([p]);
                if (this.draftUuid === account) {
                    this.closePayment();
                    this.openQrPayment(p);
                } else
                    this.qrNotice =
                        "QR preparado para otra cuenta. Consulta Pagos QR.";
            } catch (e) {
                this.paymentError =
                    e.message ||
                    "Sin confirmación. Consulta Pagos QR antes de intentar otro cobro.";
                await this.pollQrPayments();
            } finally {
                this.qrBusy = false;
                this.qrCreatingAccount = null;
            }
        },
        openQrPayment(payment = null) {
            this.qrError = "";
            if (this.qrSelected?.uuid !== payment?.uuid) {
                this.qrRefundRequest = null;
                this.qrRefundReason = "";
            }
            this.qrSelected = payment;
            this.showDialog("qrDialog");
            void this.loadQrImage();
        },
        async loadQrImage(retry = false) {
            const p = this.qrSelected,
                key = p?.qr_url ? p.uuid + ":" + p.qr_url : null;
            if (!retry && key && this.qrImageKey === key) return;
            this.qrImageController?.abort();
            if (this.qrImageUrl) URL.revokeObjectURL(this.qrImageUrl);
            this.qrImageUrl = null;
            this.qrImageKey = key;
            this.qrImageError = "";
            this.qrImageLoading = false;
            if (!key) return;
            const controller = new AbortController();
            this.qrImageController = controller;
            this.qrImageLoading = true;
            const timer = setTimeout(() => controller.abort(), 15000);
            try {
                // Use the authenticated page origin, including when a proxy generated an HTTP URL.
                // Ignore the URL host and use only the known payment identity, never a remote image host.
                const path =
                    "/cashier/qr-payments/" +
                    encodeURIComponent(p.uuid) +
                    "/qr";
                const response = await fetch(path, {
                    credentials: "same-origin",
                    cache: "no-store",
                    signal: controller.signal,
                    headers: {
                        ...accessHeaders(),
                        ...(this.deviceId
                            ? { "X-POS-Device": this.deviceId }
                            : {}),
                        Accept: "image/svg+xml, application/json",
                    },
                });
                requestAccessRefresh(response.status);
                if ([401, 403].includes(response.status))
                    throw Error(
                        "No se pudo cargar el QR. Verifica tu sesión y el acceso a esta cuenta.",
                    );
                if (response.status === 409)
                    throw Error(
                        "Este QR ya no está disponible. Consulta el estado del pago.",
                    );
                if (
                    !response.ok ||
                    !response.headers
                        .get("Content-Type")
                        ?.startsWith("image/svg+xml")
                )
                    throw Error("No se pudo cargar el QR. Consulta su estado.");
                const blob = await response.blob();
                if (
                    this.qrImageKey === key &&
                    this.qrImageController === controller &&
                    !controller.signal.aborted
                )
                    this.qrImageUrl = URL.createObjectURL(blob);
            } catch (e) {
                if (
                    this.qrImageKey === key &&
                    this.qrImageController === controller
                ) {
                    this.qrImageKey = null;
                    this.qrImageError =
                        e.name === "AbortError"
                            ? "La carga del QR no se confirmó. Reintenta cargarlo o consulta el pago."
                            : e.message;
                }
            } finally {
                clearTimeout(timer);
                if (this.qrImageController === controller)
                    this.qrImageLoading = false;
            }
        },
        async qrAction(action) {
            const p = this.qrSelected;
            if (!p || this.qrBusy) return;
            if (
                action === "cancel" &&
                !window.confirm(
                    "Solicitar cancelación a Mercado Pago. La cuenta seguirá protegida hasta recibir la confirmación. ¿Continuar?",
                )
            )
                return;
            this.qrBusy = true;
            this.qrError = "";
            try {
                const body =
                    action === "finalize"
                        ? {
                              cash_received_cents: Number(
                                  this.cents(this.qrCashReceived),
                              ),
                              transfer_received_cents: Number(
                                  this.cents(this.qrTransferReceived),
                              ),
                              transfer_reference: this.qrReference,
                          }
                        : {};
                const result = (
                    await this.api(
                        "/qr-payments/" + p.uuid + "/" + action,
                        "POST",
                        body,
                    )
                ).data;
                if (result?.account_uuid) this.receiveQrPayments([result]);
                await this.pollQrPayments();
            } catch (e) {
                this.qrError =
                    e.message ||
                    "Sin confirmación. El pago se conserva para revisión.";
            } finally {
                this.qrBusy = false;
            }
        },
        async refundPoint() {
            if (
                this.qrBusy ||
                !this.qrSelected ||
                this.qrSelected.payment_channel !== "point"
            )
                return;
            if (
                !window.confirm(
                    "Solicitar el reembolso electrónico completo de este pago. ¿Continuar?",
                )
            )
                return;
            this.qrRefundRequest ??= crypto.randomUUID();
            this.qrBusy = true;
            this.qrError = "";
            try {
                const result = (
                    await this.api(
                        "/qr-payments/" + this.qrSelected.uuid + "/refund",
                        "POST",
                        {
                            request_id: this.qrRefundRequest,
                            reason: this.qrRefundReason,
                        },
                    )
                ).data;
                this.receiveQrPayments([result]);
                this.qrError =
                    result.status === "refunded"
                        ? "Reembolso confirmado por el proveedor. Revisa la conciliación de la venta."
                        : "Solicitud registrada. Consulta el estado antes de realizar otra devolución.";
            } catch (e) {
                this.qrError = e.message;
            } finally {
                this.qrBusy = false;
            }
        },
        qrShareUrl() {
            const p = this.qrSelected;
            if (
                !p?.checkout_url ||
                (p.expires_at && new Date(p.expires_at).getTime() <= Date.now())
            )
                throw Error(
                    "Actualiza el estado: este enlace ya no está disponible.",
                );
            const u = new URL(p.checkout_url);
            if (
                u.protocol !== "https:" ||
                u.hostname !== "www.mercadopago.com.mx" ||
                u.username ||
                u.password
            )
                throw Error("Enlace de pago no válido.");
            return u.href;
        },
        async shareQr(kind) {
            try {
                const url = this.qrShareUrl();
                if (kind === "copy") {
                    await navigator.clipboard.writeText(url);
                    this.qrError = "Enlace copiado.";
                }
                if (kind === "share" && navigator.share)
                    await navigator.share({
                        title: "Pago · Pirotecnia San Rafael",
                        url,
                    });
                if (kind === "whatsapp")
                    window.open(
                        "https://wa.me/" +
                            (this.qrSelected.customer_phone || "").replace(
                                /\D/g,
                                "",
                            ) +
                            "?text=" +
                            encodeURIComponent(
                                "Pirotecnia San Rafael · " +
                                    this.qrSelected.reference +
                                    "\n" +
                                    url,
                            ),
                        "_blank",
                        "noopener,noreferrer",
                    );
            } catch (e) {
                if (e.name !== "AbortError") this.qrError = e.message;
            }
        },
        async fullscreenQr() {
            try {
                await this.$refs.qrCustomer.requestFullscreen();
            } catch {
                this.qrError =
                    "Tu navegador no permite pantalla completa. Puedes ampliar el código con el zoom.";
            }
        },
        posReportToday(days = 0) {
            const d = new Date(posToday() + "T12:00:00");
            d.setDate(d.getDate() - days);
            return (
                d.getFullYear() +
                "-" +
                String(d.getMonth() + 1).padStart(2, "0") +
                "-" +
                String(d.getDate()).padStart(2, "0")
            );
        },
        async loadQrReport(page = 1) {
            try {
                const filters = Object.fromEntries(
                    Object.entries(this.qrFilters).filter(([, v]) => v),
                );
                this.qrReport = (
                    await this.api(
                        "/qr-payments/report?" +
                            new URLSearchParams({ ...filters, page }),
                    )
                ).data;
                this.showDialog("qrReportDialog");
            } catch (e) {
                this.error = e.message;
                this.qrError = e.message;
            }
        },
        async inspectQrReport(p) {
            this.qrEvents = [];
            try {
                this.qrEvents = (
                    await this.api("/qr-payments/" + p.uuid + "/events")
                ).data;
                this.closeDialog("qrReportDialog");
                this.openQrPayment(p);
            } catch (e) {
                this.qrError = e.message;
            }
        },
        enableQrSound() {
            try {
                this.qrSound = !this.qrSound;
                if (this.qrSound) {
                    this.qrAudio ??= new (
                        window.AudioContext || window.webkitAudioContext
                    )();
                    void this.qrAudio.resume();
                }
            } catch {
                this.qrSound = false;
            }
        },
        qrBeep() {
            if (!this.qrSound || !this.qrAudio) return;
            try {
                const oscillator = this.qrAudio.createOscillator(),
                    gain = this.qrAudio.createGain();
                oscillator.connect(gain);
                gain.connect(this.qrAudio.destination);
                gain.gain.value = 0.06;
                oscillator.frequency.value = 660;
                oscillator.start();
                oscillator.stop(this.qrAudio.currentTime + 0.18);
            } catch {}
        },
        async openQrReceipt() {
            const p = this.qrSelected;
            if (!p?.sale_id || !p.applied_at) return;
            try {
                this.selected = (await this.api("/sales/" + p.sale_id)).data;
                this.closeDialog("qrDialog");
            } catch (e) {
                this.qrError = e.message;
            }
        },
    };
}
