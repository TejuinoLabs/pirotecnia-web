import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFile} from 'node:fs/promises';
const source=await readFile('resources/js/public-analytics.js','utf8');
for(const consent of ['','declined','accepted']){
 const listeners=new Map(),scripts=[],window={};
 const node={dataset:{measurement:'G-TEST123456',location:'https://example.test/organiza-tu-evento',pageTitle:'Organiza tu evento',consent},querySelectorAll:()=>[]};
 const document={querySelector:()=>node,createElement:()=>({}),head:{append:s=>scripts.push(s)},addEventListener:(name,callback)=>listeners.set(name,callback)};
 vm.runInNewContext(source,{document,window,URL,location:{origin:'https://example.test'}});
 const emit=detail=>listeners.get('psr:organizer-analytics')?.({detail});
 emit({name:'request_submitted',stage:'review',phone:'3125550099',nameOfCustomer:'Persona privada',budget:12000,notes:'Comentarios privados',url:'https://example.test/private?token=private'});
 if(consent==='accepted'){
  assert.equal(scripts.length,1);const calls=window.dataLayer.filter(a=>a[0]==='event'&&a[1]==='request_submitted');assert.equal(calls.length,1);
  const payload=JSON.parse(JSON.stringify(calls[0][2]));assert.deepEqual(payload,{page_location:'https://example.test/organiza-tu-evento',page_referrer:'',page_title:'Organiza tu evento',stage:'review'});
  const length=window.dataLayer.length;emit({name:'unapproved_event',stage:'review'});assert.equal(window.dataLayer.length,length);
  emit({name:'request_error',stage:'unapproved-stage'});assert.equal(window.dataLayer.at(-1)[2].stage,undefined);
 }else{assert.equal(scripts.length,0);assert.equal(window.dataLayer,undefined);}
}
console.log('PASS analytics consent, allowlist and exclusion of customer data; no external scripts executed.');
