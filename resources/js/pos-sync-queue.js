/** Serial retry lanes per account. Only explicitly safe, idempotent saves may be scheduled. */
export class PosSyncQueue {
    constructor({
        changed = () => {},
        now = Date.now,
        random = Math.random,
        setTimer = (fn, ms) => setTimeout(fn, ms),
        clearTimer = (timer) => clearTimeout(timer),
        maxAttempts = 5,
    } = {}) {
        Object.assign(this, {
            changed,
            now,
            random,
            setTimer,
            clearTimer,
            maxAttempts,
        });
        this.operations = new Map();
        this.running = new Set();
        this.timer = null;
        this.disposed = false;
    }
    schedule(id, account, type, payload, run, error) {
        if (!["draft", "price"].includes(type))
            throw Error("Automatic financial retries are forbidden.");
        if (
            ![
                "NETWORK_ERROR",
                "TIMEOUT",
                "SERVICE_UNAVAILABLE",
                "SERVER_ERROR",
                "UNKNOWN_CONFIRMATION",
                "INVALID_RESPONSE",
                "RATE_LIMITED",
            ].includes(error.kind)
        ) {
            const old = this.operations.get(id);
            if (old) {
                old.state =
                    error.status === 409
                        ? "CONFLICT"
                        : error.confirmation === "rejected"
                          ? "REJECTED"
                          : "UNKNOWN_RESULT";
                old.lastError = error.kind || "UNKNOWN_CONFIRMATION";
                this.changed();
            }
            return;
        }
        const old = this.operations.get(id),
            attempts = old?.attempts || 0;
        const operation = {
            id,
            account,
            type,
            payload: old?.payload || JSON.parse(JSON.stringify(payload)),
            createdAt: old?.createdAt || this.now(),
            attempts,
            expectedVersion: payload.revision ?? null,
            state:
                attempts >= this.maxAttempts
                    ? "UNKNOWN_RESULT"
                    : "RETRY_PENDING",
            lastError: error.kind,
            idempotencyKey: payload.request_id,
            nextAt:
                this.now() +
                Math.max(
                    error.retryAfterMs || 0,
                    Math.min(30000, 1000 * 2 ** attempts) *
                        (0.75 + this.random() * 0.5),
                ),
            run,
        };
        this.operations.set(id, operation);
        this.changed();
        this.arm();
    }
    complete(id) {
        this.operations.delete(id);
        this.changed();
        this.arm();
    }
    snapshot() {
        return [...this.operations.values()].map(({ run, ...op }) => op);
    }
    heads() {
        const accounts = new Map();
        for (const op of this.operations.values()) {
            if (
                ["RETRY_PENDING", "SYNCING"].includes(op.state) &&
                !accounts.has(op.account)
            )
                accounts.set(op.account, op);
        }
        return [...accounts.values()];
    }
    arm() {
        this.clearTimer(this.timer);
        if (this.disposed) return;
        const next = this.heads()
            .filter(
                (o) =>
                    o.state === "RETRY_PENDING" && !this.running.has(o.account),
            )
            .sort((a, b) => a.nextAt - b.nextAt)[0];
        if (next)
            this.timer = this.setTimer(
                () => this.drain(),
                Math.max(0, next.nextAt - this.now()),
            );
    }
    async drain() {
        if (this.disposed) return;
        const candidates = this.heads()
            .filter(
                (o) => o.state === "RETRY_PENDING" && o.nextAt <= this.now(),
            )
            .sort((a, b) => a.createdAt - b.createdAt);
        await Promise.all(
            candidates.map(async (op) => {
                if (this.running.has(op.account) || !this.operations.has(op.id))
                    return;
                this.running.add(op.account);
                op.attempts++;
                op.state = "SYNCING";
                this.changed();
                try {
                    await op.run();
                    if (
                        this.operations.get(op.id) === op &&
                        op.state === "SYNCING"
                    )
                        this.complete(op.id);
                } catch (e) {
                    this.schedule(
                        op.id,
                        op.account,
                        op.type,
                        op.payload,
                        op.run,
                        e,
                    );
                } finally {
                    this.running.delete(op.account);
                    this.changed();
                }
            }),
        );
        this.arm();
    }
    wake() {
        for (const op of this.operations.values())
            if (op.state === "RETRY_PENDING") op.nextAt = this.now();
        this.arm();
    }
    close() {
        this.disposed = true;
        this.clearTimer(this.timer);
    }
}
