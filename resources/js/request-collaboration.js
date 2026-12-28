/** Independent request workspace. Never reads or writes POS/local private cart storage. */
export function collaborationState({endpoint, events, staff = false, verified = false, linkAccess = false}) {
    return {
        endpoint, events, staff, state: null, remote: null, connected: false, saving: false, errorStatus: null, error: '', notice: '',
        questionOpen:false, emailVerified:verified, codeSending:false, codeVerifying:false, verificationError:'',verificationNotice:'', unlocked: staff||verified||linkAccess, challengeId: '', verificationCode: '', message: '', items: [], editing: false, pendingOperation: null,
        trackingTab: 'request', showAllActivity: false, deliveryContext: null, deliveryHistoryLoading:false, requestChanges:false,
        displayDate(value) {
            if (!value || Number.isNaN(new Date(value).getTime())) return 'Sin fecha';
            return new Intl.DateTimeFormat('es-MX', {dateStyle:'medium', timeStyle:'short', timeZone:this.state?.timezone || 'America/Mexico_City'}).format(new Date(value));
        },
        activityRows() { return (this.state?.history || []).slice(0, this.showAllActivity ? undefined : 10); },
        messageRows() { return (this.state?.history || []).filter(row => ['comment','information','propose','request_changes'].includes(row.action) && row.message); },
        async copyReference() { try { await navigator.clipboard.writeText(this.state?.reference || ''); this.notice='Folio copiado.'; } catch { this.notice='Puedes seleccionar y copiar el folio que aparece en el encabezado.'; } },
        openDeliveryQuestion(shipment = null) {
            this.requestChanges=false;
            this.deliveryContext = shipment ? {uuid:shipment.uuid, number:shipment.number, mode:shipment.mode} : null;
            this.trackingTab='conversation';this.questionOpen=true;
            this.$nextTick?.(()=>this.$refs.question?.focus());
        },
        source: null, lastEventAt: 0, timer: null, generation: 0, stopped: false, productQuery: '', productRows: [], searching: false, searchGeneration: 0,
        async init() { if (this.unlocked) await this.unlock(); this.$watch?.('message',()=>this.$dispatch?.('collaboration-dirty',Boolean(this.message||this.pendingOperation||this.editing))); this.guard = event => {if (this.editing || this.message || this.pendingOperation) {event.preventDefault();event.returnValue='';}};window.addEventListener('beforeunload',this.guard); },
        syncStaffRequest(id) {
            if(!this.staff)return;
            const endpoint='/inventory/operations/cashier/public-requests/'+id+'/collaboration';
            if(this.endpoint===endpoint)return;
            this.source?.close();clearTimeout(this.timer);++this.generation;
            this.endpoint=endpoint;this.events=endpoint+'/events';this.state=null;this.remote=null;this.pendingOperation=null;this.message='';this.deliveryContext=null;
            this.unlock();
        },
        async api(path, method = 'GET', data) {
            const response = await fetch(path,{method,credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || ''},body:data?JSON.stringify(data):undefined});
            const json = await response.json();
            if (!response.ok) {const error = new Error(response.status===409?'Hay cambios más recientes. Tu captura se conserva; compara ambas versiones.':response.status===403?(this.staff?'No tienes permiso para continuar con esta solicitud.':'No pudimos abrir este enlace privado. Vuelve al seguimiento o contacta al equipo.'):Object.values(json.errors||{}).flat().join(' ')||json.message||'No se pudo sincronizar. Conservamos tu captura.');error.status=response.status;throw error;}
            return json.data;
        },
        async sendCode() {if(this.codeSending)return;this.codeSending=true;this.verificationError='';try{const result=await this.api(this.endpoint.replace(/\/collaboration$/,'/challenge'),'POST',{});this.challengeId=result.challenge_id;this.verificationNotice=result.message;}catch(e){this.verificationError=e.message;}finally{this.codeSending=false;}},
        async verify() {if(this.codeVerifying)return;this.codeVerifying=true;this.verificationError='';try{await this.api(this.endpoint.replace(/\/collaboration$/,'/verify'),'POST',{challenge_id:this.challengeId,code:this.verificationCode});this.verificationCode='';this.emailVerified=true;this.challengeId='';this.verificationNotice='';if(!this.unlocked)await this.unlock();}catch(e){this.verificationError=e.message;}finally{this.codeVerifying=false;}},
        async copyTrackingLink(){try{await navigator.clipboard.writeText(new URL(this.endpoint.replace(/\/collaboration$/,''), window.location.origin).href);this.notice='Enlace privado copiado.';}catch{this.notice='Puedes copiar el enlace desde la barra de direcciones del navegador.';}},
        async unlock() {this.unlocked=true;await this.refresh();if(this.connected)this.subscribe();},
        async refresh() {
            const generation=++this.generation;
            try {const incoming=await this.api(this.endpoint);if(this.stopped||generation!==this.generation)return;
                this.connected=true;
                if(this.state&&incoming.revision<this.state.revision)return;this.$dispatch?.('request-updated',incoming);
                if(this.state && incoming.revision!==this.state.revision && (this.editing||this.message||this.pendingOperation)){this.remote=incoming;this.notice='Hay una actualización del otro participante. Tu captura permanece intacta.';}
                else{this.state=incoming;if(!this.editing)this.items=incoming.draft.items.map(item=>({...item}));}
            }catch(e){if(this.stopped||generation!==this.generation)return;this.connected=false;this.error=e.message;if(e.status===403){this.unlocked=false;this.source?.close();}}
        },
        subscribe() {
            this.source?.close();clearTimeout(this.timer);
            if(this.stopped||!this.unlocked)return;
            if(typeof EventSource==='undefined'){this.poll();return;}
            this.source=new EventSource(this.events,{withCredentials:true});
            this.source.addEventListener('revision',()=>void this.refresh());
            this.source.onopen=()=>{this.connected=true;this.lastEventAt=Date.now();};
            this.source.onerror=()=>{if(this.source?.readyState===2||Date.now()-this.lastEventAt>10000){this.connected=false;this.source?.close();this.poll();}};
        },
        poll() {clearTimeout(this.timer);if(!this.stopped&&this.unlocked)this.timer=setTimeout(async()=>{await this.refresh();if(this.connected&&typeof EventSource!=='undefined')this.subscribe();else this.poll();},4000);},
        beginEdit() {this.items=this.state.draft.items.map(item=>({...item}));this.editing=true;this.error='';},
        useRemote(keepCapture) {if(!this.remote)return;if(!keepCapture){this.items=this.remote.draft.items.map(item=>({...item}));this.message='';this.editing=false;}this.state=this.remote;this.remote=null;this.pendingOperation=null;this.error='';},
        async save(action) {
            const effectiveAction=this.pendingOperation?.action||action;
            const canComment=effectiveAction==='comment' && (this.state?.actions?.can_comment ?? !this.state?.read_only);
            if(this.saving||!this.state||(this.state.read_only&&!canComment)||this.remote)return;
            if(!this.pendingOperation){this.pendingOperation={revision:this.state.revision,operation_id:crypto.randomUUID(),action,message:this.message||undefined,...(action==='comment'&&this.deliveryContext?{shipment_uuid:this.deliveryContext.uuid}:{}),...(action==='accept'?{proposal_revision:this.state.proposal_revision}:{}),...(action==='propose'?{items:this.items.map(i=>({presentation_id:i.presentation_id,quantity:Number(i.quantity)}))}:{})};}
            this.saving=true;this.error='';
            try{const incoming=await this.api(this.endpoint,'POST',this.pendingOperation);++this.generation;this.pendingOperation=null;this.state=this.remote&&this.remote.revision>incoming.revision?this.remote:incoming;this.items=this.state.draft.items.map(i=>({...i}));this.message='';this.deliveryContext=null;this.requestChanges=false;this.editing=false;this.remote=null;this.$dispatch?.('request-updated',this.state);this.$dispatch?.('collaboration-dirty',false);this.notice=this.staff?'Cambios guardados. La aceptación no autoriza pagos, inventario ni entrega.':'Tu respuesta se guardó. Nuestro equipo continuará con la revisión.';}
            catch(e){this.errorStatus=e.status||null;this.error=e.message;if(e.status===409)await this.refresh();}
            finally{this.saving=false;}
        },
        discardPending(){if(this.saving||!this.errorStatus||this.errorStatus>=500)return;this.pendingOperation=null;this.notice='Revisa tu captura antes de crear una nueva propuesta.';},
        async searchProducts(){const generation=++this.searchGeneration;this.searching=true;try{const url=this.staff?'/inventory/operations/cashier/public-requests/products?q=':'/catalogo/datos?q=';const result=await this.api(url+encodeURIComponent(this.productQuery));if(generation===this.searchGeneration)this.productRows=(result.products?.data||result.data||[]).filter(p=>p.can_request!==false);}catch(e){this.error=e.message;}finally{if(generation===this.searchGeneration)this.searching=false;}},
        addProduct(product,presentation){const current=this.items.find(i=>i.presentation_id===presentation.id);if(current)current.quantity=Number(current.quantity)+1;else this.items.push({presentation_id:presentation.id,name:product.name,presentation_label:presentation.name,quantity:1,unit_price:presentation.price});},
        async olderHistory(){if(!this.state?.history_before)return;try{const page=await this.api(this.endpoint+'?before_revision='+this.state.history_before);const seen=new Set(this.state.history.map(a=>a.revision));this.state.history.push(...page.history.filter(a=>!seen.has(a.revision)));this.state.history_before=page.history_before;}catch(e){this.error=e.message;}},
        async olderDeliveryHistory(){
            const cursor=this.state?.delivery_tracking?.history_before;
            if(!cursor||this.deliveryHistoryLoading)return;
            const endpoint=this.endpoint;
            this.deliveryHistoryLoading=true;
            try{
                const page=await this.api(endpoint.replace(/\/collaboration$/,'/shipments')+'?before_event_id='+cursor);
                if(this.stopped||this.endpoint!==endpoint)return;
                for(const shipment of this.state.delivery_tracking.shipments){
                    const older=page.shipments.find(row=>row.uuid===shipment.uuid);
                    const seen=new Set(shipment.history.map(row=>row.id));
                    shipment.history.push(...(older?.history||[]).filter(row=>!seen.has(row.id)));
                }
                this.state.delivery_tracking.history_before=page.history_before;
            }catch(error){this.error=error.message;}finally{this.deliveryHistoryLoading=false;}
        },
        async markRead(){try{await this.api(this.endpoint+'/read','POST',{revision:this.state.revision});await this.refresh();}catch(e){this.error=e.message;}},
        originalQuantity(id){return this.state?.original.items.find(i=>i.presentation_id===id)?.quantity??'—';},
        label(action){return {resubmit:'Solicitud actualizada',propose:'Propuesta de cambios',comment:'Comentario',information:'Información solicitada',accept:'Propuesta aceptada',request_changes:'Cambios solicitados',submit:'Solicitud enviada',status:'Estado actualizado'}[action]||'Actualización';},
        destroy(){this.stopped=true;++this.generation;this.source?.close();clearTimeout(this.timer);window.removeEventListener('beforeunload',this.guard);},
    };
}
window.requestCollaboration=collaborationState;
