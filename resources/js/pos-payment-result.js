const surface = document.querySelector('[data-pos-payment-result]');
if (surface) {
    let timer, loading = false, failures = 0, stopped = false;
    const poll = async () => {
        if (loading || stopped) return;
        clearTimeout(timer); loading = true;
        let done = false;
        try {
            const response = await fetch(surface.dataset.stateUrl, { headers: { Accept: 'application/json' }, credentials: 'omit', cache: 'no-store' });
            if (!response.ok) throw Error('No se pudo verificar el estado. Conserva este enlace y vuelve a consultar.');
            const { data } = await response.json();
            surface.querySelector('[data-payment-status]').textContent = data.label;
            surface.querySelector('[data-payment-error]').textContent = '';
            const receipt = surface.querySelector('[data-payment-receipt]');
            receipt.hidden = !data.receipt_url;
            if (data.receipt_url) receipt.href = data.receipt_url;
            done = !!data.applied_at || ['cancelled', 'expired', 'refunded', 'charged_back'].includes(data.status);
            failures = 0;
        } catch (error) { failures++; surface.querySelector('[data-payment-error]').textContent = error.message; }
        finally { loading = false; if (!done && !stopped) timer = setTimeout(poll, document.hidden ? 30000 : Math.min(60000, 5000 * (failures + 1))); }
    };
    surface.querySelector('[data-payment-refresh]').addEventListener('click', poll);
    window.addEventListener('pagehide', () => { stopped = true; clearTimeout(timer); });
    window.addEventListener('pageshow', () => { stopped = false; void poll(); });
    void poll();
}
