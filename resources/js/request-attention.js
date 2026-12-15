const base='/inventory/operations/cashier/request-attention';
window.requestAttention=user=>({
    data:null,error:'',sound:false,push:false,audio:null,timer:null,stopped:false,initialized:false,storageKey:'psr.request-attention.'+user,
    async init(){try{this.sound=localStorage.getItem(this.storageKey+'.sound')==='true';}catch{}await this.refresh();},
    async refresh(){if(this.stopped)return;try{const r=await fetch(base,{headers:{Accept:'application/json'},credentials:'same-origin'});if(!r.ok){if(r.status===403){this.data=null;this.stopped=true;}throw Error('No se pudieron actualizar los avisos.');}const result=(await r.json()).data;this.data=result;this.error='';window.__psrRequestAttention={data:result,at:Date.now()};window.dispatchEvent(new CustomEvent('psr:request-attention',{detail:result}));await this.announce(result.notifications);}catch(e){this.error=e.message;}finally{if(!this.stopped)this.timer=setTimeout(()=>void this.refresh(),5000);}},
    async announce(notifications){
        if(document.visibilityState==='hidden')return;
        if(!navigator.locks){this.initialized=true;return;}
        await navigator.locks.request(this.storageKey,async()=>{
            let seen;try{seen=JSON.parse(localStorage.getItem(this.storageKey+'.seen')||'[]');}catch{return;}
            const unseen=notifications.filter(n=>!seen.includes(n.id)&&!n.read_at);const fresh=this.initialized?unseen:[];
            try{localStorage.setItem(this.storageKey+'.seen',JSON.stringify([...new Set([...notifications.map(n=>n.id),...seen])].slice(0,150)));}catch{return;}
            this.initialized=true;
            if(!fresh.length||document.visibilityState==='hidden'||document.querySelector('dialog[open]'))return;
            if(this.sound&&this.audio?.state==='running'){try{const o=this.audio.createOscillator(),gain=this.audio.createGain();gain.gain.value=.05;o.frequency.value=880;o.connect(gain);gain.connect(this.audio.destination);o.start();o.stop(this.audio.currentTime+.15);o.onended=()=>{o.disconnect();gain.disconnect();};}catch{}}
            if(this.push&&globalThis.Notification?.permission==='granted'){try{new Notification('Solicitud pendiente: '+fresh[0].reference,{body:fresh[0].title,tag:fresh[0].id});}catch{}}
        });
    },
    enableSound(){try{localStorage.setItem(this.storageKey+'.sound',String(this.sound));const Audio=window.AudioContext||window.webkitAudioContext;if(this.sound&&Audio){this.audio??=new Audio();void this.audio.resume();}if(!navigator.locks&&this.sound)this.error='Este navegador muestra avisos visuales; el sonido entre pestañas no está disponible.';}catch{this.error='No se pudo activar el sonido. Los avisos visuales siguen disponibles.';}},
    async enablePush(){if(!globalThis.Notification){this.error='Este navegador no admite avisos del sistema. Usa el centro de solicitudes.';return;}try{this.push=(await Notification.requestPermission())==='granted';if(!this.push)this.error='No se concedió permiso. Los avisos visuales siguen disponibles.';}catch{this.error='No se pudo solicitar permiso de notificaciones.';}},
    async read(notification){try{const r=await fetch(base+'/'+encodeURIComponent(notification.id)+'/read',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}});if(!r.ok)throw Error();notification.read_at=new Date().toISOString();await this.refreshOnce();}catch{this.error='No se pudo marcar el aviso como leído.';}},
    async refreshOnce(){clearTimeout(this.timer);await this.refresh();},
    waiting(){if(!this.data?.oldest_at)return 'Sin espera pendiente';const minutes=Math.max(0,Math.floor((Date.now()-new Date(this.data.oldest_at).getTime())/60000));return 'Mayor espera: '+minutes+' min';},
    destroy(){this.stopped=true;clearTimeout(this.timer);void this.audio?.close();},
});
