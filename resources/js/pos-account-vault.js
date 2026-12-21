// Commercial data is encrypted at rest. The authenticated server releases only this user's device key.
export async function accountVault(user, device, encodedKey) {
    if (!globalThis.crypto?.subtle || !globalThis.indexedDB)
        throw Error(
            "Este navegador necesita almacenamiento seguro para recuperar cuentas sin conexión.",
        );
    const key = await crypto.subtle.importKey(
        "raw",
        Uint8Array.from(atob(encodedKey), (c) => c.charCodeAt(0)),
        "AES-GCM",
        false,
        ["encrypt", "decrypt"],
    );
    const db = await new Promise((resolve, reject) => {
        const r = indexedDB.open("psr-pos-accounts", 1);let expired=false;
        const timer=setTimeout(()=>{expired=true;reject(Error('El almacenamiento local no respondió. Conserva esta pantalla.'));},5000);
        r.onupgradeneeded = () => r.result.createObjectStore("accounts");
        r.onsuccess = () => {clearTimeout(timer);if(expired){r.result.close();return;}resolve(r.result);};
        r.onerror = () => {clearTimeout(timer);reject(r.error);};
        r.onblocked = () => {clearTimeout(timer);expired=true;reject(Error('Otra pestaña bloquea el almacenamiento local. Conserva esta pantalla y revisa las otras pestañas.'));};
    });
    const prefix = user + ":" + device + ":";
    const transaction = (mode, fn) =>
        new Promise((resolve, reject) => {
            const tx = db.transaction("accounts", mode),
                store = tx.objectStore("accounts");
            let result;
            const timer=setTimeout(()=>{try{tx.abort();}catch{}reject(Error('No se confirmó el respaldo local a tiempo.'));},5000);
            fn(store, (v) => (result = v));
            tx.oncomplete = () => {clearTimeout(timer);resolve(result);};
            tx.onerror = () => {clearTimeout(timer);reject(tx.error);};
            tx.onabort = () => {clearTimeout(timer);reject(tx.error);};
        });
    return {
        async put(uuid, value) {
            const iv = crypto.getRandomValues(new Uint8Array(12)),
                data = new TextEncoder().encode(JSON.stringify(value));
            const encrypted = await crypto.subtle.encrypt(
                {
                    name: "AES-GCM",
                    iv,
                    additionalData: new TextEncoder().encode(prefix + uuid),
                },
                key,
                data,
            );
            await transaction("readwrite", (store) =>
                store.put({ iv, encrypted }, prefix + uuid),
            );
        },
        async get(uuid) {
            const record = await transaction("readonly", (store, done) => {
                const r = store.get(prefix + uuid);
                r.onsuccess = () => done(r.result);
            });
            if (!record) return null;
            const bytes = await crypto.subtle.decrypt(
                {
                    name: "AES-GCM",
                    iv: record.iv,
                    additionalData: new TextEncoder().encode(prefix + uuid),
                },
                key,
                record.encrypted,
            );
            return JSON.parse(new TextDecoder().decode(bytes));
        },
        async keys() {
            return transaction("readonly", (store, done) => {
                const r = store.getAllKeys();
                r.onsuccess = () =>
                    done(
                        r.result
                            .filter((k) => k.startsWith(prefix))
                            .map((k) => k.slice(prefix.length)),
                    );
            });
        },
        close() {
            db.close();
        },
    };
}
