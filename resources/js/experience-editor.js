import {accessHeaders} from './access-context.js';
const form = document.querySelector('[data-experience-workspace]');
if (form) initializeEditor(form);

function initializeEditor(form) {
    const root = form.closest('[data-experience-workspace-root]');
    const find = selector => root.querySelector(selector);
    const data = JSON.parse(form.querySelector('[data-ex-editor-state]').textContent);
    const canMedia = form.dataset.canMedia === '1';
    const csrf = document.querySelector('meta[name=csrf-token]')?.content || form.querySelector('[name=_token]').value;
    let resources = [], cover = '', primary = '', dirty = false, saving = false, snapshot = '', previewTimer, previewController, editResource = null, dragged = null;
    const frame = find('[data-editor-preview-frame]');
    const previewHome = frame.parentElement;
    const mobilePreview = find('[data-editor-mobile-preview]');
    const resourceDialog = find('[data-editor-resource-dialog]');
    const resourceForm = find('[data-resource-form]');
    const videoDialog = find('[data-editor-video-dialog]');
    const viewer = find('[data-editor-viewer]');
    const status = find('[data-editor-status]');
    const tabs = [...form.querySelectorAll('[data-editor-tab]')];
    const panels = [...form.querySelectorAll('[data-editor-panel]')];
    form.noValidate = true;
    root.classList.add('is-enhanced');
    const node = (tag,text,className='') => { const e=document.createElement(tag);if(text!==undefined)e.textContent=text;if(className)e.className=className;return e; };
    function headers() { return {Accept:'application/json','X-CSRF-TOKEN':csrf,...accessHeaders()}; }
    async function jsonRequest(url,body,signal) {
        const response = await fetch(url,{method:'POST',headers:headers(),body,signal});
        let json;try{json=await response.json();}catch{throw Object.assign(Error('El servidor no confirmó la operación. Conservamos tu formulario.'),{status:response.status});}
        if(!response.ok)throw Object.assign(Error(json.message||'No se pudo confirmar la operación.'),{fields:json.errors||{},status:response.status});
        return json;
    }
    function tabFor(field) {
        if(/^(media|pending_media|cover_key|primary_video|video_url|additional_videos|video_asset_ids)/.test(field))return 'media';
        if(/^(price|commercial_terms|duration|included_lines|personalization|observations)/.test(field))return 'commercial';
        if(/^(rights_confirmed|featured|sort_order|seo_)/.test(field))return 'publication';
        return 'general';
    }
    function activate(tab,focus=false) {
        if(!tabs.some(t=>t.dataset.editorTab===tab))tab='general';
        tabs.forEach(button=>{const selected=button.dataset.editorTab===tab;button.setAttribute('aria-selected',String(selected));button.tabIndex=selected?0:-1;});
        panels.forEach(panel=>panel.hidden=panel.dataset.editorPanel!==tab);
        form.elements.editor_tab.value=tab;
        const url=new URL(location.href);url.searchParams.set('editor_tab',tab);history.replaceState(null,'',url);
        if(focus)find(`[data-editor-tab="${tab}"]`).focus();
    }
    tabs.forEach((tab,index)=>{
        tab.addEventListener('click',()=>activate(tab.dataset.editorTab));
        tab.addEventListener('keydown',event=>{let next;if(event.key==='ArrowRight')next=(index+1)%tabs.length;else if(event.key==='ArrowLeft')next=(index-1+tabs.length)%tabs.length;else if(event.key==='Home')next=0;else if(event.key==='End')next=tabs.length-1;else return;event.preventDefault();activate(tabs[next].dataset.editorTab,true);});
    });
    activate(form.elements.editor_tab.value);
    function fieldFor(key) { return form.elements.namedItem(key.split('.').map((p,i)=>i?`[${p}]`:p).join('')); }
    function resourceForError(key){
        const parts=key.split('.');
        if(parts[0]==='media')return resources.find(r=>String(r.id)===parts[1]);
        if(parts[0]==='pending_media')return resources.filter(r=>!r.id&&!r.removed)[Number(parts[1])];
        return null;
    }
    function focusError(key,tab){
        activate(tab);const resource=resourceForError(key);
        if(resource&&canMedia){edit(resource);const name=key.split('.').at(-1);resourceForm.elements.namedItem(name)?.focus();return;}
        let field=fieldFor(key);if(field?.hidden)field=field.closest('[data-list-editor]')?.querySelector('[data-list-items] input');
        if(field?.type!=='hidden'&&typeof field?.focus==='function')field.focus();else find(`[data-editor-panel="${tab}"]`).scrollIntoView({block:'start'});
    }
    function clearErrors() { find('[data-editor-errors]').hidden=true;form.querySelectorAll('[aria-invalid]').forEach(n=>n.removeAttribute('aria-invalid'));form.querySelectorAll('[data-field-error]').forEach(n=>n.remove());form.querySelectorAll('[data-tab-errors]').forEach(n=>{n.hidden=true;n.textContent='';}); }
    function errors(fields,message='Revisa los datos indicados') {
        clearErrors();const summary=find('[data-editor-errors]');summary.replaceChildren(node('h2',message));const list=node('ul'),counts={};
        for(const [key,messages] of Object.entries(fields)) {
            const tab=tabFor(key);counts[tab]=(counts[tab]||0)+1;
            const li=node('li'),link=node('button',messages.join(' '));link.type='button';link.onclick=()=>focusError(key,tab);li.append(link);list.append(li);
            const resource=resourceForError(key);
            if(resource){const card=find(`[data-resource-key="${CSS.escape(resource.ui_id)}"]`);if(card){const p=node('p',messages.join(' '),'xee-field-error');p.dataset.fieldError='';card.append(p);}}
            const field=fieldFor(key);if(field?.setAttribute)field.setAttribute('aria-invalid','true');
            if(field?.type!=='hidden'&&field?.parentElement){const p=node('p',messages.join(' '),'xee-field-error');p.dataset.fieldError='';field.parentElement.append(p);}
        }
        if(!list.children.length)list.append(node('li',message));summary.append(list);summary.hidden=false;
        for(const [tab,count] of Object.entries(counts)){const counter=find(`[data-tab-errors="${tab}"]`);counter.textContent=String(count);counter.hidden=false;}
        // Keep the user's tab. The summary links open the exact affected section.
        summary.focus({preventScroll:true});summary.scrollIntoView({block:'nearest'});
    }
    function installLists() {
        form.querySelectorAll('[data-list-editor]').forEach(host=>{
            const source=host.querySelector('textarea'),items=host.querySelector('[data-list-items]'),add=host.querySelector('[data-list-add]');
            let values=source.value.split(/\r?\n/).filter(v=>v.trim());source.hidden=true;add.hidden=false;
            const sync=()=>{source.value=values.join('\n');source.dispatchEvent(new Event('input',{bubbles:true}));};
            function draw(focusIndex) {
                items.replaceChildren();values.forEach((value,index)=>{const row=node('div',undefined,'xee-list-row'),input=node('input');input.type='text';input.value=value;input.maxLength=255;input.setAttribute('aria-label',`Elemento ${index+1}`);input.oninput=()=>{values[index]=input.value;sync();};row.append(input);
                    for(const [text,delta] of [['↑',-1],['↓',1],['×',0]]){const b=node('button',text,'wc-button');b.type='button';b.setAttribute('aria-label',delta===0?`Eliminar elemento ${index+1}`:`Mover elemento ${index+1} ${delta<0?'arriba':'abajo'}`);b.disabled=delta<0&&index===0||delta>0&&index===values.length-1;b.onclick=()=>{if(delta===0)values.splice(index,1);else [values[index],values[index+delta]]=[values[index+delta],values[index]];sync();draw(Math.max(0,index+delta));};row.append(b);}items.append(row);
                });add.disabled=values.length>=30;if(focusIndex!==undefined)items.children[focusIndex]?.querySelector('input').focus();
            }
            add.onclick=()=>{values.push('');draw(values.length-1);sync();};draw();
        });
    }
    installLists();
    form.querySelectorAll('[data-character-count]').forEach(field=>{const counter=node('output',undefined,'xee-character-count');field.after(counter);const update=()=>counter.textContent=`${field.value.length.toLocaleString('es-MX')} / ${Number(field.maxLength).toLocaleString('es-MX')}`;field.addEventListener('input',update);update();});
    function updateTypes(){find('[data-selected-types]').textContent=`${form.querySelectorAll('[name="event_type_ids[]"]:checked').length} seleccionados`;}
    function updatePrice(){const mode=form.querySelector('select[name=price_mode]').value;find('[data-public-price-help]').textContent=({fixed:'El cliente verá el precio fijo configurado.',from:'El cliente verá «Desde» y el importe configurado.',quote:'El cliente verá «Cotización personalizada»; el importe interno se conserva.',hidden:'El importe se conserva de forma interna y no aparece en la ficha ni en el estimador público.'})[mode];}
    function loadResources(state) {
        resources=state.resources.map(r=>({...r,ui_id:r.key,legacy:r.key==='legacy'}));cover=resources.find(r=>r.key===state.cover)?.ui_id||'';primary=resources.find(r=>r.key===state.primary)?.ui_id||'';renderResources();
    }
    function addHidden(host,name,value){const input=node('input');input.type='hidden';input.name=name;input.value=value??'';host.append(input);}
    function serializeResources() {
        const host=find('[data-editor-media-payload]');host.replaceChildren();if(!canMedia)return;const active=resources.filter(r=>!r.removed),keyMap=new Map();let linkIndex=0,pendingIndex=0;
        active.forEach(r=>keyMap.set(r.ui_id,r.id?(r.legacy?'legacy':`media:${r.id}`):r.asset_id?`${r.kind==='image'?'image':'video'}:${r.asset_id}`:`link:${linkIndex++}`));
        const legacy=resources.find(r=>r.legacy);addHidden(host,'video_url',legacy&&!legacy.removed?legacy.video_url||'':'');
        const links=[];
        resources.forEach(r=>{
            if(r.id){const prefix=`media[${r.id}]`;for(const key of ['id','alt','description','is_cover','is_public','remove','sort_order']){const value=key==='is_cover'?cover===r.ui_id:key==='remove'?r.removed:key==='sort_order'?(r.sort_order??Math.max(0,active.indexOf(r))):r[key];addHidden(host,`${prefix}[${key}]`,typeof value==='boolean'?Number(value):value);}if(r.kind==='video'&&!r.asset_id&&!r.legacy)addHidden(host,`${prefix}[video_url]`,r.video_url||'');}
            if(r.removed)return;
            if(!r.id){if(r.asset_id)addHidden(host,r.kind==='image'?'media_asset_ids[]':'video_asset_ids[]',r.asset_id);else links.push(r.video_url);
                if(canMedia){const i=pendingIndex++;for(const [key,value] of Object.entries({key:keyMap.get(r.ui_id),alt:r.alt,description:r.description,is_public:Number(r.is_public)}))addHidden(host,`pending_media[${i}][${key}]`,value);}
            }
            if(canMedia)addHidden(host,'media_order[]',keyMap.get(r.ui_id));
        });
        addHidden(host,'additional_videos',links.join('\n'));
        if(canMedia){addHidden(host,'cover_key',keyMap.get(cover)||'');addHidden(host,'primary_video',keyMap.get(primary)||'');}
    }
    function action(text,handler,disabled=false){const b=node('button',text,'wc-button');b.type='button';b.disabled=disabled;b.onclick=handler;return b;}
    function reindex(){resources.filter(r=>!r.removed).forEach((r,i)=>r.sort_order=i);}
    function move(resource,direction){const index=resources.indexOf(resource),others=resources.filter(r=>!r.removed),position=others.indexOf(resource),sibling=others[position+direction];if(!sibling)return;const other=resources.indexOf(sibling);[resources[index],resources[other]]=[resources[other],resources[index]];reindex();renderResources();changed();}
    function renderResources() {
        const grid=find('[data-editor-media-grid]');grid.replaceChildren();
        const active=resources.filter(r=>!r.removed);
        for(const r of active){const card=node('article',undefined,'xee-resource');card.dataset.resourceKey=r.ui_id;card.draggable=canMedia;
            const visual=node('div',undefined,'xee-resource-visual');if(r.image){const img=node('img');img.src=r.image;img.alt=r.alt||r.title;img.loading='lazy';img.width=320;img.height=210;img.onerror=()=>{img.remove();visual.append(node('span',r.kind==='image'?'Fotografía no disponible':'Video'));};visual.append(img);}else visual.append(node('span',r.kind==='image'?'Fotografía':'▶ Video','xee-resource-placeholder'));
            const badges=node('div',undefined,'xee-resource-badges');badges.append(node('span',r.kind==='image'?'Foto':'Video'));if(cover===r.ui_id)badges.append(node('span','Portada'));if(primary===r.ui_id)badges.append(node('span','Video principal'));if(!r.id)badges.append(node('span','Pendiente'));visual.append(badges);card.append(visual,node('h3',r.alt||r.title||'Recurso sin título'),node('p',r.is_public?'Visible al publicar':'Oculto al publicar','xee-resource-visibility'));
            const tools=node('div',undefined,'xee-resource-tools');tools.append(action('Visualizar',()=>viewResource(r)));if(canMedia){tools.append(action('Editar',()=>edit(r)),action('↑',()=>move(r,-1),active.indexOf(r)===0),action('↓',()=>move(r,1),active.indexOf(r)===active.length-1));tools.children[2].setAttribute('aria-label','Mover recurso arriba');tools.children[3].setAttribute('aria-label','Mover recurso abajo');}
            card.append(tools);
            if(canMedia){const menu=node('details',undefined,'xee-resource-menu');menu.append(node('summary','Más acciones'));const content=node('div');content.append(action(r.is_public?'Ocultar al publicar':'Mostrar al publicar',()=>{r.is_public=!r.is_public;if(!r.is_public){if(cover===r.ui_id)cover='';if(primary===r.ui_id)primary='';}renderResources();changed();}));content.append(action(r.kind==='image'?'Usar como portada':'Usar como video principal',()=>{r.is_public=true;if(r.kind==='image')cover=r.ui_id;else primary=r.ui_id;renderResources();changed();}));content.append(action('Retirar de la experiencia',()=>{if(!confirm('¿Retirar este recurso de la experiencia? El archivo de la biblioteca y las referencias históricas se conservan.'))return;r.removed=true;if(cover===r.ui_id)cover='';if(primary===r.ui_id)primary='';renderResources();changed();}));menu.append(content);card.append(menu);}
            card.addEventListener('dragstart',e=>{dragged=r;e.dataTransfer.setData('text/plain',r.ui_id);});card.addEventListener('dragover',e=>{if(canMedia)e.preventDefault();});card.addEventListener('drop',e=>{e.preventDefault();if(!canMedia||!dragged||dragged===r)return;const from=resources.indexOf(dragged);resources.splice(from,1);resources.splice(resources.indexOf(r),0,dragged);dragged=null;reindex();renderResources();changed();});grid.append(card);
        }
        if(!active.length)grid.append(node('p','Todavía no hay recursos asociados. Puedes elegir fotografías y videos de la biblioteca.','xee-media-empty'));
        const removed=resources.filter(r=>r.removed);if(removed.length){const undo=node('div',undefined,'xee-removed');undo.append(node('p',`${removed.length} recursos se retirarán al publicar.`));removed.forEach(r=>undo.append(action(`Restaurar ${r.alt||r.title}`,()=>{r.removed=false;renderResources();changed();})));grid.append(undo);}
        serializeResources();
    }
    function mediaPreview(target,r,play=false){
        target.replaceChildren();if(r.kind==='image'&&r.image){const img=node('img');img.src=r.image;img.alt=r.alt;target.append(img);return;}
        const video=r.video;if(!video){target.append(node('p','El proveedor no ofrece una miniatura o reproducción disponible. Conservamos el enlace para su revisión.'));return;}
        if(!play){if(r.image){const img=node('img');img.src=r.image;img.alt=r.alt;target.append(img);}target.append(node('p',`Video · ${video.provider}. El reproductor se carga al solicitarlo.`));return;}
        if(video.provider==='external'){const link=node('a','Abrir video en el proveedor ↗','wc-button');link.href=video.url;link.target='_blank';link.rel='noopener noreferrer';target.append(link);return;}
        const player=node(video.provider==='file'?'video':'iframe');player.src=video.embed;player.title=r.alt||r.title;
        if(player.tagName==='VIDEO'){player.controls=true;player.preload='none';player.playsInline=true;}else{player.setAttribute('sandbox','allow-scripts allow-same-origin allow-presentation');player.allowFullscreen=true;player.referrerPolicy='strict-origin-when-cross-origin';}
        player.addEventListener('error',()=>target.append(node('p','No pudimos reproducir el video. Revisa el enlace o elige otro recurso.')));target.append(player);
    }
    function viewResource(r){mediaPreview(find('[data-media-viewer-target]'),r,true);viewer.showModal();}
    function edit(r){editResource=r;const f=resourceForm.elements;f.alt.value=r.alt||'';f.description.value=r.description||'';f.video_url.value=r.video_url||'';f.sort_order.value=resources.filter(r=>!r.removed).indexOf(r);f.is_public.checked=r.is_public;f.is_cover.checked=cover===r.ui_id;f.is_primary.checked=primary===r.ui_id;find('[data-resource-url]').hidden=r.kind!=='video'||!!r.asset_id;find('[data-resource-cover]').hidden=r.kind!=='image';find('[data-resource-primary]').hidden=r.kind!=='video';find('[data-resource-error]').hidden=true;mediaPreview(find('[data-resource-preview]'),r);resourceDialog.showModal();f.alt.focus();}
    resourceForm.addEventListener('submit',async event=>{event.preventDefault();if(!editResource||!resourceForm.reportValidity())return;const r=editResource,f=resourceForm.elements;const submit=resourceForm.querySelector('[type=submit]');submit.disabled=true;
        try{let video=r.video;if(r.kind==='video'&&!r.asset_id&&f.video_url.value!==r.video_url){const response=await validateVideo(f.video_url.value);video=response.data;}
            Object.assign(r,{alt:f.alt.value,description:f.description.value,is_public:f.is_public.checked,video_url:r.kind==='video'&&!r.asset_id?f.video_url.value:r.video_url,video});
            if(r.kind==='image'){if(f.is_cover.checked){cover=r.ui_id;r.is_public=true;}else if(cover===r.ui_id)cover='';}else{if(f.is_primary.checked){primary=r.ui_id;r.is_public=true;}else if(primary===r.ui_id)primary='';}
            if(!r.is_public){if(cover===r.ui_id)cover='';if(primary===r.ui_id)primary='';}
            const active=resources.filter(item=>!item.removed),current=active.indexOf(r),desired=Math.max(0,Math.min(Number(f.sort_order.value),active.length-1));if(current!==desired){const sibling=active[desired];resources.splice(resources.indexOf(r),1);const at=resources.indexOf(sibling)+(desired>current?1:0);resources.splice(at,0,r);reindex();}renderResources();changed();resourceDialog.close();
        }catch(error){find('[data-resource-error]').textContent=error.message;find('[data-resource-error]').hidden=false;}finally{submit.disabled=false;}
    });
    function validateVideo(url){const body=new FormData();body.set('video_url',url);return jsonRequest('/panel/organizador/video-preview',body);}
    find('[data-editor-add-video]')?.addEventListener('click',()=>{find('[data-new-video-error]').hidden=true;videoDialog.showModal();videoDialog.querySelector('input').focus();});
    find('[data-add-video-form]').addEventListener('submit',async event=>{event.preventDefault();const f=event.currentTarget,b=f.querySelector('button[type=submit]')||f.querySelector('button');b.disabled=true;try{const {data:video}=await validateVideo(f.elements.url.value);if(resources.some(r=>!r.removed&&r.video?.url===video.url))throw Error('Este enlace ya está asociado a la experiencia.');resources.push({ui_id:crypto.randomUUID(),key:'',id:null,asset_id:null,kind:'video',title:'Video adicional',alt:form.elements.name.value||'Video',description:'',image:video.thumbnail||null,video,video_url:video.url,is_public:true,removed:false});renderResources();changed();videoDialog.close();f.reset();}catch(error){find('[data-new-video-error]').textContent=error.message;find('[data-new-video-error]').hidden=false;}finally{b.disabled=false;}});
    for(const [selector,tab] of [['[data-editor-upload]','upload'],['[data-editor-library]','browse']])find(selector)?.addEventListener('click',()=>window.dispatchEvent(new CustomEvent('website:pick-media',{detail:{target:'experience-workspace',tab}})));
    window.addEventListener('website:media-picked',event=>{
        if(event.detail.target!=='experience-workspace'||!canMedia)return;const a=event.detail.asset,notice=find('[data-media-status]');
        if(!a.rights_confirmed){notice.textContent='Selecciona un recurso con derechos confirmados.';return;}
        if(resources.some(r=>r.asset_id===a.id&&!r.removed||a.video?.url&&r.video?.url===a.video.url&&!r.removed)){notice.textContent='Este recurso ya está asociado a la experiencia.';return;}
        const image=a.mime?.startsWith('image/'),fileVideo=['video/mp4','video/webm'].includes(a.mime);
        if(!image&&!fileVideo&&!a.video){notice.textContent='Selecciona una fotografía o un video compatible.';return;}
        const video=fileVideo?{provider:'file',url:a.image,embed:a.image}:a.video;
        resources.push({ui_id:crypto.randomUUID(),key:'',id:null,asset_id:image||fileVideo?a.id:null,kind:image?'image':'video',title:a.title,alt:a.alt||a.title,description:'',image:image?a.image:video?.thumbnail||null,video:image?null:video,video_url:!image&&!fileVideo?video.url:null,is_public:true,removed:false});
        notice.textContent='Recurso agregado al formulario. Guarda los cambios para conservar la selección.';renderResources();changed();
    });
    resourceDialog.addEventListener('close',()=>{if(editResource){const card=find(`[data-resource-key="${CSS.escape(editResource.ui_id)}"]`);(card?.querySelectorAll('button')[1]||card?.querySelector('button'))?.focus();}});
    for(const selector of ['[data-resource-close]','[data-resource-cancel]'])find(selector).onclick=()=>resourceDialog.close();find('[data-close-video]').onclick=()=>videoDialog.close();find('[data-close-viewer]').onclick=()=>viewer.close();
    const stopViewer=()=>{find('[data-media-viewer-target]').querySelectorAll('video').forEach(v=>v.pause());find('[data-media-viewer-target]').replaceChildren();};viewer.addEventListener('close',stopViewer);viewer.addEventListener('cancel',stopViewer);
    function signature(){return JSON.stringify([...new FormData(form)].filter(([k])=>!['_token','revision','editor_tab','rights_confirmed'].includes(k)));}
    function versionChanged(){const fields=['name','summary','description','visual_category','price','price_mode','commercial_terms','sort_order'];const v=data.published.values;const value=(key,raw)=>key==='price'&&raw!==''&&raw!=null?String(raw).replace(/^0+(?=\d)/,'').replace(/(?:\.0*|(?<=\.\d)0)$/,''):String(raw??'');return (resources.find(r=>r.ui_id===primary)?.key||'')!==(data.published.values.primary_video||'')||fields.some(key=>value(key,new FormData(form).getAll(key).at(-1))!==value(key,v[key]))||JSON.stringify(resources.map(r=>[r.id,r.alt,r.description,r.video_url,r.removed,r.ui_id===cover,r.sort_order]))!==JSON.stringify(data.published.resources.map(r=>[r.id,r.alt,r.description,r.video_url,r.removed,r.is_cover,r.sort_order]));}
    function changed(){if(saving)return;serializeResources();dirty=signature()!==snapshot;find('[data-editor-dirty]').textContent=dirty?'Hay cambios sin guardar':'Sin cambios sin guardar';find('[data-version-notice]').hidden=!(form.dataset.hasVersion==='1'&&versionChanged());updateTypes();updatePrice();clearTimeout(previewTimer);previewTimer=setTimeout(()=>void refreshPreview(false),700);}
    form.addEventListener('input',changed);form.addEventListener('change',changed);
    async function refreshPreview(report=false){if(saving)return;previewController?.abort();const controller=new AbortController();previewController=controller;const body=new FormData(form);body.set('mode','draft');const notice=find('[data-preview-status]');notice.textContent='Actualizando vista previa…';const timeout=setTimeout(()=>controller.abort(),15000);
        try{const result=await jsonRequest(form.dataset.previewUrl,body,controller.signal);if(previewController!==controller)return;frame.srcdoc=result.html;notice.textContent='Vista previa privada actualizada. No se han guardado ni publicado cambios.';}
        catch(error){if(previewController!==controller)return;notice.textContent='No pudimos actualizar la vista previa. Conservamos el formulario; completa los campos o reintenta.';if(report&&error.fields)errors(error.fields);}
        finally{clearTimeout(timeout);}
    }
    find('[data-editor-refresh-preview]').onclick=()=>void refreshPreview(true);
    find('[data-editor-preview-open]').onclick=()=>{void refreshPreview(true);if(matchMedia('(max-width:1199px)').matches){find('[data-mobile-preview-target]').append(frame);mobilePreview.showModal();}else frame.scrollIntoView({block:'nearest',behavior:'auto'});};
    find('[data-close-mobile-preview]').onclick=()=>mobilePreview.close();mobilePreview.addEventListener('close',()=>previewHome.querySelector('[data-preview-status]').after(frame));
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(saving)return;
        const invalid=[...form.elements].find(f=>f.willValidate&&!f.validity.valid);if(invalid){activate(invalid.closest('[data-editor-panel]')?.dataset.editorPanel||'general');invalid.focus();invalid.reportValidity();return;}
        const mode=event.submitter?.value||'draft';serializeResources();const body=new FormData(form);body.set('mode',mode);
        saving=true;clearTimeout(previewTimer);previewController?.abort();clearErrors();status.textContent=mode==='publish'?'Publicando cambios…':'Guardando cambios pendientes…';
        const controls=[...form.querySelectorAll('input,select,textarea,button')].map(c=>[c,c.disabled]);controls.forEach(([c])=>c.disabled=true);
        const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),30000);
        try{const json=await jsonRequest(form.action,body,controller.signal);form.elements.revision.value=json.revision;
            root.querySelectorAll('[data-editor-withdraw] [name=revision],.xee-relink [name=revision]').forEach(input=>input.value=json.revision);
            if(json.editor){loadResources({resources:json.editor.resources,cover:json.editor.values.cover_key,primary:json.editor.values.primary_video});}
            find('[data-pending-draft]').hidden=!json.draft;find('[data-draft-description]').textContent=json.draft?'Hay un borrador guardado':'Sin borrador guardado';find('[data-published-state]').textContent=json.status==='published'?'Publicado':json.status==='hidden'?'Retirado':'Borrador';
            if(mode==='publish'&&json.editor){data.published=json.editor;form.dataset.hasVersion=json.version?'1':form.dataset.hasVersion;}
            if(json.version&&find('[data-package-version]'))find('[data-package-version]').textContent=json.version;
            const rights=form.querySelector('[name=rights_confirmed]');if(rights)rights.checked=false;
            dirty=false;find('[data-editor-dirty]').textContent='Sin cambios sin guardar';status.textContent=json.message;
        }catch(error){status.textContent=error.status===409?'Otra sesión guardó cambios. Conservamos tu formulario; consulta la vista previa guardada antes de recargar.':error.name==='AbortError'?'El guardado tardó demasiado y no pudimos confirmar su resultado. Conservamos tus datos; consulta la vista previa guardada antes de reintentar.':error.message;if(error.fields&&Object.keys(error.fields).length)errors(error.fields);}
        finally{clearTimeout(timeout);controls.forEach(([c,disabled])=>c.disabled=disabled);saving=false;if(!dirty){serializeResources();snapshot=signature();}find('[data-version-notice]').hidden=!(form.dataset.hasVersion==='1'&&versionChanged());}
    });
    window.addEventListener('beforeunload',event=>{if(dirty||saving){event.preventDefault();event.returnValue='';}});
    document.addEventListener('click',event=>{const link=event.target.closest('a[href]');if(!link||link.target==='_blank'||link.getAttribute('href').startsWith('#'))return;if(saving){event.preventDefault();status.textContent='Espera a que se confirme el guardado.';}else if(dirty&&!confirm('Hay cambios sin guardar. ¿Deseas abandonar el editor?'))event.preventDefault();});
    find('[data-editor-withdraw]')?.addEventListener('submit',event=>{if(!confirm('¿Retirar esta publicación? Se conservarán el paquete, archivos, borradores y contratos.'))event.preventDefault();});
    loadResources({resources:data.resources,cover:data.cover,primary:data.primary});updateTypes();updatePrice();snapshot=signature();
    if(Object.keys(data.errors).length)errors(data.errors);
}
