// Invalidate on each keystroke, including the debounce interval. Old responses
// and errors must never replace results for a more recent query.
export function createLiveSearch({ request, apply, error = () => {}, busy = () => {}, delay = 250, setTimer = setTimeout, clearTimer = clearTimeout }) {
    let generation = 0, timer = null, disposed = false;
    const clear = () => { if (timer !== null) clearTimer(timer); timer = null; };
    async function execute(query, token) {
        const current = () => !disposed && token === generation;
        try {
            const result = await request(query);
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
            clear(); const token = ++generation; busy(true);
            return execute(query, token);
        },
        schedule(query) {
            if (disposed) return;
            clear(); const token = ++generation; busy(true);
            timer = setTimer(() => { timer = null; void execute(query, token); }, delay);
        },
        dispose() { disposed = true; ++generation; clear(); busy(false); },
    };
}
