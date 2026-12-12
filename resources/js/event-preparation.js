import '../css/event-preparation.css';
import {formatInventoryQuantity as qty} from './inventory-quantity.js';

const el=(tag,text,cls='')=>{const n=document.createElement(tag);if(text!=null)n.textContent=text;n.className=cls;return n;};
export function preparationWorkspace(ctx){
 const {data,eventId,permissions,content,toolbar,api,button,form,field,load}=ctx;
 const path=`events/${eventId}/preparation`,canEdit=data.mutable&&permissions.has('events.prepare');
 toolbar.replaceChildren();
 const summary=el('section',null,'ep-summary');summary.setAttribute('aria-label','Resumen de preparación');
 summary.append(el('h2',`Evento #${eventId} · ${data.event.client_name}`),el('p',!data.summary.total?'Sin productos por preparar':data.summary.pending?`${data.summary.ready} de ${data.summary.total} productos listos`:'Preparación lista'),el('p','Marca cada producto cuando lo tengas preparado. Si no lo hay físicamente, registra cuál usaste en su lugar.'));
 const progress=el('progress');progress.max=100;progress.value=data.summary.percent;progress.setAttribute('aria-label','Avance de preparación física');summary.append(progress);content.append(summary);
 if(!data.mutable)content.append(el('p','La preparación es de consulta en el estado actual del evento.','ep-alert'));
 if(!data.requirements.length){content.append(el('p','Este evento todavía no tiene productos para preparar.'));if(canEdit)button('Cargar productos del evento',()=>form('Cargar productos del evento',[],(_,__,key)=>api(`events/${eventId}/requirements/snapshot`,'POST',{},key)),content);}
 const list=el('section',null,'ep-requirements');list.setAttribute('aria-label','Productos por preparar');content.append(list);
 for(const r of data.requirements){
  const card=el('article',null,'ep-requirement');card.id=`ep-requirement-${r.id}`;card.dataset.requirementId=r.id;card.dataset.status=r.status;card.tabIndex=-1;
  const heading=el('div',null,'ep-heading');heading.append(el('h3',`${r.name} · ${qty(r.quantity)} ${r.unit}`),el('span',{ready:'Listo',unavailable:'No hay físicamente',pending:'Pendiente'}[r.status],'ep-badge'));card.append(heading);
  if(r.replacement)card.append(el('p',`Cambié ${r.name} por ${r.prepared_name} · ${qty(r.prepared_quantity)} unidades.`,'ep-replacement'));
  else if(r.prepared_name&&r.status==='ready'&&(!r.product_id||Number(r.prepared_quantity)!==Number(r.quantity)))card.append(el('p',`Preparado: ${r.prepared_name} · ${qty(r.prepared_quantity)} unidades.`));
  if(r.needs_review)card.append(el('p','Cambió lo solicitado en el evento. Revisa este producto y márcalo nuevamente.','ep-alert'));
  const actions=el('div',null,'ep-actions'),errors=el('p','');errors.setAttribute('role','alert');card.append(actions,errors);list.append(card);
  if(!canEdit)continue;
  let busy=false,pending=null,key=crypto.randomUUID();
  const save=async(status)=>{
   if(busy)return;if(pending&&pending.status!==status){errors.textContent='Vuelve a pulsar la misma acción o actualiza la pantalla para consultar el resultado.';return;}busy=true;errors.textContent='';for(const b of actions.querySelectorAll('button'))b.disabled=true;
   pending??={status,expected_fingerprint:r.expected_fingerprint};
   try{const scrollPosition=window.scrollY;await api(`${path}/items/${r.id}`,'POST',pending,key);await load();window.scrollTo({top:scrollPosition});document.getElementById(`ep-requirement-${r.id}`)?.focus({preventScroll:true});}
   catch(error){errors.textContent=error.message;if([422,403,404,409].includes(error.status)){pending=null;key=crypto.randomUUID();}else errors.textContent+=' Vuelve a pulsar para consultar el resultado sin duplicar el registro.';busy=false;for(const b of actions.querySelectorAll('button'))b.disabled=false;}
  };
  if(r.status!=='ready'&&r.product_id){const ready=button('Listo',()=>save('ready'),actions);ready.classList.add('ep-confirm-button');ready.dataset.epReady='';}
  if(r.status==='pending'){const missing=button('No hay',()=>save('unavailable'),actions);missing.dataset.epUnavailable='';}
  if(r.status!=='pending'||!r.product_id){const replace=button(r.status==='ready'?'Cambiar producto preparado':'Cambiar producto',()=>{
   if(pending){errors.textContent='Actualiza la pantalla antes de cambiar el producto para consultar el resultado anterior.';return;}
   document.getElementById('inventory-dialog').classList.add('ep-modal');
   form(`Cambiar ${r.name} por otro producto`,[field('product_id','Producto que preparé','catalog-autocomplete'),field('quantity','Cantidad preparada','number',{min:.001})],(d,_,requestKey)=>api(`${path}/items/${r.id}`,'POST',{...d,status:'ready',expected_fingerprint:r.expected_fingerprint},requestKey),{quantity:r.quantity});
  },actions);replace.dataset.epReplace='';}
  if(r.status==='ready')button('Marcar pendiente',()=>save('pending'),actions);
 }
 return {overview:data};
}

