// Immutable page identity: an old tab cannot submit a draft as the next operator.
export function accessHeaders(doc = globalThis.document) {
    const read = name => doc?.querySelector(`meta[name="${name}"]`)?.content;
    const owner = read('access-user'), context = read('access-context'), revision = read('access-revision');
    return {
        ...(owner ? {'X-Access-User': owner} : {}),
        ...(context ? {'X-Access-Context': context} : {}),
        ...(revision ? {'X-Access-Revision': revision} : {}),
    };
}
export function accessStorageContext(doc = globalThis.document) {
    const value = accessHeaders(doc)['X-Access-Context'];
    return !value || value === 'global' ? '' : ':context:' + value;
}

export function installAccessRefresh() {
    if (!globalThis.document || !globalThis.window) return;
    const headers = accessHeaders(), owner = headers['X-Access-User'];
    if (!owner) return;
    const protectPos = reason => {if(!document.querySelector('.pos'))return false;const e=new CustomEvent('access:recovery-required',{cancelable:true,detail:{reason}});window.dispatchEvent(e);return e.defaultPrevented;};
    let checking = false;
    const refresh = async () => {
        if (checking || document.visibilityState === 'hidden') return;
        checking = true;
        try {
            const response = await fetch('/workspace/access', {headers: {...headers, Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store'});
            if ([401,403].includes(response.status)) { if(!protectPos('session'))window.location.replace('/workspace'); return; }
            if (!response.ok) return;
            const grants = (await response.json()).data;
            if (grants.revision !== headers['X-Access-Revision'] || !grants.contexts.some(c => c.id === headers['X-Access-Context'])) {
                if(!protectPos('permissions'))window.location.replace('/workspace');
            }
        } catch { /* Server still revalidates every protected write. */ }
        finally { checking = false; }
    };
    try { localStorage.setItem('psr.access-user', owner); } catch { /* Context headers remain mandatory for this page's transports. */ }
    window.addEventListener('storage', event => {
        if (event.key === 'psr.access-user' && event.newValue !== owner) {
            if(protectPos('identity'))return;
            document.body.inert = true;
            window.location.replace('/workspace');
        }
    });
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('access:revalidate', refresh);
    window.addEventListener('pageshow', event => { if (event.persisted) void refresh(); });
    window.setInterval(refresh, 60000);
}

export function requestAccessRefresh(status) {
    if ([401,403].includes(status) && globalThis.window) {
        window.dispatchEvent(new Event('access:revalidate'));
    }
}
