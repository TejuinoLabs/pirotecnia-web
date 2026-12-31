// Persistence adapter for the existing catalog UI. Never accesses ordinary account/POS carts.
export async function draftCipher(secret) {
    const bytes=value=>Uint8Array.from(atob(value),c=>c.charCodeAt(0));
    const encoded=value=>btoa(String.fromCharCode(...value));
    const key=await crypto.subtle.importKey('raw',bytes(secret),'AES-GCM',false,['encrypt','decrypt']);
    return {
        async seal(value){const iv=crypto.getRandomValues(new Uint8Array(12));const data=await crypto.subtle.encrypt({name:'AES-GCM',iv},key,new TextEncoder().encode(JSON.stringify(value)));return JSON.stringify({iv:encoded(iv),data:encoded(new Uint8Array(data))});},
        async open(value){const data=JSON.parse(value);return JSON.parse(new TextDecoder().decode(await crypto.subtle.decrypt({name:'AES-GCM',iv:bytes(data.iv)},key,bytes(data.data))));},
    };
}
export function createRequestRevisionCart({context,storage,request,onChange=()=>{},onCustomer=()=>{},onStatus=()=>{},onNotice=()=>{},onConflict=()=>{},readCustomer=()=>({})}) {
    let state=context.draft,customer=structuredClone(state.payload.customer),dirty=false,ready=false,locked=false,running=false,stopped=false,sequence=0,pendingSave=null,pendingSubmit=null,remote=null,timer,inFlight=null,pendingSequence=null,writingLocal=0,recoveryFailed=false;
    const cart=new Map(),metadata=new Map();
    const encryption=draftCipher(state.encryption_key);
    let localWrites=Promise.resolve();
    function usePayload(payload){customer=structuredClone(payload.customer);cart.clear();for(const i of payload.items){const line={name:i.name+(i.presentation_label?' · '+i.presentation_label:''),price:i.unit_price??null,quantity:Number(i.quantity)};cart.set(Number(i.presentation_id),line);metadata.set(Number(i.presentation_id),line);}onCustomer(customer);onChange();}
    // Initialization fills the normal cart after its DOM is bound, without touching a private cart key.
    for(const i of state.payload.items){const line={name:i.name+(i.presentation_label?' · '+i.presentation_label:''),price:i.unit_price??null,quantity:Number(i.quantity)};cart.set(Number(i.presentation_id),line);metadata.set(Number(i.presentation_id),line);}
    const capture=()=>({items:[...cart].map(([presentation_id,line])=>({presentation_id,quantity:line.quantity,name:line.name,presentation_label:'',unit_price:line.price})),customer:structuredClone(customer)});
    function persist(){++writingLocal;const value={payload:capture(),draft_token:state.draft_token,version:state.version,base_revision:state.base_revision,dirty,pendingSave,pendingSubmit,sequence,pendingSequence};localWrites=localWrites.catch(()=>{}).then(async()=>{storage.setItem(state.local_key,await(await encryption).seal(value));recoveryFailed=false;}).catch(()=>{recoveryFailed=true;onNotice('No pudimos guardar la copia de recuperación en este navegador. Mantén la página abierta hasta confirmar el guardado.');}).finally(()=>{--writingLocal;});return localWrites;}
    function report(data){if(data.read_only)locked=true;if(data.latest_revision!==state.base_revision){remote=data;onConflict(data);}if(data.removed?.length)onNotice('Hay artículos que ya no admiten solicitudes; revisa tu carrito antes de reenviar.');}
    function changed(){if(locked||!ready||pendingSubmit)return false;dirty=true;++sequence;void persist();clearTimeout(timer);timer=setTimeout(()=>void sync(),350);onChange();onStatus('Guardando tus cambios…');return true;}
    function sync(){
        if(running)return inFlight;
        if(!ready||stopped||locked)return Promise.resolve();
        inFlight=(async()=>{running=true;
        try{
            if(!dirty&&!pendingSave){const latest=await request(context.endpoint,'GET');if(latest.version!==state.version){remote=latest;onConflict(latest);}else report(latest);return;}
            while((dirty||pendingSave)&&!stopped&&!locked){
                if(!pendingSave)pendingSequence=sequence;
                pendingSave??={draft_token:state.draft_token,version:state.version,base_revision:state.base_revision,operation_id:crypto.randomUUID(),payload:{...capture(),items:[...cart].map(([presentation_id,i])=>({presentation_id,quantity:i.quantity}))}};
                await persist();const saved=await request(context.endpoint,'POST',pendingSave);
                state={...saved,base_revision:saved.base_revision};pendingSave=null;dirty=sequence!==pendingSequence;pendingSequence=null;await persist();report(saved);
            }
            onStatus(remote?'Cambios guardados. Revisa la actualización antes de reenviar.':'Borrador guardado. Aún no lo has vuelto a enviar.');
        }catch(error){if(error.status===409){try{remote=await request(context.endpoint,'GET');onConflict(remote);}catch(latest){locked=true;onStatus(latest.message||'El borrador se envió o se descartó en otro dispositivo. Tu captura se conserva.');return;}}if([403,404].includes(error.status))locked=true;onStatus(error.status===403?'Vuelve a abrir el enlace privado de tu solicitud para recuperar el borrador.':'No pudimos sincronizar. Tu captura se conserva; recupera la conexión y reintenta.');}
        finally{running=false;}
        })();return inFlight;
    }
    async function resolve(keep){if(!remote)return;const latest=remote;state=latest;pendingSave=null;remote=null;onConflict(null);if(!keep)usePayload(latest.latest_revision!==latest.base_revision?latest.latest:latest.payload);dirty=true;++sequence;pendingSequence=sequence;pendingSave={draft_token:latest.draft_token,version:latest.version,base_revision:latest.base_revision,rebase_revision:latest.latest_revision,operation_id:crypto.randomUUID(),payload:{...capture(),items:[...cart].map(([presentation_id,i])=>({presentation_id,quantity:i.quantity}))}};await persist();await sync();}
    return {
        cart,sync,resolve,
        async start(){
            try{const cached=storage.getItem(state.local_key);if(cached){const saved=await(await encryption).open(cached);state={...state,draft_token:saved.draft_token??state.draft_token,version:saved.version,base_revision:saved.base_revision};sequence=saved.sequence??0;pendingSequence=saved.pendingSequence??0;dirty=saved.dirty;pendingSave=saved.pendingSave;pendingSubmit=saved.pendingSubmit;usePayload(saved.payload);}else usePayload(state.payload);ready=true;report(context.draft);if(pendingSubmit)onStatus('Hay un envío sin confirmar. Pulsa Volver a enviar solicitud para comprobarlo sin duplicarlo.');else{await sync();if(!remote&&!dirty&&!pendingSave)onStatus('Borrador guardado. Aún no lo has vuelto a enviar.');}}catch{ready=true;locked=true;onStatus('No pudimos recuperar el borrador. Vuelve al seguimiento con el enlace privado para continuar.');}
        },
        adjust(id,delta,line){if(!ready||locked||pendingSubmit)return false;const old=cart.get(id);if(!old&&delta>0&&cart.size>=50){onNotice('El carrito admite hasta 50 presentaciones.');return false;}const quantity=Math.max(0,(old?.quantity||0)+delta);if(quantity>999999)return false;if(quantity)cart.set(id,{...(old||line||metadata.get(id)),name:line?.name??old?.name??metadata.get(id)?.name,quantity});else cart.delete(id);return changed();},
        set(id,quantity){if(!ready||locked||pendingSubmit)return false;const old=cart.get(id);if(quantity&&old)cart.set(id,{...old,quantity});else cart.delete(id);return changed();},
        prune(allowed){let removed=false;for(const id of cart.keys())if(!allowed.has(id)){cart.delete(id);removed=true;}if(removed&&ready){changed();onNotice('Revisa los artículos que ya no admiten solicitudes.');}},
        customerChanged(){if(!ready||locked||pendingSubmit)return;const updated=readCustomer();if(updated.address!==customer.address){delete customer.latitude;delete customer.longitude;}customer={...customer,...updated};changed();},
        async submit(){
            if(!ready||locked)throw Error('Recupera el acceso a tu borrador antes de reenviar.');
            if(!pendingSubmit){this.customerChanged();clearTimeout(timer);await sync();if(running||dirty||pendingSave)throw Error('Espera a confirmar el guardado del borrador y vuelve a intentarlo.');if(remote)throw Error('El equipo o tu otro dispositivo guardó cambios. Revísalos antes de volver a enviar.');pendingSubmit={draft_token:state.draft_token,revision:state.base_revision,draft_version:state.version,operation_id:crypto.randomUUID(),action:'resubmit',selection:{...customer,items:[...cart].map(([presentation_id,i])=>({presentation_id,quantity:i.quantity}))}};await persist();}
            try{const result=await request(context.submit,'POST',pendingSubmit);await localWrites;storage.removeItem(state.local_key);stopped=true;return result;}catch(error){if(error.status===409){pendingSubmit=null;await persist();try{remote=await request(context.endpoint,'GET');onConflict(remote);}catch(latest){locked=true;onStatus(latest.message);}}else if(error.status===422){pendingSubmit=null;await persist();}throw error;}
        },
        async cancel(){clearTimeout(timer);if(pendingSubmit)throw Error('Confirma primero el envío pendiente antes de descartar.');if(running)await inFlight;await request(context.endpoint,'DELETE',{draft_token:state.draft_token,version:state.version});await localWrites;storage.removeItem(state.local_key);stopped=true;},
        checkpoint(){return localWrites;},
        hasPendingWrites(){return writingLocal>0||(recoveryFailed&&dirty);},
        submissionPending(){return !!pendingSubmit;},
        destroy(){stopped=true;clearTimeout(timer);},
    };
}
