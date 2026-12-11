// Shared installation identity; never an authentication credential or customer data.
export function posDeviceId(){
 try{let id=localStorage.getItem('psr.pos.device');if(!id){id=crypto.randomUUID();localStorage.setItem('psr.pos.device',id);}if(!/^[0-9a-f-]{36}$/i.test(id))throw Error();return id;}
 catch{const error=Error('No se pudo conservar la identidad de este dispositivo. Habilita el almacenamiento del navegador antes de continuar.');error.status=422;throw error;}
}
