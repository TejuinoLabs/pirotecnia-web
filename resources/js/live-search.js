// Invalidate on each keystroke, including the debounce interval. Old responses
// and errors must never replace results for a more recent query.
export function createLiveSearch({ request, apply, error = () => {}, busy = () => {}, delay = 150, setTimer = setTimeout, clearTimer = clearTimeout }) {
    let generation = 0, timer = null, disposed = false, controller = null;
    const clear = () => { if (timer !== null) clearTimer(timer); timer = null; };
    async function execute(query, token) {
        const current = () => !disposed && token === generation;
        try {
            controller = new AbortController();
            const result = await request(query, {signal: controller.signal});
            if (!current()) return false;
            apply(result, query, current);
            return true;
        } catch (e) {
            if (current()) error(e);
            return false;
        } finally {
            if (current()) busy(false);
        }
    }
    return {
        run(query) {
            if (disposed) return Promise.resolve(false);
            clear(); controller?.abort(); const token = ++generation; busy(true);
            return execute(query, token);
        },
        schedule(query) {
            if (disposed) return;
            clear(); controller?.abort(); const token = ++generation; busy(true);
            timer = setTimer(() => { timer = null; void execute(query, token); }, delay);
        },
        dispose() { controller?.abort(); disposed = true; ++generation; clear(); busy(false); },
    };
}
