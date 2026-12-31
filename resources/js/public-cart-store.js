// Private public-catalog selection; never reads or writes POS or collaborative carts.
const price = value => value === null || /^\d{1,9}(?:\.\d{1,2})?$/.test(String(value));
export function cartEntries(value) {
    return Array.isArray(value) ? value.filter(e => Array.isArray(e) && Number.isInteger(e[0]) && e[0] > 0 && Number.isInteger(e[1]?.quantity) && e[1].quantity > 0 && e[1].quantity <= 999999 && typeof e[1].name === 'string' && price(e[1].price)).slice(0,50) : [];
}
export function createPublicCart({account = null, storage, request, uuid = () => crypto.randomUUID(), onChange = () => {}, onStatus = () => {}, onNotice = () => {}, isBusy = () => false}) {
    const key = 'psr.public.cart.'+(account || 'guest');
    const read = name => {try{return JSON.parse(storage.getItem(name)||'null');}catch{return null;}};
    const cached = read(key), legacy = cached === null ? read(account ? 'psr.public.cart.'+account : 'psr.public.cart') : null;
    const importId = cached?.import_id || uuid();
    const cart = new Map(cartEntries(cached?.items || cached || legacy));
    const metadata = new Map(cart);
    let pending = account && Array.isArray(cached?.pending) ? cached.pending.filter(p=>p && typeof p.operation_id==='string' && ['adjust','set','merge','consume'].includes(p.action)) : [];
    let running = false, initialized = false, stopped = false, revision = -1, blocked = false, localAvailable = true;
    const status = text => onStatus(text);
    const local = () => {try{storage.setItem(key,JSON.stringify({items:[...cart],pending,...(!account?{import_id:importId}:{})}));localAvailable=true;return true;}catch{localAvailable=false;onNotice(account?'No se pudo guardar en este navegador. Mantén la página abierta hasta confirmar el guardado en tu cuenta.':'No se pudo guardar en este navegador. Mantén la página abierta para conservar tu selección.');return false;}};
    const guestStatus=()=>localAvailable?'Carrito guardado automáticamente en este navegador.':'Guardado no disponible en este navegador. Mantén la página abierta.';
    function project(operation) {
        const lines = operation.action==='merge'||operation.action==='consume' ? operation.items.map(i=>({...i,delta:(operation.action==='consume'?-1:1)*i.quantity})) : [operation];
        for (const item of lines) {
            const id = item.presentation_id, previous = cart.get(id);
            const quantity = operation.action === 'set' ? item.quantity : Math.max(0, (previous?.quantity || 0) + item.delta);
            if (quantity > 0) {
                cart.set(id, {
                    ...(previous || metadata.get(id) || {name: 'Producto seleccionado', price: null}),
                    name: metadata.get(id)?.name ?? previous?.name ?? 'Producto seleccionado',
                    quantity: Math.min(999999, quantity),
                });
            } else cart.delete(id);
        }
    }
    function applyRemote(data) {
        if(Number(data.owner_id)!==Number(account)){blocked=true;throw Error('La sesión cambió. Recarga el catálogo para proteger tu carrito.');}
        if(data.revision<revision)return;
        revision=data.revision;cart.clear();
        for(const i of data.items){const line={name:i.name+' · '+i.presentation_label,price:i.unit_price,quantity:Number(i.quantity)};cart.set(Number(i.presentation_id),line);metadata.set(Number(i.presentation_id),line);}
        for(const operation of pending)project(operation);
        local();onChange();
        if(data.removed?.length)onNotice('Se retiraron artículos que ya no admiten solicitudes desde el sitio.');
    }
    async function sync() {
        if(!account||running||stopped||blocked||isBusy())return;
        running=true;
        try{
            if(!initialized||!pending.length){applyRemote(await request('GET'));initialized=true;}
            while(pending.length&&!stopped&&!isBusy()){
                status('Guardando en tu cuenta…');const operation=pending[0];
                try{const data=await request('POST',operation);pending.shift();applyRemote(data);}
                catch(error){if([409,422].includes(error.status)){pending.shift();initialized=false;local();applyRemote(await request('GET'));initialized=true;onNotice(error.message);continue;}throw error;}
            }
            status(pending.length?'Guardado pendiente en tu cuenta.':'Carrito guardado automáticamente en tu cuenta.');
        }catch(error){if([401,403,419].includes(error.status))blocked=true;status(blocked?'La sesión cambió o venció. Recarga para sincronizar tu carrito.':(localAvailable?'Guardado en este navegador; sincronización pendiente. Se reintentará al recuperar la conexión.':'Sin guardado confirmado. Mantén la página abierta y recupera la conexión.'));}
        finally{running=false;}
    }
    function enqueue(operation) {
        if(stopped||blocked)return false;
        if(account)pending.push({operation_id:uuid(),...operation});
        project(operation);local();onChange();status(account?'Guardando en tu cuenta…':guestStatus());void sync();return true;
    }
    // Keep an interrupted import in the account's durable outbox before removing the guest copy.
    if(account){
        const guest=read('psr.public.cart.guest');const imported=cartEntries(guest?.items||guest);
        const old=Array.isArray(cached)?cartEntries(cached):Array.isArray(legacy)?cartEntries(legacy):[];
        if(imported.length||old.length){const merged=new Map();for(const [id,line]of [...old,...imported]){metadata.set(id,line);merged.set(id,Math.min(999999,(merged.get(id)||0)+line.quantity));}
            const operation={operation_id:guest?.import_id||uuid(),action:'merge',items:[...merged].slice(0,50).map(([presentation_id,quantity])=>({presentation_id,quantity}))};const duplicate=pending.some(p=>p.operation_id===operation.operation_id);if(!duplicate)pending.push(operation);
            // Legacy account lines are already displayed; a remote read will project the import once.
            if(!old.length&&!duplicate)project(operation);
            if(local()){try{storage.removeItem('psr.public.cart.guest');}catch{}}
        }
    }
    local();
    return {
        cart, sync,
        updateNames(entries) {
            let changed = false;
            for (const {presentation_id: id, name} of entries) {
                const previous = cart.get(id);
                if (!previous || typeof name !== 'string' || previous.name === name) continue;
                const line = {...previous, name};
                cart.set(id, line);
                metadata.set(id, line);
                changed = true;
            }
            if (changed) { local(); onChange(); }
        },
        start(){status(account?'Recuperando el carrito de tu cuenta…':guestStatus());return sync();},
        adjust(id,delta,line){if(line)metadata.set(id,line);if(!cart.has(id)&&delta>0&&cart.size>=50){onNotice('El carrito admite hasta 50 presentaciones.');return false;}return enqueue({action:'adjust',presentation_id:id,delta});},
        set(id,quantity){return enqueue({action:'set',presentation_id:id,quantity,expected_quantity:cart.get(id)?.quantity||0});},
        consume(items){return enqueue({action:'consume',items});},
        prune(allowed){let removed=false;for(const id of cart.keys())if(!allowed.has(id)){cart.delete(id);removed=true;}if(removed){local();onChange();onNotice('Se retiraron artículos que ya no admiten solicitudes desde el sitio.');}},
        destroy(){stopped=true;},
    };
}
