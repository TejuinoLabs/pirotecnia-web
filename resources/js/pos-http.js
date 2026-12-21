/** POS transport: bounded requests, explicit HTTP errors, and no implicit payment retries. */
export class PosHttpError extends Error {
    constructor(
        message,
        {
            kind,
            status = 0,
            confirmation = "unknown",
            correlationId,
            retryAfterMs = 0,
            code,
            causeKind,
        } = {},
    ) {
        super(message);
        Object.assign(this, {
            kind,
            status,
            confirmation,
            correlationId,
            retryAfterMs,
            code: code || kind,
            causeKind,
        });
        this.name = kind === "REQUEST_ABORTED" ? "AbortError" : "PosHttpError";
    }
}
const statuses = {
    400: "VALIDATION_ERROR",
    401: "UNAUTHORIZED",
    403: "FORBIDDEN",
    404: "NOT_FOUND",
    408: "TIMEOUT",
    409: "CONFLICT",
    419: "CSRF_EXPIRED",
    422: "VALIDATION_ERROR",
    429: "RATE_LIMITED",
    500: "SERVER_ERROR",
    502: "SERVICE_UNAVAILABLE",
    503: "SERVICE_UNAVAILABLE",
    504: "TIMEOUT",
};
const messages = {
    NETWORK_ERROR:
        "No hay comunicación con el servidor. Conservamos los cambios pendientes; puedes continuar capturando.",
    TIMEOUT:
        "El servidor tardó demasiado. El resultado sigue pendiente; reintenta la misma operación.",
    REQUEST_ABORTED: "La consulta se canceló.",
    INVALID_RESPONSE:
        "El servidor respondió con un formato inesperado. Conserva los cambios y reintenta.",
    SESSION_EXPIRED:
        "Tu sesión venció. Protege el carrito e inicia sesión para sincronizar.",
    UNAUTHORIZED: "Se requiere iniciar sesión para sincronizar.",
    CSRF_EXPIRED:
        "La sesión necesita renovar su protección. Conservamos el carrito.",
    FORBIDDEN:
        "Tu usuario ya no tiene permiso para esta operación. El carrito se conserva.",
    NOT_FOUND:
        "El registro no está disponible. Conservamos el carrito para revisarlo.",
    CONFLICT:
        "La operación cambió en el servidor. Revisa las diferencias antes de continuar.",
    VALIDATION_ERROR: "Revisa los datos de esta operación.",
    RATE_LIMITED:
        "El servidor pide esperar antes de sincronizar. Puedes continuar capturando.",
    SERVER_ERROR:
        "El servidor no completó la respuesta. Reintenta la misma operación para conocer su resultado.",
    SERVICE_UNAVAILABLE:
        "El servicio no está disponible temporalmente. La operación queda pendiente de confirmar.",
    UNKNOWN_CONFIRMATION:
        "No hay una confirmación válida del servidor. Reintenta la misma operación; no la registres de nuevo.",
};
export function retryAfter(value, now = Date.now()) {
    if (!value) return 0;
    const seconds = Number(value);
    return Number.isFinite(seconds)
        ? Math.max(0, seconds * 1000)
        : Math.max(0, (Date.parse(value) || now) - now);
}
function loginResponse(response, text = "") {
    return (
        /\/(?:login|iniciar-sesion)(?:[/?#]|$)/i.test(response.url || "") ||
        (/text\/html/i.test(response.headers?.get("content-type") || "") &&
            /<(?:form|input)\b[^>]*(?:login|password)|name=["']password["']/i.test(
                text,
            ))
    );
}
export async function posRequest(
    url,
    {
        method = "GET",
        body,
        headers = {},
        signal,
        timeoutMs = 20000,
        fetcher = globalThis.fetch,
        online = () => globalThis.navigator?.onLine !== false,
        onEvent = () => {},
        refreshSession,
        correlationId = crypto.randomUUID(),
        csrfRetry = true,
    } = {},
) {
    const mutation = !["GET", "HEAD", "OPTIONS"].includes(method.toUpperCase()),
        started = Date.now();
    let response,
        sent = false,
        timer,
        externalAbort;
    const emit = (event) => {
        try {
            onEvent(event);
        } catch {
            /* Diagnostics cannot turn an acknowledgement into a business failure. */
        }
    };
    const controller = new AbortController();
    let fail;
    const interrupted = new Promise((_, reject) => {
        fail = reject;
    });
    const error = (kind, extra = {}) =>
        new PosHttpError(messages[kind] || messages.INVALID_RESPONSE, {
            kind,
            status: response?.status || 0,
            confirmation: mutation && sent ? "unknown" : "not_sent",
            correlationId,
            ...extra,
        });
    const abort = (kind) => {
        controller.abort();
        fail(error(kind));
    };
    const transport = (async () => {
        if (!online()) throw error("NETWORK_ERROR");
        if (signal?.aborted) throw error("REQUEST_ABORTED");
        sent = true;
        response = await fetcher(url, {
            method,
            headers: { ...headers, "X-POS-Correlation-ID": correlationId },
            body: body === undefined ? undefined : JSON.stringify(body),
            signal: controller.signal,
            credentials: "same-origin",
            redirect: "follow",
            cache: "no-store",
        });
        let text = "",
            parsed,
            invalid = false;
        try {
            text = await response.text();
            try {
                parsed = text ? JSON.parse(text) : null;
            } catch {
                invalid = true;
            }
        } catch {
            invalid = true;
        }
        if (loginResponse(response, text))
            throw error("SESSION_EXPIRED", { confirmation: "rejected" });
        if (response.redirected)
            throw error(mutation ? "UNKNOWN_CONFIRMATION" : "INVALID_RESPONSE");
        if (!response.ok) {
            const kind =
                statuses[response.status] ||
                (response.status >= 500 ? "SERVER_ERROR" : "INVALID_RESPONSE");
            const rejected =
                response.status >= 400 &&
                response.status < 500 &&
                response.status !== 408;
            let message = messages[kind];
            if (kind === "VALIDATION_ERROR") {
                const detail =
                    Object.values(parsed?.errors || {})
                        .flat()
                        .filter((v) => typeof v === "string")
                        .join(" ") || parsed?.message;
                if (detail && !detail.startsWith("The ")) message = detail;
            }
            throw new PosHttpError(message, {
                kind,
                status: response.status,
                confirmation: rejected
                    ? "rejected"
                    : mutation
                      ? "unknown"
                      : "not_sent",
                correlationId,
                retryAfterMs: retryAfter(response.headers?.get("Retry-After")),
                code: parsed?.code,
            });
        }
        if (invalid || !parsed || typeof parsed !== "object")
            throw error(
                mutation ? "UNKNOWN_CONFIRMATION" : "INVALID_RESPONSE",
                { causeKind: "INVALID_RESPONSE" },
            );
        return parsed;
    })();
    try {
        timer = setTimeout(() => abort("TIMEOUT"), timeoutMs);
        if (signal) {
            externalAbort = () => abort("REQUEST_ABORTED");
            signal.addEventListener("abort", externalAbort, { once: true });
            if (signal.aborted) externalAbort();
        }
        const result = await Promise.race([transport, interrupted]);
        emit({
            correlationId,
            method,
            status: response.status,
            durationMs: Date.now() - started,
            kind: "CONFIRMED",
            confirmation: "confirmed",
        });
        return result;
    } catch (cause) {
        const e =
            cause instanceof PosHttpError
                ? cause
                : error(
                      cause?.name === "AbortError"
                          ? "REQUEST_ABORTED"
                          : "NETWORK_ERROR",
                  );
        emit({
            correlationId,
            method,
            status: e.status,
            durationMs: Date.now() - started,
            kind: e.kind,
            confirmation: e.confirmation,
        });
        // A 419 was rejected before business processing. Refresh only a validated SAME identity, once.
        if (e.status === 419 && csrfRetry && refreshSession) {
            clearTimeout(timer);
            const fresh = await refreshSession();
            if (fresh?.csrfToken)
                return posRequest(url, {
                    method,
                    body,
                    headers: { ...headers, "X-CSRF-TOKEN": fresh.csrfToken },
                    signal,
                    timeoutMs,
                    fetcher,
                    online,
                    onEvent,
                    refreshSession,
                    correlationId,
                    csrfRetry: false,
                });
        }
        throw e;
    } finally {
        clearTimeout(timer);
        if (signal && externalAbort)
            signal.removeEventListener("abort", externalAbort);
    }
}
