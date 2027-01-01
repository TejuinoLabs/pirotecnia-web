import '../css/event-organizer.css';
const csrf=()=>document.querySelector('meta[name="csrf-token"]')?.content||'';
const formatMoney=value=>new Intl.NumberFormat('es-MX',{style:'currency',currency:'MXN'}).format(Number(value)/100);
const element=(tag,text)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=text;return node;};
const messages=data=>Object.values(data?.errors||{}).flat().join(' ')||data?.message||'No se pudo completar la solicitud. Reintenta sin cambiar el envío.';
async function json(url,options={}){const response=await fetch(url,{credentials:'same-origin',...options,headers:{Accept:'application/json','X-CSRF-TOKEN':csrf(),...options.headers}});let data;try{data=await response.json();}catch{throw Object.assign(Error('No hay una respuesta válida. Conservamos tus datos.'),{status:response.status});}if(!response.ok)throw Object.assign(Error(messages(data)),{status:response.status,fields:data?.errors||{}});return data;}
function playVideo(wrapper){
 if(wrapper.dataset.provider==='external'){const target=wrapper.querySelector('[data-video-target]'),a=element('a','Abrir video en el proveedor ↗');a.href=wrapper.dataset.url;a.target='_blank';a.rel='noopener noreferrer';target?.replaceChildren(a);return;}
 const src=wrapper.dataset.src,provider=wrapper.dataset.provider,target=wrapper.querySelector('[data-video-target]');if(!src||!target)return;
 const video=document.createElement(provider==='file'?'video':'iframe');video.src=src;video.title='Video demostrativo';
 if(provider==='file'){video.controls=true;video.preload='none';video.playsInline=true;}
 else{video.allowFullscreen=true;video.loading='lazy';video.referrerPolicy='strict-origin-when-cross-origin';video.setAttribute('sandbox','allow-scripts allow-same-origin allow-presentation');}
 video.addEventListener('error',()=>{const img=document.createElement('img');img.src=wrapper.dataset.poster||'';img.alt='Fotografía alternativa: video no disponible';target.replaceChildren(img,element('p','El video no está disponible. Puedes abrirlo en su proveedor.'));});
 target.replaceChildren(video);
}
document.addEventListener('click',event=>{
 const play=event.target.closest('[data-video-play]');if(play){playVideo(play.closest('[data-org-video]'));return;}
 const photo=event.target.closest('[data-org-lightbox]');if(!photo)return;
 const dialog=document.createElement('dialog');dialog.className='org-lightbox';const close=element('button','Cerrar fotografía');close.type='button';const img=document.createElement('img');img.src=photo.dataset.src;img.alt=photo.dataset.alt||'';dialog.append(close,img);document.body.append(dialog);close.addEventListener('click',()=>dialog.close());dialog.addEventListener('close',()=>{dialog.remove();photo.focus();},{once:true});dialog.showModal();close.focus();
});
for(const form of document.querySelectorAll('[data-org-compare]'))form.addEventListener('change',()=>{const boxes=[...form.querySelectorAll('[name="compare[]"]')],count=boxes.filter(n=>n.checked).length;for(const box of boxes)box.disabled=count>=3&&!box.checked;});
for(const button of document.querySelectorAll('[data-video-preview]'))button.addEventListener('click',async()=>{
 const form=button.closest('form'),input=form.querySelector('[name="video_url"]'),target=form.querySelector('[data-video-preview-result]');button.disabled=true;target.replaceChildren(element('p','Revisando enlace…'));
 try{const result=await json(button.dataset.endpoint,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({video_url:input.value})});const wrapper=element('div');wrapper.dataset.orgVideo='';wrapper.dataset.provider=result.data.provider;wrapper.dataset.url=result.data.url;wrapper.dataset.src=result.data.embed;const content=element('div');content.dataset.videoTarget='';wrapper.append(content);target.replaceChildren(wrapper);playVideo(wrapper);}catch(error){target.replaceChildren(element('p',error.message));}finally{button.disabled=false;}
});
export function organizerPayload(form){
 const data=new FormData(form),get=name=>data.get(name),all=name=>data.getAll(name).filter(Boolean);
 return {flow_version:get('organizer[flow_version]')||undefined,date_pending:data.getAll('organizer[date_pending]').includes('1'),state_id:get('organizer[state_id]')||undefined,municipality_id:get('organizer[municipality_id]')||undefined,budget_band_id:get('organizer[budget_band_id]')||null,visual_reference_ids:all('organizer[visual_reference_ids][]'),product_reference_ids:all('organizer[product_reference_ids][]'),moment_choices:all('organizer[moment_choices][]'),event_type_id:get('organizer[event_type_id]'),package_option_keys:all('organizer[package_option_keys][]'),package_id:get('organizer[package_id]')||null,portfolio_id:get('organizer[portfolio_id]')||null,experience:get('organizer[experience]'),colors:all('organizer[colors][]'),style:get('organizer[style]')||null,moments:get('organizer[moments]')||null,intensity:get('organizer[intensity]')||null,lower_sound:get('organizer[lower_sound]')==='1'||data.getAll('organizer[lower_sound]').includes('1'),references:all('organizer[references][]'),budget_flexible:data.getAll('organizer[budget_flexible]').includes('1'),service_ids:all('organizer[service_ids][]'),address_reference:get('organizer[address_reference]')||null,preferred_contact:get('organizer[preferred_contact]')||'whatsapp'};
}
// The public five-stage flow is initialized by organizer-flow.js.
for(const calendar of document.querySelectorAll('[data-org-availability]')){
 let running=false;async function refresh(){if(running||document.hidden)return;running=true;try{const {data}=await json(calendar.dataset.endpoint+'?'+new URLSearchParams({month:calendar.dataset.month}));for(const row of Object.values(data)){const cell=calendar.querySelector('[data-date="'+CSS.escape(row.date)+'"]');if(!cell)continue;cell.classList.remove(...['green','yellow','red','gray'].map(s=>'web-month-cell--'+s));cell.classList.add('web-month-cell--'+row.state);const label=cell.querySelector('.web-month-status>span');if(label)label.textContent=row.label;const control=cell.querySelector('.web-month-date');if(control)control.setAttribute('aria-label',row.date+'. '+row.label+(row.state==='gray'?'':'. Solicitar esta fecha'));}}catch{/* Keep the last rendered projection when offline. */}finally{running=false;}}
 window.addEventListener('focus',refresh);document.addEventListener('visibilitychange',refresh);setInterval(refresh,60000);
}

import './experience-admin.js';
