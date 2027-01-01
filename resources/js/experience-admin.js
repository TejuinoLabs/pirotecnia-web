import {accessHeaders} from './access-context.js';
const node=(tag,text)=>{const e=document.createElement(tag);if(text!==undefined)e.textContent=text;return e;};
for(const form of document.querySelectorAll('[data-experience-editor]:not([data-experience-workspace])')){
 let dirty=false,submitting=false;form.addEventListener('input',()=>{dirty=true;});form.addEventListener('change',()=>{dirty=true;});
 window.addEventListener('beforeunload',event=>{if(dirty&&!submitting){event.preventDefault();event.returnValue='';}});
 form.addEventListener('submit',event=>{const removed=[...form.querySelectorAll('[name$="[remove]"]:checked')];if(removed.length&&!confirm('¿Retirar los recursos seleccionados de esta experiencia? Los originales e historial se conservarán.')){event.preventDefault();return;}submitting=true;const status=form.querySelector('[data-editor-status]');if(status)status.textContent='Guardando experiencia…';});
 for(const link of document.querySelectorAll('a[href]'))link.addEventListener('click',event=>{const href=link.getAttribute('href');if(dirty&&!href.startsWith('#')&&link.target!=='_blank'&&!confirm('Hay cambios sin guardar. ¿Deseas salir?'))event.preventDefault();});
}
for(const button of document.querySelectorAll('[data-experience-confirm]'))button.addEventListener('click',event=>{if(!confirm(button.dataset.experienceConfirm))event.preventDefault();});
let editorialTarget=null;
window.addEventListener('website:media-picked',event=>{if(event.detail.target!=='experience-editorial'||!editorialTarget)return;const asset=event.detail.asset,status=editorialTarget.querySelector('[data-editorial-asset-status]');if(!asset.mime?.startsWith('image/')||!asset.rights_confirmed){status.textContent='Selecciona una imagen con derechos confirmados.';return;}const field=editorialTarget.querySelector('input');field.value=asset.id;status.textContent=asset.title;field.dispatchEvent(new Event('change',{bubbles:true}));});
for(const group of document.querySelectorAll('[data-editorial-asset]')){
 const field=group.querySelector('input'),status=group.querySelector('[data-editorial-asset-status]');
 group.querySelector('[data-pick-editorial-asset]')?.addEventListener('click',()=>{editorialTarget=group;window.dispatchEvent(new CustomEvent('website:pick-media',{detail:{target:'experience-editorial',kind:'image'}}));});
 group.querySelector('[data-clear-editorial-asset]')?.addEventListener('click',()=>{field.value='';status.textContent='Sin imagen configurada';field.dispatchEvent(new Event('change',{bubbles:true}));});
}
window.addEventListener('website:media-picked',event=>{
 if(event.detail.target!=='experience-video')return;
 const target=document.querySelector('[data-experience-video-selected]'),asset=event.detail.asset;if(!target)return;
 if(!['video/mp4','video/webm'].includes(asset.mime)||!asset.rights_confirmed){target.textContent='Selecciona un video MP4 o WebM autorizado.';return;}
 if([...document.querySelectorAll('[name="video_asset_ids[]"]')].some(input=>input.value===asset.id))return;
 const row=node('div'),input=node('input'),remove=node('button','Retirar selección');input.type='hidden';input.name='video_asset_ids[]';input.value=asset.id;remove.type='button';remove.className='wc-button';remove.onclick=()=>{row.remove();target.dispatchEvent(new Event('change',{bubbles:true}));};row.append(node('p',asset.title),input,remove);target.append(row);input.dispatchEvent(new Event('change',{bubbles:true}));
});
for(const button of document.querySelectorAll('[data-experience-video-picker]'))button.addEventListener('click',()=>window.dispatchEvent(new CustomEvent('website:pick-media',{detail:{target:'experience-video',kind:'video'}})));
for(const control of document.querySelectorAll('[data-preview-width]'))control.addEventListener('click',()=>{const frame=document.querySelector('[data-preview-frame]');frame.style.width=control.dataset.previewWidth==='full'?'100%':control.dataset.previewWidth;for(const c of document.querySelectorAll('[data-preview-width]'))c.setAttribute('aria-pressed',String(c===control));});
for(const host of document.querySelectorAll('[data-experience-upload]')){
 const files=host.querySelector('[data-upload-files]'),status=host.querySelector('[data-upload-status]'),progress=host.querySelector('progress'),button=host.querySelector('[data-upload-start]');
 const zone=files.closest('label');for(const type of ['dragover','drop'])zone.addEventListener(type,event=>{event.preventDefault();if(type==='drop'){files.files=event.dataTransfer.files;status.textContent=`${files.files.length} archivos seleccionados`;}});
 button.addEventListener('click',async()=>{
  const alt=host.querySelector('[data-upload-alt]').value.trim(),rights=host.querySelector('[data-upload-rights]').value.trim();
  if(!files.files.length||!alt||!rights||!host.querySelector('[data-upload-confirm]').checked){status.textContent='Selecciona archivos, describe su contenido y confirma sus derechos.';return;}
  button.disabled=true;progress.hidden=false;
  try{for(const file of files.files){if(file.size>(file.type.startsWith('video/')?20:10)*1024*1024)throw Error('Límite: 10 MB por imagen y 20 MB por video.');status.textContent=`Subiendo ${file.name}…`;const data=new FormData();for(const [key,value]of Object.entries({upload_id:crypto.randomUUID(),revision:0,title:file.name,alt,rights_evidence:rights,rights_confirmed:1}))data.set(key,value);data.set('file',file);
   const asset=await new Promise((resolve,reject)=>{const xhr=new XMLHttpRequest();xhr.open('POST',host.dataset.uploadUrl);xhr.setRequestHeader('Accept','application/json');xhr.setRequestHeader('X-CSRF-TOKEN',document.querySelector('meta[name=csrf-token]')?.content||'');for(const [k,v] of Object.entries(accessHeaders()))xhr.setRequestHeader(k,v);xhr.upload.onprogress=e=>{if(e.lengthComputable)progress.value=e.loaded/e.total*100;};xhr.onload=()=>{let r;try{r=JSON.parse(xhr.responseText);}catch{reject(Error('No se recibió una respuesta válida.'));return;}xhr.status>=200&&xhr.status<300?resolve(r.data):reject(Error(Object.values(r.errors||{}).flat().join(' ')||r.message||'No se pudo subir la imagen.'));};xhr.onerror=()=>reject(Error('La conexión se interrumpió. Consulta la biblioteca antes de reintentar.'));xhr.send(data);});
   const row=node('div'),img=node('img');img.src=asset.image;img.alt=asset.alt;img.width=160;img.height=100;const id=node('input');id.type='hidden';id.name=asset.mime?.startsWith('video/')?'video_asset_ids[]':'media_asset_ids[]';id.value=asset.id;if(asset.mime?.startsWith('video/')){const video=node('video');video.src=asset.image;video.controls=true;video.preload='metadata';video.width=240;row.append(video);}else row.append(img);row.append(node('p',asset.title),id);host.querySelector('[data-upload-selected]').append(row);id.dispatchEvent(new Event('change',{bubbles:true}));
  }status.textContent='Archivos cargados. Guarda el borrador o publica para asociarlas a esta experiencia.';files.value='';}catch(error){status.textContent=error.message;}finally{button.disabled=false;}
 });
}
for(const grid of document.querySelectorAll('[data-experience-editor] .org-media-grid')){
 const reindex=()=>[...grid.children].forEach((item,index)=>{const input=item.querySelector('[name$="[sort_order]"]');if(input){input.value=index;input.dispatchEvent(new Event('change',{bubbles:true}));}});
 for(const item of grid.children){for(const [label,dir] of [['Mover antes',-1],['Mover después',1]]){const button=node('button',label);button.type='button';button.className='wc-button';button.onclick=()=>{const sibling=dir<0?item.previousElementSibling:item.nextElementSibling;if(!sibling)return;dir<0?grid.insertBefore(item,sibling):grid.insertBefore(sibling,item);reindex();};item.append(button);}}
}
