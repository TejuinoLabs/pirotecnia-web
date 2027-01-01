import {preparationDate} from './preparation-format.js';
import {accessStorageContext} from './access-context.js';
import '../css/event-real-preparation.css';

const el = (tag, text, cls='') => { const n=document.createElement(tag); if(text!=null)n.textContent=text; n.className=cls; return n; };
export const actualStates = {pending:'Pendiente',preparing:'En preparación',incomplete:'Preparación incompleta',ready:'Listo para entrega',partial_delivery:'Entrega parcial',delivered:'Entregado',pending_reconciliation:'Pendiente de conciliación',reconciled:'Conciliado',cancelled:'Cancelado',unavailable:'No disponible',assigned:'Asignado',partial:'Parcialmente asignado',prepared:'Preparado',pending_validation:'Pendiente de validación',validated:'Validado',reserved:'Reservado',picked:'Preparado',released:'Liberado',replaced:'Sustituido'};
export const actualKinds = {direct:'Asignación',substitution:'Sustitución manual',additional:'Adicional'};
export const actualMatches = (r, filter, q='') => (filter==='all' || filter==='pending'&& !['prepared','delivered','cancelled'].includes(r.state) || filter==='prepared'&&['prepared','delivered'].includes(r.state) || filter==='substitution'&&r.assignments.some(a=>a.kind==='substitution') || filter==='additional'&&r.additional) && `${r.name} ${r.assignments.map(a=>`${a.name} ${a.sku}`).join(' ')}`.toLocaleLowerCase('es').includes(q.toLocaleLowerCase('es'));
const unwrap = value => value?.data ?? value;

