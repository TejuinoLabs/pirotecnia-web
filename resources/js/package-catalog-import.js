import '../css/package-configurator.css';
import {accessHeaders,accessStorageContext} from './access-context.js';
const el=(tag,text,cls='')=>{const n=document.createElement(tag);if(text!=null)n.textContent=text;if(cls)n.className=cls;return n;};
const mounted=new WeakSet();
function mount(root){
 if(mounted.has(root))return;mounted.add(root);
 const status=root.querySelector('[data-catalog-status]'),content=root.querySelector('[data-catalog-content]'),upload=root.querySelector('[data-catalog-upload]'),fileForm=root.querySelector('[data-catalog-file-form]');
 const key=`psr:package-catalog:${root.dataset.userId}${accessStorageContext()}`,base=root.dataset.api;
 let state=null,busy=false,saved={};try{saved=JSON.parse(localStorage.getItem(key)||'{}');}catch{}
 const persist=()=>{try{localStorage.setItem(key,JSON.stringify(saved));}catch{status.textContent='No se pudo conservar el avance local. Mantén abierta esta pantalla hasta confirmar.';}};
 async function api(path='',payload,asFile=false){const r=await fetch(base+path,{method:payload?'POST':'GET',credentials:'same-origin',cache:'no-store',headers:{...accessHeaders(),Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content||'',...(!asFile?{'Content-Type':'application/json'}:{})},body:payload?(asFile?payload:JSON.stringify(payload)):undefined});const data=await r.json().catch(()=>({}));if(!r.ok)throw Object.assign(Error(Object.values(data.errors||{}).flat().join(' ')||data.message||'No se confirmó la operación. Conservamos el avance para recuperar el mismo guardado.'),{status:r.status});return data.data;}
 function button(label,fn,parent=content){const b=el('button',label,'pkg-button');b.type='button';b.disabled=busy;b.addEventListener('click',()=>void fn());parent.append(b);return b;}
 function link(text,url,parent){const a=el('a',text,'pkg-button');a.href=url;parent.append(a);return a;}
 function label(text,input,parent){const l=el('label',text);l.append(input);parent.append(l);return l;}
 function absorb(next){state=next;saved.id=next.id;saved.uploadId=null;if(next.status!=='review')saved.pendingConfirm=null;if(next.status==='completed')saved.pendingLanding=null;persist();const url=new URL(location.href);url.searchParams.set('import',next.id);history.replaceState(null,'',url);render();}
 async function perform(path,payload,kind){if(busy)return;busy=true;saved[kind]=payload;persist();render();status.textContent='Guardando. Conservamos el envío para recuperar el mismo resultado si la conexión falla…';try{absorb(await api('/'+state.id+path,payload));saved[kind]=null;persist();status.textContent=path==='/confirm'?'Importación terminada. Elige ahora si deseas agregarlos a la landing.':'Decisión de publicación guardada.';}catch(e){if([400,403,404,409,422].includes(e.status)){saved[kind]=null;persist();}status.textContent=e.message;}finally{busy=false;render();if(path==='/confirm'&&state?.status==='imported')requestAnimationFrame(()=>{const question=content.querySelector('[data-landing-question]');question?.scrollIntoView({block:'start'});question?.focus({preventScroll:true});});}}
 function render(){
  content.replaceChildren();upload.hidden=!!state;
  if(!state)return;
  content.setAttribute('aria-busy',String(busy));content.append(el('h2',state.filename));
  for(const warning of state.warnings)content.append(el('p',warning,'pkg-warning'));
  if(state.status==='review')review();else result();
 }
 function review(){
  content.append(el('p',`${state.items.length} servicios detectados. Los nombres nuevos se agregan automáticamente al confirmar. Un nombre repetido requiere tu decisión.`));
  if(state.has_cover){const box=el('details');box.append(el('summary','Ver identidad gráfica extraída del PDF'));const img=el('img');img.src=state.cover_url;img.alt='Identidad gráfica del catálogo';img.width=220;box.append(img,el('p','Se usará como portada compartida si no existe otra imagen. Puedes reemplazarla en el editor.'));content.append(box);}
  if(state.terms){const terms=el('details');terms.append(el('summary','Condiciones comerciales del PDF'),el('p',state.terms));content.append(terms);}
  if(state.event_types?.length)content.append(el('p','Tipos de evento que se asociarán al publicar: '+state.event_types.map(t=>t.name).join(', ')));
  saved.decisions??={};
  for(const item of state.items){
   const card=el('article',null,'pkg-card'),fields=el('div',null,'pkg-fields');card.dataset.importItem=String(item.index);content.append(card);card.append(el('h3',item.name),el('p',`${item.content.commercial.price} MXN${item.content.commercial.price_mode==='from'?' · Desde':''}${item.content.commercial.duration?' · '+item.content.commercial.duration:''}`),el('p',item.content.commercial.summary));
   const detail=el('details');detail.append(el('summary','Descripción, variantes y enlaces'),el('p',item.content.commercial.description));for(const o of item.content.options)detail.append(el('p',o.name+' · diferencia '+o.price_delta+' MXN'));for(const url of item.video_urls){const a=link('Ver enlace del catálogo ↗',url,detail);a.target='_blank';a.rel='noopener noreferrer';}card.append(detail,fields);
   const d=saved.decisions[item.index]??{index:item.index,action:item.duplicates.length?'':'create',name:item.name};saved.decisions[item.index]=d;
   const action=el('select');action.setAttribute('aria-label','Decisión para '+item.name);
   const choices=item.duplicates.length?[['','Elige qué hacer con el nombre repetido'],['update','Actualizar un paquete existente'],['rename','Agregar con otro nombre'],['skip','Omitir este servicio']]:[['create','Agregar paquete'],['rename','Agregar con otro nombre'],['skip','Omitir este servicio']];
   for(const [v,text]of choices){const o=el('option',text);o.value=v;action.append(o);}action.value=d.action;action.disabled=busy||!!saved.pendingConfirm;label(item.duplicates.length?'Nombre repetido: decide cómo importarlo':'Acción',action,fields);
   const name=el('input');name.value=d.name;name.maxLength=255;name.disabled=busy||!!saved.pendingConfirm||d.action==='skip'||d.action==='update';label('Nombre del paquete',name,fields);
   name.addEventListener('input',()=>{d.name=name.value;persist();});
   action.addEventListener('change',()=>{d.action=action.value;if(d.action==='update'){const candidates=item.duplicates.filter(p=>p.can_update);const target=candidates.length===1?candidates[0]:null;delete d.package_id;delete d.fingerprint;if(target){d.package_id=target.id;d.fingerprint=target.fingerprint;}d.name=item.name;}persist();render();});
   if(d.action==='update'){
    const select=el('select');const placeholder=el('option','Selecciona el paquete que deseas actualizar');placeholder.value='';select.append(placeholder);select.disabled=busy||!!saved.pendingConfirm;
    for(const target of item.duplicates){const o=el('option',target.name+(target.can_update?'':': '+target.block_reason));o.value=target.id;o.disabled=!target.can_update;select.append(o);}select.value=d.package_id||'';
    label('Paquete que se actualizará',select,fields);select.addEventListener('change',()=>{const target=item.duplicates.find(p=>p.id===Number(select.value));d.package_id=target.id;d.fingerprint=target.fingerprint;d.preserve_legacy_observation=false;persist();render();});
    const target=item.duplicates.find(p=>p.id===Number(d.package_id));
    card.append(el('p','La actualización crea una nueva versión y conserva la configuración interna y los contratos. La landing actual se mantiene hasta decidir su publicación.'));
    if(target?.legacy_contracts){const ack=el('input');ack.type='checkbox';ack.checked=!!d.preserve_legacy_observation;ack.disabled=busy||!!saved.pendingConfirm;label(`Conservar la información disponible de ${target.legacy_contracts} contratos antiguos como observación previa al versionado; no se acredita como contrato original.`,ack,fields);ack.addEventListener('change',()=>{d.preserve_legacy_observation=ack.checked;persist();});}
    if(!target)card.append(el('p','Los paquetes coincidentes no están disponibles para actualizar. Resuelve su borrador o agrega con otro nombre.','pkg-warning'));
   }
  }
  persist();
  button(saved.pendingConfirm?'Recuperar misma importación':`Importar ${state.items.length} servicios`,()=>{
   if(saved.pendingConfirm)return perform('/confirm',saved.pendingConfirm,'pendingConfirm');
   const decisions=state.items.map(i=>saved.decisions[i.index]);
   if(decisions.some(d=>!d.action||(!d.name.trim()&&d.action!=='skip')||(d.action==='update'&&!d.package_id))){status.textContent='Resuelve cada nombre repetido y escribe los nombres pendientes.';return;}
   if(state.items.some(i=>{const d=saved.decisions[i.index];return d.action==='rename'&&d.name.trim().toLocaleLowerCase('es')===i.name.toLocaleLowerCase('es');})){status.textContent='Escribe otro nombre para los servicios que elegiste renombrar.';return;}
   return perform('/confirm',{revision:state.revision,decisions},'pendingConfirm');
  });
  button('Actualizar coincidencias',async()=>{if(busy)return;try{const fresh=await api('/'+state.id);saved.pendingConfirm=null;for(const i of fresh.items){const d=saved.decisions[i.index];if(d?.package_id){const match=i.duplicates.find(p=>p.id===d.package_id);if(match)d.fingerprint=match.fingerprint;else d.action='';}}absorb(fresh);status.textContent='Coincidencias actualizadas. Compara las decisiones antes de importar.';}catch(e){status.textContent=e.message;}});
 }
 function result(){
  const items=state.result.items||[],created=items.filter(i=>i.action==='created').length,updated=items.filter(i=>i.action==='updated').length;
  content.append(el('p',`${created} agregados · ${updated} actualizados · ${items.filter(i=>i.action==='skipped').length} omitidos.`));
  const list=el('ul');for(const i of items){const li=el('li',i.name+' · '+({created:'Agregado',updated:'Actualizado',skipped:'Omitido'}[i.action]||i.action));if(i.url)link('Abrir paquete',i.url,li);list.append(li);}content.append(list);
  if(state.status==='completed'){content.append(el('p',state.landing_decision?'Los servicios seleccionados ya están disponibles en la landing.':'Se conservaron en el catálogo interno. La landing anterior no se modificó.'));if(state.landing_decision)link('Ver experiencias públicas','/paquetes',content);button('Importar otro catálogo',reset);return;}
  const box=el('section',null,'pkg-card'),question=el('h2','¿Deseas agregarlos a la landing page?');question.dataset.landingQuestion='';question.tabIndex=-1;box.append(question,el('p','La publicación incluirá textos, precios, condiciones, portada y enlaces. Los videos externos se abren en el proveedor.'));content.append(box);
  const alreadyPublic=items.filter(i=>i.was_public).length;if(alreadyPublic)box.append(el('p',`${alreadyPublic} ${alreadyPublic===1?'servicio ya estaba público':'servicios ya estaban públicos'}. Si eliges No, ${alreadyPublic===1?'conservará':'conservarán'} la información y los precios anteriores en la landing.`));
  const ack=el('input');ack.type='checkbox';ack.checked=!!saved.rights;ack.disabled=busy||!!saved.pendingLanding;label('Confirmo que puedo publicar los textos, imágenes y enlaces importados.',ack,box).classList.add('pkg-import-rights');ack.addEventListener('change',()=>{saved.rights=ack.checked;persist();});
  if(!state.can_publish)box.append(el('p','Tu cuenta puede importar al catálogo interno, pero no tiene permiso para publicar. La publicación puede realizarse después desde el editor autorizado.','pkg-warning'));
  const yes=button(saved.pendingLanding?'Recuperar misma decisión':'Sí, agregar a la landing',()=>{if(saved.pendingLanding)return perform('/landing',saved.pendingLanding,'pendingLanding');if(!ack.checked){status.textContent='Confirma los derechos de publicación para continuar.';return;}return perform('/landing',{revision:state.revision,publish:true,rights_confirmed:true},'pendingLanding');},box);yes.disabled=busy||!state.can_publish;
  const no=button('No, conservar solo en el catálogo',()=>perform('/landing',saved.pendingLanding||{revision:state.revision,publish:false},'pendingLanding'),box);no.disabled=busy||!!saved.pendingLanding;
 }
 function reset(){state=null;saved={};persist();const url=new URL(location.href);url.searchParams.delete('import');history.replaceState(null,'',url);fileForm.reset();status.textContent='';render();}
 fileForm.addEventListener('submit',async e=>{e.preventDefault();if(busy)return;const file=fileForm.elements.document.files[0];if(!file)return;if(file.size>5*1024*1024){status.textContent='El PDF debe pesar como máximo 5 MB.';return;}saved.uploadId??=crypto.randomUUID();persist();const form=new FormData(fileForm);form.set('request_id',saved.uploadId);busy=true;fileForm.querySelector('button').disabled=true;status.textContent='Leyendo el catálogo y detectando servicios…';try{absorb(await api('',form,true));status.textContent='Lectura terminada. Revisa las coincidencias y confirma la importación.';}catch(error){status.textContent=error.message;}finally{busy=false;fileForm.querySelector('button').disabled=false;render();}});
 const restore=new URLSearchParams(location.search).get('import')||saved.id||saved.uploadId;if(restore&&/^[a-f0-9-]{36}$/i.test(restore))void api('/'+restore).then(absorb).catch(e=>{status.textContent=e.status===404?'No hay una carga confirmada. Selecciona el mismo PDF para recuperar la lectura.':e.message;});
}
const initialize=()=>document.querySelectorAll('[data-package-catalog-import]').forEach(mount);document.addEventListener('DOMContentLoaded',initialize);document.addEventListener('livewire:navigated',initialize);if(document.readyState!=='loading')initialize();
