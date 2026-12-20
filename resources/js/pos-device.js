import {accessStorageContext} from './access-context.js';
// Shared installation identity; never an authentication credential or customer data.
export function posDeviceId(){
 try{const key='psr.pos.device'+accessStorageContext();let id=localStorage.getItem(key);if(!id){id=crypto.randomUUID();localStorage.setItem(key,id);}if(!/^[0-9a-f-]{36}$/i.test(id))throw Error();return id;}
 catch{const error=Error('No se pudo conservar la identidad de este dispositivo. Habilita el almacenamiento del navegador antes de continuar.');error.status=422;throw error;}
}