/** Per-event workspace over the existing API and audit ledger. No stock is mutated by a scan. */
export function realPreparationWorkspace({eventId,userId,host,api,openDeparture}) {
    let state, disposed=false, busy=false, filter='pending', pending=null, searchEpoch=0;
    const key=`psr:real-preparation:${userId}${accessStorageContext()}:${eventId}`;
    try { pending=JSON.parse(localStorage.getItem(key)||'null'); } catch {}
    const title=el('header',null,'erp-heading'), status=el('p','Consultando preparación real…'), notice=el('p',null,'erp-notice'), actions=el('nav',null,'erp-tools');
    notice.setAttribute('role','status');host.append(title,status,notice,actions);
    const filters=el('nav',null,'erp-tools erp-filters'), query=el('input'), list=el('div',null,'erp-list'), editor=el('div'), history=el('details');
    query.type='search';query.placeholder='Filtrar original, producto real o SKU';query.setAttribute('aria-label','Filtrar preparación');
    host.append(filters,query,editor,list,history);
    function button(text,run,parent=actions,enabled=true) {const b=el('button',text,'erp-button');b.type='button';b.disabled=!enabled||busy;b.onclick=async()=>{try{await run();}catch(e){notice.textContent=e.message;}};parent.append(b);return b;}
    function persist(){if(pending)localStorage.setItem(key,JSON.stringify(pending));else localStorage.removeItem(key);}
    async function refresh(){const v=unwrap(await api(`events/${eventId}/preparation?actual_only=1`));if(!disposed){state=v;render();}}
    async function send(action,values, retry=false){
        if(busy)return false;
        if(pending&&!retry){notice.textContent='Existe un envío pendiente. Recupera su resultado o revisa el conflicto.';return false;}
        if(!retry) {pending={action,values:{...values,request_id:crypto.randomUUID(),expected_version:state.version}};persist();}
        busy=true;host.setAttribute('aria-busy','true');host.querySelectorAll('button').forEach(b=>b.disabled=true);
        try {
            const response=unwrap(await api(`events/${eventId}/preparation/operations/${pending.action}`,'POST',pending.values,pending.values.request_id));
            pending=null;persist();notice.textContent='Confirmado por el servidor.';
            state=response.preparation??response; editor.replaceChildren();render();
            if(response.departure_id)openDeparture?.(response.departure_id);
            return true;
        } catch(e) {
            notice.textContent=`${e.message} La captura se conserva. Reintenta la misma operación para consultar su resultado.`;
            // A rejected request has no effect. A transport error retains its UUID until resolved.
            if([403,404,409,422].includes(e.status)) {pending.rejected=true;persist();}
            return false;
        } finally {busy=false;host.removeAttribute('aria-busy');if(!disposed)render();}
    }
    function input(parent,label,type='text',value=''){const wrap=el('label',label),n=el('input');n.type=type;n.value=value;if(type==='number'){n.min='.001';n.step='.001';n.inputMode='decimal';}wrap.append(n);parent.append(wrap);return n;}
    function select(parent,label,options,value){const wrap=el('label',label),n=el('select');for(const [id,name]of options){const o=el('option',name);o.value=id;n.append(o);}if(value!=null)n.value=value;wrap.append(n);parent.append(wrap);return n;}
    function assignmentForm(product,requirement,old){
        editor.replaceChildren();const form=el('form',null,'erp-editor');editor.append(form);
        form.append(el('h3',`${old?'Editar asignación':'Asignar'} · ${product.name}`),el('p',`Evento #${eventId} · ${state.event.name} · ${product.sku||'Sin SKU'}`));
        if(product.image_url){const img=el('img');img.src=product.image_url;img.alt=product.name;img.width=96;form.append(img);}
        if(product.requires_asset_identity){form.append(el('p','Este equipo se identifica mediante el flujo de equipos existente. Abre «Equipos y preparación anterior».'));button('Cerrar',()=>editor.replaceChildren(),form);return;}
        const warehouse=select(form,'Almacén',state.locations.map(v=>[v.id,v.name]),old?.warehouse_id??state.locations[0]?.id);
        const target=select(form,'Destino explícito',[['','Producto adicional'],...state.requirements.filter(r=>!['cancelled'].includes(r.state)).map(r=>[r.id,`${r.name} · pendiente ${r.pending}`])],old?requirement.id:requirement?.id??'');target.disabled=!!old;
        const pres=select(form,'Presentación',[['','Unidad de inventario'],...product.presentations.map(v=>[v.id,v.name])],old?.presentation_id??product.identified_presentation_id);
        const q=input(form,`Cantidad física (${product.unit||'unidad de inventario'})`,'number',old?.quantity??'1');
        const coverage=input(form,'Cantidad del requerimiento que cubre (administrativa)','number',old?.covers_quantity??'1');
        const reason=input(form,'Observaciones (opcionales)','text',old?.reason??'');
        const refreshTarget=()=>{const r=state.requirements.find(r=>String(r.id)===target.value);coverage.closest('label').hidden=!target.value||!!r?.requires_validation;const substitution=!!r?.current_product_id&&r.current_product_id!==product.id||!!old&&old.product_id!==product.id;reason.closest('label').firstChild.textContent=!target.value?'Motivo del adicional':substitution?'Motivo de la sustitución autorizada':'Observaciones (opcionales)';};target.addEventListener('change',refreshTarget);refreshTarget();
        form.append(el('p',product.tracks_inventory?`Existencias verificadas: ${product.inventory_verified?'Sí':'No'} · físicas ${product.physical??'—'} · reservadas ${product.reserved??'—'} · disponibles ${product.available??'—'}. Se validan de nuevo al guardar.`:product.warning));
        const ack=input(form,'Reconozco que este producto no tiene disponibilidad verificada','checkbox');ack.closest('label').hidden=product.tracks_inventory;
        const override=input(form,'Solicitar autorización de reserva protegida','checkbox');
        const controls=el('div',null,'erp-tools');form.append(controls);
        const submit=button('Confirmar asignación',()=>form.requestSubmit(),controls,state.allowed_actions[old?'update_real':'allocate_real']);submit.type='button';button('Cancelar',()=>editor.replaceChildren(),controls);
        const draftKey=key+':assignment';
        const saveDraft=()=>localStorage.setItem(draftKey,JSON.stringify({eventId,product_id:product.id,requirement_id:target.value,quantity:q.value,covers_quantity:coverage.value,reason:reason.value,presentation_id:pres.value,warehouse_location_id:warehouse.value}));
        form.oninput=saveDraft;
        try { const draft=JSON.parse(localStorage.getItem(draftKey)||'null');if(draft?.product_id===product.id&&!old){q.value=draft.quantity;coverage.value=draft.covers_quantity;reason.value=draft.reason;target.value=draft.requirement_id;pres.value=draft.presentation_id;warehouse.value=draft.warehouse_location_id;} }catch{}
        refreshTarget();
        form.onsubmit=async e=>{e.preventDefault();saveDraft();if(!form.reportValidity())return;const ok=await send(old?'update_real':'allocate_real',{product_id:product.id,presentation_id:pres.value?Number(pres.value):null,warehouse_location_id:Number(warehouse.value),requirement_id:target.value?Number(target.value):null,quantity:q.value.replace(',','.'),covers_quantity:target.value&&!state.requirements.find(r=>String(r.id)===target.value)?.requires_validation?coverage.value.replace(',','.'):null,reason:reason.value,unverified_inventory_acknowledged:ack.checked,override_protection:override.checked,...(old?{allocation_id:old.id}:{})});if(ok)localStorage.removeItem(draftKey);};
        editor.scrollIntoView({block:'nearest',behavior:'instant'});q.focus();
    }
    function searchProducts(requirement=null,old=null){
        editor.replaceChildren();const box=el('section',null,'erp-editor'),form=el('form'),results=el('div',null,'erp-results');editor.append(box);box.append(el('h3',old?'Cambiar producto o cantidad':requirement?`Asignar para ${requirement.name}`:'Identificar producto físico'),form,results);
        const warehouse=select(form,'Almacén',state.locations.map(v=>[v.id,v.name]),old?.warehouse_id),term=input(form,'Nombre, SKU, alias o código de lector','search'),mode=select(form,'Buscar por',[['q','Nombre / SKU / alias / familia / presentación'],['scan_code','Código QR o barras exacto']]);
        button('Buscar',()=>form.requestSubmit(),form);button('Cerrar',()=>editor.replaceChildren(),form);
        form.onsubmit=async e=>{e.preventDefault();const epoch=++searchEpoch;results.textContent='Buscando…';try{const v=unwrap(await api(`events/${eventId}/preparation/products?`+new URLSearchParams({warehouse_location_id:warehouse.value,[mode.value]:term.value})));if(disposed||epoch!==searchEpoch)return;results.replaceChildren();if(!v.products.length)results.append(el('p','Sin coincidencias. Verifica el código o busca por nombre.'));for(const product of v.products)button(`${product.name} · ${product.sku||'Sin SKU'} · ${product.tracks_inventory?`disponible ${product.available??'no verificado'}`:'Sin control de inventario'}`,()=>assignmentForm(product,requirement,old),results);}catch(error){results.textContent=error.message;}};
        term.focus(); if(old){term.value=old.sku||old.name;form.requestSubmit();}
    }
    function simple(action,label,values,quantity){editor.replaceChildren();const form=el('form',null,'erp-editor');editor.append(form);form.append(el('h3',label));const amount=quantity?input(form,'Cantidad física preparada','number',quantity):null,reason=input(form,'Motivo / observación');button('Confirmar',()=>form.requestSubmit(),form);button('Cancelar',()=>editor.replaceChildren(),form);form.onsubmit=async e=>{e.preventDefault();await send(action,{...values,reason:reason.value,...(amount?{quantity:amount.value.replace(',','.')}: {})});};}
    function validateRequirement(r){
        editor.replaceChildren();const form=el('form',null,'erp-editor');editor.append(form);form.append(el('h3',`Validar · ${r.name}`),el('p','Confirma expresamente que la selección actual satisface este requerimiento. Las unidades físicas no se convierten automáticamente en unidades comerciales.'));
        const reason=input(form,'Observaciones de la validación (opcional)');
        const empty=!r.assignments.some(a=>['reserved','picked','dispatched','returned','consumed'].includes(a.status));
        const noPhysical=empty&&state.allowed_actions.validate_without_products?input(form,'Autorizo que este requerimiento no necesita productos físicos (requiere justificación)','checkbox'):null;
        button('Confirmar validación',()=>form.requestSubmit(),form);button('Cancelar',()=>editor.replaceChildren(),form);
        form.onsubmit=async e=>{e.preventDefault();await send('validate_real',{requirement_id:r.id,no_physical_products:noPhysical?.checked??false,reason:reason.value});};
    }
    function customRequirement(){
        editor.replaceChildren();const form=el('form',null,'erp-editor');editor.append(form);form.append(el('h3','Requerimiento particular del evento'),el('p','Esta necesidad no modifica el paquete ni el precio contratado. Su cumplimiento requiere validación administrativa.'));
        const label=input(form,'Nombre del requerimiento'),description=input(form,'Descripción / criterios'),quantity=input(form,'Cantidad comercial (opcional)','number'),unit=input(form,'Unidad comercial');
        button('Agregar requerimiento',()=>form.requestSubmit(),form);button('Cancelar',()=>editor.replaceChildren(),form);
        form.onsubmit=async e=>{e.preventDefault();await send('add_requirement_real',{label:label.value,description:description.value,commercial_quantity:quantity.value||null,commercial_unit:unit.value||null});};
    }
    function render(){
        if(disposed||!state)return;
        title.replaceChildren(el('h2',`Preparación real · ${state.event.name}`),el('small',`Evento #${eventId} · ${preparationDate(state.event.date)} · Técnico: ${state.event.technician||'Por asignar'}`));
        status.textContent=`${actualStates[state.state]||state.state} · ${state.summary.ready}/${state.summary.total} partidas preparadas · ${state.summary.pending} pendientes · ${state.summary.incidents} incidencias`;
        actions.replaceChildren();filters.replaceChildren();
        if((state.contracted_services||[]).length){const services=el('details');services.append(el('summary','Servicios contratados'));for(const p of state.contracted_services)services.append(el('p',`${p.name} · versión ${p.version??'anterior sin acreditar'} · cantidad ${p.quantity}`));title.append(services);}
        const more=el('details',null,'erp-more'),moreTools=el('nav',null,'erp-tools');more.append(el('summary','Más acciones'),moreTools);actions.append(more);more.addEventListener('keydown',e=>{if(e.key==='Escape'){more.open=false;more.querySelector('summary').focus();}});
        button('Actualizar',refresh,moreTools);button('Exportar comparación',()=>{const fields=['original','required','real','presentation','warehouse','kind','assigned','covers','reserved','prepared','delivered','received','consumed','returned','damaged','lost','pending_reconciliation','status'];const escape=value=>{let text=String(value??'');if(/^[=+\-@\t\r\n]/.test(text))text="'"+text;return '"'+text.replaceAll('"','""')+'"';};const lines=[fields,...state.requirements.flatMap(r=>(r.assignments.length?r.assignments:[{}]).map(a=>[r.name,r.required,a.name,a.presentation,a.warehouse,a.kind,a.quantity,a.covers_quantity,a.reserved,a.prepared,a.delivered,a.received,a.consumed,a.returned,a.damaged,a.lost,a.pending_reconciliation,a.status]))];const url=URL.createObjectURL(new Blob(['\ufeff'+lines.map(row=>row.map(escape).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'}));const link=el('a');link.href=url;link.download='preparacion-evento-'+eventId+'.csv';link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);},moreTools);button('Escanear / buscar producto',()=>searchProducts(),actions,state.allowed_actions.allocate_real);
        button('+ Producto adicional',()=>searchProducts(),actions,state.allowed_actions.extras&&state.allowed_actions.allocate_real);if(state.allowed_actions.add_requirement_real)button('+ Requerimiento del evento',customRequirement,moreTools);
        if(state.allowed_actions.ready_real)button('Marcar listo',()=>send('ready_real',{}),moreTools,state.summary.total>0);
        if(state.allowed_actions.departure_real)button('Entrega y recepción',()=>send('departure_real',{}),moreTools);
        if(state.allowed_actions.reconcile_real)button('Conciliar y cerrar',()=>simple('reconcile_real','Confirmar conciliación definitiva',{}),moreTools,state.can_reconcile);
        if(pending){button('Recuperar mismo envío',()=>send(pending.action,pending.values,true));if(pending.rejected)button('Comparé el rechazo; corregir captura',async()=>{pending=null;persist();await refresh();});}
        for(const [v,label]of Object.entries({all:'Todos',pending:'Pendientes',prepared:'Preparados',substitution:'Sustituciones',additional:'Adicionales'})){const b=button(label,()=>{filter=v;render();},filters);b.setAttribute('aria-pressed',String(filter===v));}
        list.replaceChildren();
        const rows=state.requirements.filter(r=>actualMatches(r,filter,query.value));
        if(!rows.length)list.append(el('p','No hay partidas en este filtro.'));
        for(const r of rows){const card=el('article',null,'erp-requirement');list.append(card);card.append(el('h3',`${r.additional?'Adicional · ':''}${r.name}`),el('p',r.requires_validation?`Cantidad comercial: ${r.commercial_quantity??'Sin cantidad definida'} ${r.commercial_unit??''} · ${actualStates[r.state]||r.state}. El cumplimiento requiere validación expresa.`:`Original: ${r.original_quantity??'sin cantidad histórica comprobada'} · requeridos ${r.required} · cobertura ${r.assigned} · preparados ${r.prepared} · ${actualStates[r.state]||r.state}`));
            if(r.original.provenance.startsWith('existing_record'))card.append(el('small','Antecedente disponible al adoptar este flujo; no acredita el contrato original.'));
            const tools=el('nav',null,'erp-tools');card.append(tools);button('Asignar producto real',()=>searchProducts(r),tools,state.allowed_actions.allocate_real&&!['cancelled','delivered'].includes(r.state));
            if(r.requires_validation&&state.allowed_actions.validate_real&&!r.validation?.valid)button('Validar requerimiento',()=>validateRequirement(r),tools);
            if(r.validation?.valid)card.append(el('p',`Validación vigente · usuario #${r.validation.validated_by} · ${r.validation.at}`));
            if(state.allowed_actions.unavailable_real&&!r.assignments.some(a=>['reserved','picked','dispatched'].includes(a.status))) {button('No disponible',()=>simple('unavailable_real','Registrar faltante',{requirement_id:r.id,state:'unavailable'}),tools);button('Reactivar pendiente',()=>simple('unavailable_real','Reactivar partida',{requirement_id:r.id,state:'pending'}),tools);if(state.allowed_actions.cancel_requirement)button('Cancelar partida',()=>simple('unavailable_real','Cancelar partida con autorización',{requirement_id:r.id,state:'cancelled'}),tools);}
            for(const a of r.assignments){const line=el('section',null,'erp-assignment');card.append(line);line.append(el('strong',`${actualKinds[a.kind]||a.kind} · ${a.name}`),el('p',`${a.presentation} · ${a.sku||'Sin SKU'} · ${a.warehouse}`),el('p',`Asignados ${a.quantity} ${a.unit}${r.requires_validation?'':' · cubre '+a.covers_quantity+' del requerimiento'} · ${actualStates[a.status]||a.status}`),el('p',`Reserva ${a.reserved} · preparados ${a.prepared} · entregados ${a.delivered} · recibidos ${a.received} · consumo declarado ${a.consumed} · devueltos ${a.returned} · dañados ${a.damaged} · faltantes ${a.lost} · por conciliar ${a.pending_reconciliation}`));if(!a.tracks_inventory)line.append(el('strong','Sin control de inventario · disponibilidad no verificada'));if(a.reason)line.append(el('p',a.reason));
                const tools=el('nav',null,'erp-tools');line.append(tools);if(a.editable&&state.allowed_actions.update_real)button('Editar cantidad / producto',()=>searchProducts(r,a),tools);if(a.can_prepare&&state.allowed_actions.prepare_real)button('Preparar cantidad',()=>simple('prepare_real',`Confirmar preparación física · ${a.name}`,{allocation_id:a.id},a.quantity),tools);if(['reserved','picked'].includes(a.status)&&state.allowed_actions.release_real)button('Liberar con motivo',()=>simple('release_real','Liberar esta asignación sin borrar su historial',{allocation_id:a.id}),tools);
            }
        }
        history.replaceChildren(el('summary',`Historial · ${state.history.length} operaciones recientes`));for(const h of state.history)history.append(el('p',`${h.at} · ${h.actor||'Usuario registrado'} · ${h.action} · ${h.after.reason||''}`));
        if(!notice.textContent)notice.textContent=state.warning;
    }
    query.oninput=render;
    refresh().catch(e=>notice.textContent=e.message);
    return {refresh,dispose(){disposed=true;searchEpoch++;}};
}
