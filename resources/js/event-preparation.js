import {realPreparationWorkspace} from './event-real-preparation.js';
import {accessStorageContext} from './access-context.js';
import '../css/event-preparation.css';
import {eventDocumentActions} from './event-document-actions.js';
import {meaningfulPresentation, preparationQuantity as qty, preparationUnits, localDateInput, preparationDate} from './preparation-format.js';

const node = (tag, text, cls = '') => {
    const element = document.createElement(tag);
    if (text != null) element.textContent = text;
    element.className = cls;
    return element;
};
const states = {prepared:'Preparado',partial:'Parcial',missing:'Faltante',pending:'Pendiente',unassigned:'Por vincular',incident:'Por revisar'};
const stateOf = row => row.preparation_state || (row.status === 'ready' ? 'prepared' : row.status === 'unavailable' ? 'missing' : 'pending');
const filters = {all:'Todos',pending:'Pendientes',prepared:'Preparados',partial:'Parciales',missing:'Faltantes',review:'Por revisar'};
const matches = (row, filter) => filter === 'all' || (filter === 'pending' ? stateOf(row) !== 'prepared' : filter === 'review' ? ['unassigned','incident'].includes(stateOf(row)) : stateOf(row) === filter);

export function preparationWorkspace(ctx) {
    const {eventId, permissions, content, toolbar, api, button, form, field} = ctx;
    let actualWorkspace;
    let data = ctx.data, inventory = null, inventoryError = '', sheet = null, disposed = false;
    const timers = new Set(), cards = new Map(), groups = new Map();
    const path = `events/${eventId}/preparation`, filterKey = `psr:preparation:${ctx.userId}${accessStorageContext()}:${eventId}:filters`;
    const can = key => data.operations?.capture_permissions?.[key] !== false;
    const editable = () => data.mutable && permissions.has('events.preparation.edit');
    let selected = 'all', query = '';
    try { const saved = JSON.parse(localStorage.getItem(filterKey) || '{}'); query = saved.search || ''; selected = saved.filter || (saved.pending ? 'pending' : 'all'); } catch {}
    const link = (label, href, parent) => { const a = node('a', label, 'ep-link'); a.href = href; parent.append(a); return a; };
    const modal = (...args) => { document.getElementById('inventory-dialog').classList.add('ep-modal'); return form(...args); };
    toolbar.replaceChildren();
    const header = node('header', null, 'ep-compact-header'), identity = node('div'), metadata = node('p'), tools = node('nav', null, 'ep-header-tools');
    identity.append(node('small', `EVENTOS / PREPARACIÓN · PRE-${eventId}`), node('h2', data.event.client_name));
    identity.append(metadata); header.append(identity, tools); content.append(header);
    link('Hoja digital', `/events/${eventId}/technician-sheet`, tools);
    const docs = node('details', null, 'ep-context-menu'), docItems = node('div', null, 'ep-menu-content');
    docs.append(node('summary', 'Documentos'), docItems); tools.append(docs);
    link('Hoja digital del técnico', `/events/${eventId}/technician-sheet`, docItems);
    if (permissions.has('events.preparation.documents')) {
        for (const [kind,label] of [['preparation','PDF de preparación'],['technician','PDF del técnico']]) eventDocumentActions({api,parent:docItems,kind,resource:eventId,userId:ctx.userId,label});
        if (data.event.active_departure_id) eventDocumentActions({api,parent:docItems,kind:'consolidated',resource:data.event.active_departure_id,userId:ctx.userId,label:'Vale de entrega / salida'});
    }
    if (permissions.has('events.preparation.history')) link('Historial de revisiones', `/events/${eventId}/technician-sheet#history`, docItems);
    if(!data.requirements.length&&editable()) button('Cargar artículos del evento',()=>modal('Cargar artículos del evento',[],(_,__,key)=>api(`events/${eventId}/requirements/snapshot`,'POST',{},key)),tools);
    const assign = () => {
        const ops = data.operations;
        const options = (ops.assigned_technicians || []).map(person => [person.id,person.name]);
        if(ops.responsible_id&&!options.some(([id])=>id===ops.responsible_id)) options.unshift([ops.responsible_id,ops.responsible_name]);
        modal('Responsable y horario', [field('technician_id','Técnico responsable','select',{optional:true,options:options.length ? options : ctx.technicianOptions || []}),field('planned_departure_at','Salida prevista','datetime-local',{optional:true}),field('expected_return_at','Regreso previsto','datetime-local',{optional:true})],
            (values,_,key) => api(path+'/assign','POST',{...values,technician_id:values.technician_id || null,request_id:key,expected_version:data.operations.version},key),
            {technician_id:ops.responsible_id || (options.length === 1 ? options[0][0] : ''),planned_departure_at:localDateInput(ops.planned_departure_at),expected_return_at:localDateInput(ops.expected_return_at)});
    };
    if (data.operations?.allowed_actions.assign) button('Responsable', assign, tools);
    const indicators = node('section', null, 'ep-status-strip'); indicators.setAttribute('aria-label','Estados independientes'); content.append(indicators);
    const issues = node('details', null, 'ep-issues'), issueSummary = node('summary'), issueItems = node('ul');
    issues.append(issueSummary,issueItems); content.append(issues);
    const controls = node('section', null, 'ep-checklist-controls'), search = node('input'), chips = node('div', null, 'ep-filter-chips');
    search.type = 'search'; search.placeholder = 'Buscar artículo o presentación'; search.value = query; search.setAttribute('aria-label','Buscar partida');
    controls.append(search,chips); content.append(controls);
    const list = node('section',null,'ep-requirements ep-compact-list'); list.setAttribute('aria-label','Checklist de preparación'); content.append(list);
    const empty = node('p','No hay partidas que coincidan.','ep-empty'); list.append(empty);
    const footer = node('footer',null,'ep-operation-bar'), syncLabel = node('span','Guardado automático activo','ep-sync'); syncLabel.setAttribute('role','status');
    if (data.operations?.allowed_actions.add_material) button('+ Agregar artículo',()=>modal('Agregar artículo',[field('product_id','Artículo','catalog-autocomplete'),field('quantity','Cantidad','number',{min:.001}),field('scope','Uso','select',{string:true,options:(data.operations.material_scopes||['event']).map(scope=>[scope,scope==='departure'?'Compartido por la salida':'Este evento'])}),field('reason','Motivo','select',{string:true,options:[['technician_request','Solicitud del técnico'],['particular','Particular'],['replacement','Reposición'],['authorized_change','Cambio autorizado'],['complement','Complemento'],['other','Otro']]}),field('notes','Observación','textarea',{optional:true})],(values,_,key)=>api(path+'/extra','POST',{...values,request_id:key,expected_version:data.operations.version},key)),footer);
    footer.append(syncLabel);
    let finish;
    if (data.operations?.allowed_actions.complete) {
        finish = button('Finalizar preparación',()=>modal('Finalizar preparación física',[],(_,__,key)=>api(path+'/finalize','POST',{request_id:key,expected_version:data.operations.version},key)),footer);
        finish.classList.add('ep-confirm-button');
    }
    content.append(footer);
    const closeMenus = event => {if(event.key==='Escape'){const menu=content.querySelector('.ep-context-menu[open]');if(menu){menu.open=false;menu.querySelector('summary').focus();event.stopPropagation();}}};
    content.addEventListener('keydown',closeMenus);
    const filterButtons = new Map();
    for (const [key,label] of Object.entries(filters)) {
        const chip = button(label,()=>{ selected=key; applyFilters(); },chips); filterButtons.set(key,chip);
    }
    search.addEventListener('input',()=>{query=search.value;applyFilters();});
    function applyFilters() {
        localStorage.setItem(filterKey,JSON.stringify({search:query,filter:selected}));
        let visible = 0;
        for (const row of data.requirements) {
            const card = cards.get(row.id);
            card.hidden = !matches(row,selected) || !`${row.name} ${meaningfulPresentation(row.unit)} ${row.prepared_name || ''}`.toLocaleLowerCase('es').includes(query.toLocaleLowerCase('es'));
            if (!card.hidden) visible++;
        }
        for (const [key,chip] of filterButtons) { chip.textContent=`${filters[key]} ${data.requirements.filter(row=>matches(row,key)).length}`;chip.setAttribute('aria-pressed',String(selected===key)); }
        for (const [category,group] of groups) {
            const rows = data.requirements.filter(row=>(row.category||'Artículos')===category);
            group.querySelector('summary').textContent=`${category} · ${rows.filter(row=>stateOf(row)==='prepared').length}/${rows.length}`;
            group.hidden=rows.every(row=>cards.get(row.id).hidden);
        }
        empty.hidden=visible>0;
    }
    function inventoryFor(row) { return inventory?.requirements?.find(item=>item.id===row.id)?.inventory; }
    function refreshSummary() {
        metadata.textContent = `${preparationDate(data.event.event_date || data.event.date)} · ${data.operations?.responsible_name || 'Responsable pendiente'} · Salida ${preparationDate(data.operations?.planned_departure_at,true)}`;
        indicators.replaceChildren();
        const status = (label,value) => {const item=node('div');item.append(node('small',label),node('strong',value));indicators.append(item);return item;};
        const progress=status('Preparación física',`${data.summary.ready}/${data.summary.total} completas`),bar=node('progress');bar.max=100;bar.value=data.summary.percent;bar.setAttribute('aria-label','Avance físico');progress.append(bar);
        const stockPending=inventory?.requirements?.filter(row=>!row.inventory || row.inventory.code!=='available').length;
        status('Inventario',inventoryError?'No disponible':!inventory?'Consultando…':stockPending?`${stockPending} por revisar`:'Disponibilidad verificada');
        status('Responsable',data.operations?.responsible_id?'Confirmado':((data.operations?.assigned_technicians||[]).length ? 'Equipo asignado · confirmar' : 'Sin confirmar'));
        status('Salida',sheet?.departure ? ({draft:'Borrador',preparing:'En preparación',pending_confirmation:'Pendiente de confirmar',released:'En campo',closed:'Cerrada',cancelled:'Cancelada'}[sheet.departure.status]||'Registrada') : data.event.active_departure_id?'Registrada':'Sin salida registrada');
        if(data.event.active_departure_id) {link('Abrir salida',`/panel/events/operations?departure_id=${data.event.active_departure_id}`,indicators.lastChild);status('Revisión del técnico',sheet?.sheet ? ({validated:'Validada',differences:'Con diferencias',requires_review:'Nueva revisión',reviewing:'En revisión'}[sheet.sheet.status]||'Pendiente'):'Consultando…');}
        const pending = [];
        if(!data.operations?.responsible_id) pending.push({title:'Responsable por confirmar',description:(data.operations?.assigned_technicians||[]).length?'Hay personal asignado al evento; confirma quién será responsable.':'Asigna un técnico responsable.',action:data.operations?.allowed_actions.assign?assign:null,label:'Asignar'});
        if(!data.operations?.planned_departure_at) pending.push({title:'Hora de salida pendiente',description:'Registra el horario previsto.',action:data.operations?.allowed_actions.assign?assign:null,label:'Registrar hora'});
        for(const row of data.requirements) {
            if(['unassigned','incident'].includes(stateOf(row))) pending.push({title:row.name,description:row.preparation_block_reason||row.assignment_reason||'Revisar preparación.',action:()=>{selected='all';query='';search.value='';applyFilters();groups.get(row.category||'Artículos').open=true;cards.get(row.id).scrollIntoView({block:'center'});cards.get(row.id).focus();},label:'Revisar partida'});
            const stock=inventoryFor(row);
            if(inventory&&(!stock||stock.code!=='available')) pending.push({title:row.name,description:stock?.label || 'Sin referencia de inventario. La preparación física puede continuar.',action:()=>showStock(row),label:({adjustment_pending:'Consultar solicitud',unknown:'Registrar conteo físico',reserved:'Consultar apartados',insufficient:'Revisar diferencia',zero:'Revisar diferencia'}[stock?.code] || (!stock?'Vincular artículo':'Consultar detalle'))});
        }
        if(inventoryError) pending.push({title:'Inventario sin consultar',description:inventoryError,action:refreshInventory,label:'Reintentar consulta'});
        issueSummary.textContent=pending.length?`${pending.length} pendientes operativos`:'Sin pendientes operativos detectados';
        issueItems.replaceChildren();
        for(const issue of pending) {const li=node('li');li.append(node('span','Por revisar','ep-issue-level'),node('strong',issue.title),node('span',issue.description));if(issue.action) button(issue.label,issue.action,li);issueItems.append(li);}
        if(finish) {finish.disabled=!data.summary.total||data.summary.pending>0;finish.title=finish.disabled?'Completa las partidas físicas pendientes.':'Los pendientes de inventario se conservan como advertencias.';}
    }
    function inventoryAction(row) {
        const stock=inventoryFor(row);
        return ({adjustment_pending:'Consultar solicitud',unknown:'Registrar conteo físico',reserved:'Consultar apartados',insufficient:'Revisar diferencia',zero:'Revisar diferencia'}[stock?.code] || (!row.product_id?'Vincular artículo':'Consultar detalle'));
    }
    async function refreshInventory() {
        try {inventory= (await api(path)).overview;inventoryError='';}catch(error){inventoryError=error.message;}
        if(disposed)return;
        refreshSummary();
        for(const row of data.requirements){ const badge=cards.get(row.id)?.querySelector('[data-inventory]');if(badge)badge.textContent=inventoryFor(row)?.label||'Sin referencia de inventario';const action=cards.get(row.id)?.querySelector('[data-inventory-action]');if(action)action.textContent=inventoryAction(row); }
    }
    async function showStock(row) {
        let options;
        try { options=await api(`${path}/items/${row.id}/options`); }
        catch(error) {
            modal('Solicitar intervención de inventario',[field('reason','Motivo','text')],(values,_,key)=>api(`${path}/items/${row.id}/inventory`,'POST',{...values,action:'intervention',request_id:key},key),{reason:'No fue posible consultar inventario: '+error.message});
            return;
        }
        modal(`Existencias · ${row.name}`,[],async()=>({}));
        const host=document.getElementById('inventory-dialog-content'),body=node('section');host.querySelector('form').remove();
        const detail=options.resolution;
        if(!detail) {body.append(node('p','Solicita la intervención de una persona autorizada.'));host.append(body);return;}
        body.append(node('h3',detail.state.label));
        const dl=node('dl',null,'grid grid-cols-2 gap-3');
        for(const [label,value] of [['Artículo',detail.name],['Unidad',meaningfulPresentation(detail.unit)],['Tipo',detail.type_label],['Almacén',detail.warehouse.name],['Existencia física',detail.physical],['Reservada',detail.reserved],['Disponible',detail.available],['Requerido',detail.required],['Preparado',detail.prepared],['Diferencia',detail.difference],['Último movimiento',detail.last_movement?`#${detail.last_movement.id} · ${qty(detail.last_movement.quantity)} ${meaningfulPresentation(detail.unit)} · ${preparationDate(detail.last_movement.created_at)}`:'Sin movimientos registrados'],['Última actualización',detail.updated_at?preparationDate(detail.updated_at):'Sin actualización registrada']]) {dl.append(node('dt',label),node('dd',value==null?'Sin verificar':typeof value==='number'||/^-?\d+(?:\.\d+)?$/.test(String(value))?qty(value):String(value)));}
        body.append(dl);
        if(detail.actions.count) button('Registrar conteo físico',()=>modal('Conteo físico total del almacén',[field('warehouse','Almacén','text',{readonly:true}),field('quantity','Existencia física total real (no la cantidad del evento)','number',{min:0}),field('reason','Motivo','text'),field('notes','Observaciones','textarea',{optional:true})],async(values,_,key)=>{const result=await api(`${path}/items/${row.id}/inventory`,'POST',{...values,action:'count',product_id:detail.product_id,expected_physical:detail.physical,request_id:key},key);await refreshInventory();return result;},{warehouse:detail.warehouse.name,reason:`Conteo físico para preparación del evento #${eventId}`}),body);
        if(detail.actions.link) {
            const search=node('input');search.type='search';search.placeholder='Buscar referencia compatible';search.setAttribute('aria-label','Buscar referencia compatible');body.append(search);
            const candidates=node('div');body.append(candidates);
            const render=()=>{candidates.replaceChildren();for(const product of options.products.filter(p=>p.compatible && `${p.name} ${p.sku||''} ${p.product_id} ${p.search_terms||''}`.toLowerCase().includes(search.value.toLowerCase()))) button(`${product.name} · ${product.sku||'Sin SKU'}`,()=>modal('Vincular solo este requerimiento',[field('reason','Motivo','text')],async(values,_,key)=>{const result=await api(`${path}/items/${row.id}/inventory`,'POST',{...values,action:'link',product_id:product.product_id,request_id:key},key);await refreshInventory();return result;}),candidates);};search.oninput=render;render();
        }
        for(const reservation of detail.reservations) body.append(node('p',`Apartado en evento #${reservation.event_id}: ${qty(reservation.quantity)}`));
        if(detail.actions.approve) button('Autorizar conteo',()=>modal(`Autorizar conteo físico total: ${qty(detail.pending_request.quantity)}`,[field('reason','Motivo de autorización','text')],async(values,_,key)=>{const result=await api(`${path}/items/${row.id}/inventory`,'POST',{...values,action:'approve',adjustment_id:detail.pending_request.id,version:detail.pending_request.version,request_id:key},key);await refreshInventory();return result;}),body);
        if(detail.actions.approve) button('Rechazar solicitud',()=>modal('Rechazar solicitud de conteo',[field('reason','Motivo','text')],async(values,_,key)=>{const result=await api(`${path}/items/${row.id}/inventory`,'POST',{...values,action:'reject',adjustment_id:detail.pending_request.id,version:detail.pending_request.version,request_id:key},key);await refreshInventory();return result;}),body);
        if(detail.pending_request) body.append(node('p',`Conteo físico total propuesto: ${qty(detail.pending_request.quantity)}`));
        if(detail.pending_request) link(`Consultar solicitud #${detail.pending_request.id}`,'/inventory/adjustment-requests',body);
        if(detail.actions.create_product) {const create=link('Registrar artículo en catálogo','/settings/products',body);create.target='_blank';create.rel='noopener';}
        if(detail.actions.create_equipment) {const create=link('Registrar o configurar equipo','/settings/equipments',body);create.target='_blank';create.rel='noopener';}
        if(!detail.actions.count&&!detail.actions.link) body.append(node('p','Para resolver este pendiente solicita intervención al responsable del almacén.'));
        button('Solicitar intervención',()=>modal('Solicitar revisión de inventario',[field('reason','Motivo','text')],(values,_,key)=>api(`${path}/items/${row.id}/inventory`,'POST',{...values,action:'intervention',request_id:key},key)),body);
        button('Actualizar consulta',()=>showStock(row),body);
        host.append(body);
    }
    function menuFor(card) {
        const menu=node('details',null,'ep-context-menu ep-row-menu'),actions=node('div',null,'ep-menu-content');
        const title=node('summary','⋯'); title.setAttribute('aria-label','Acciones de '+card.dataset.name);menu.append(title,actions);card.append(menu);return actions;
    }
    function createRow(row) {
        const card=node('article',null,'ep-requirement ep-checklist-row'),state=stateOf(row);
        card.id=`ep-requirement-${row.id}`;card.dataset.requirementId=row.id;card.dataset.preparationState=state;card.dataset.status=row.status;card.dataset.name=row.name;card.tabIndex=-1;
        const icon=node('button',state==='prepared'?'✓':row.tracks_individual_assets?'▣':'○','ep-check');icon.type='button';icon.setAttribute('aria-label',(state==='prepared'?'Preparado: ':'Preparar: ')+row.name);icon.setAttribute('aria-pressed',String(state==='prepared'));card.append(icon);
        const description=node('div',null,'ep-row-name'),name=node('h3',row.name),details=node('p');
        const presentation=meaningfulPresentation(row.unit);details.append(node('span',presentation));
        const badge=node('span',inventoryFor(row)?.label||'Existencia sin consultar','ep-inventory-label');badge.dataset.inventory='';details.append(badge);
        description.append(name,details);card.append(description);
        const quantityBox=node('div',null,'ep-row-quantity');quantityBox.append(node('strong',`${qty(row.prepared_quantity)} / ${preparationUnits(row.quantity,row.unit)}`),node('small',states[state]));card.append(quantityBox);
        const actions=menuFor(card),errors=node('p','','ep-row-error');errors.setAttribute('role','alert');card.append(errors);cards.set(row.id,card);
        const localKey=`psr:preparation:${ctx.userId}${accessStorageContext()}:${eventId}:line:${row.id}`;
        let saved={};try{saved=JSON.parse(localStorage.getItem(localKey)||'{}');}catch{}
        let busy=false,pending=saved.pending||null,key=saved.key||crypto.randomUUID();
        const persist=()=>localStorage.setItem(localKey,JSON.stringify({...saved,pending,key}));
        const save=async(status,quantity,extra={})=>{
            if(busy||disposed)return;
            if(pending&&(pending.status!==status||(quantity!==undefined&&String(pending.quantity)!==String(quantity)))) {errors.textContent='Resuelve el envío pendiente antes de cambiar la captura.';return;}
            busy=true;syncLabel.textContent='Guardando…';
            pending??={status,expected_fingerprint:row.expected_fingerprint,notes:saved.notes??row.notes??'',...(row.prepared_product_id?{product_id:row.prepared_product_id}:{}),...(row.selected_asset_ids?.length?{asset_ids:row.selected_asset_ids}:{}),...(quantity!==undefined?{quantity}:{}),...extra};persist();
            const active=document.activeElement,focus=card.contains(active),quantityFocus=active?.hasAttribute('data-prepared-quantity');
            card.querySelectorAll('button,input').forEach(input=>input.disabled=true);
            try {
                const result=await api(`${path}/items/${row.id}`,'POST',pending,key);
                if(disposed)return;
                localStorage.removeItem(localKey);data=result;
                const next=createRow(data.requirements.find(r=>r.id===row.id));card.replaceWith(next);refreshSummary();applyFilters();syncLabel.textContent='Todos los cambios guardados';
                if(focus&&(document.activeElement===document.body||document.activeElement===active)) (quantityFocus?next.querySelector('[data-prepared-quantity]')||next:next).focus({preventScroll:true});
            } catch(error) {
                errors.textContent=error.message;syncLabel.textContent='Guardado pendiente';busy=false;
                if([403,404].includes(error.status)){localStorage.removeItem(localKey);return;}
                if([409,422].includes(error.status)){saved.conflict=true;persist();button('Actualizar para comparar',ctx.load,errors);}
                else button('Reintentar el mismo envío',()=>save(pending.status,pending.quantity),errors);
                card.querySelectorAll('button,input').forEach(input=>input.disabled=false);
            }
        };
        const editNotes=()=>{if(!editable()||!can('notes')){modal(`Observaciones · ${row.name}`,[],async()=>({}));document.querySelector('#inventory-dialog-content form').replaceWith(node('p',row.notes||'Sin observaciones'));return;}return modal(`Observaciones · ${row.name}`,[field('notes','Observaciones','textarea',{optional:true,readonly:!editable()||!can('notes')})],(values,_,requestKey)=>api(`${path}/items/${row.id}`,'POST',{status:row.status,expected_fingerprint:row.expected_fingerprint,notes:values.notes||'',...(row.prepared_product_id?{product_id:row.prepared_product_id}:{}),...(row.status==='ready'?{quantity:row.prepared_quantity,asset_ids:row.selected_asset_ids||[]}: {})},requestKey),{notes:row.notes||''});};
        if(row.notes){const note=button('✎',editNotes,description);note.classList.add('ep-note-icon');note.setAttribute('aria-label','Ver observaciones de '+row.name);}
        if(can('availability')) {const action=button(inventoryAction(row),()=>showStock(row).catch(error=>errors.textContent=error.message),actions);action.dataset.inventoryAction='';}
        if(!editable()) {icon.disabled=true;return card;}
        const selectIdentity=async()=>{
            if(pending){errors.textContent='Resuelve el guardado pendiente antes de seleccionar.';return;}
            try {
                const options=await api(`${path}/items/${row.id}/options`),products=options.products.filter(product=>product.compatible);
                if(!row.product_id&&!row.legacy_equipment_id&&!products.length){errors.textContent='No hay referencias compatibles. Solicita revisión o registra un faltante.';return;}
                modal(`Preparar ${row.name}`,[...(!row.product_id&&!row.legacy_equipment_id?[field('product_id','Referencia compatible','select',{options:products.map(product=>[product.product_id,product.name])})]:[]),field('quantity','Cantidad preparada','number',{min:.001}),...(row.tracks_individual_assets?[field('asset_codes','Códigos de activos (uno por línea)','textarea')]:[]),...(can('notes')?[field('notes','Observación','textarea',{optional:true})]:[])],(values,_,requestKey)=>api(`${path}/items/${row.id}`,'POST',{status:'ready',expected_fingerprint:row.expected_fingerprint,...values,...(row.product_id?{product_id:row.product_id}:{}),...(values.asset_codes?{asset_codes:values.asset_codes.split(/[\n,]+/).map(s=>s.trim()).filter(Boolean)}:{})},requestKey),{quantity:row.prepared_quantity||row.quantity,notes:row.notes||'',asset_codes:(row.prepared_assets||[]).map(asset=>asset.code).join('\n')});
                const host=document.getElementById('inventory-dialog-content');
                for(const asset of options.assets)button(`Seleccionar ${asset.code}`,()=>{const input=host.querySelector('[name=asset_codes]');if(input)input.value=[...new Set([...input.value.split('\n').filter(Boolean),asset.code])].join('\n');},host);
            }catch(error){errors.textContent=error.message;}
        };
        const ready=()=>row.tracks_individual_assets?selectIdentity():save('ready',String(row.quantity));
        icon.disabled=(row.tracks_individual_assets&&!can('equipment'))||!can('quantities')||row.can_prepare===false||state==='prepared';icon.addEventListener('click',ready);icon.dataset.epReady='';
        if(row.can_prepare===false){icon.disabled=true;const assignButton=button('Vincular referencia',selectIdentity,description);assignButton.disabled=!can('equipment');}
        if(row.tracks_individual_assets&&state!=='prepared'){const identityButton=button('Seleccionar unidades',selectIdentity,description);identityButton.disabled=!can('equipment')||!can('quantities');}
        if(state!=='prepared'&&Number(row.quantity)>1&&!row.tracks_individual_assets&&row.can_prepare!==false){
            const counter=node('div',null,'ep-stepper'),input=node('input');input.type='number';input.min='0';input.step='0.001';input.value=saved.quantity??(row.prepared_quantity==null?'':qty(row.prepared_quantity));input.dataset.preparedQuantity=row.id;input.setAttribute('aria-label','Cantidad preparada de '+row.name);input.disabled=!can('quantities');
            const capture=()=>{if(!/^\d+(?:\.\d{1,3})?$/.test(input.value)){errors.textContent='Usa una cantidad positiva con hasta tres decimales.';return;}save(Number(input.value)>0?'ready':'pending',Number(input.value)>0?input.value:undefined);};
            let timer;input.addEventListener('input',()=>{saved.quantity=input.value;persist();clearTimeout(timer);timer=setTimeout(capture,650);timers.add(timer);});
            for(const [label,delta] of [['−',-1],['+',1]]){const control=button(label,()=>{clearTimeout(timer);input.value=qty(Math.max(0,Number(input.value||0)+delta));capture();},counter);control.disabled=!can('quantities');control.setAttribute('aria-label',(delta>0?'Aumentar':'Reducir')+' cantidad de '+row.name);if(delta===-1)counter.append(input);}
            quantityBox.append(counter);
        }
        if(can('quantities'))button(state==='prepared'?'Editar cantidad':'Completar cantidad',selectIdentity,actions);
        if(can('notes'))button('Observaciones',editNotes,actions);
        if(can('shortages')&&row.status!=='unavailable'){const missing=button('Registrar faltante',()=>save('unavailable'),actions);missing.dataset.epUnavailable='';}
        if(can('equipment')){const replace=button('Cambiar producto',()=>modal(`Sustituir ${row.name}`,[field('product_id','Producto preparado','catalog-autocomplete'),field('quantity','Cantidad preparada','number',{min:.001})],(values,_,requestKey)=>api(`${path}/items/${row.id}`,'POST',{...values,status:'ready',expected_fingerprint:row.expected_fingerprint},requestKey),{quantity:row.quantity}),actions);replace.dataset.epReplace='';}
        if(can('quantities')&&row.status!=='pending')button('Marcar pendiente',()=>save('pending'),actions);
        if(row.preparation_block_reason)errors.textContent=row.preparation_block_reason;
        if(saved.quantity!==undefined||pending){errors.textContent=saved.conflict?'Hay una captura en conflicto. Compara con el servidor.':'Captura local recuperada, pendiente de guardar.';button('Reintentar captura conservada',()=>pending?save(pending.status,pending.quantity):save('ready',saved.quantity),errors);if(saved.conflict)button('Comparé; corregir captura',()=>{pending=null;key=crypto.randomUUID();saved.conflict=false;persist();},errors);}
        return card;
    }
    for(const row of data.requirements){
        const category=row.category||'Artículos';
        if(!groups.has(category)){const group=node('details',null,'ep-category');group.open=true;group.append(node('summary'));groups.set(category,group);list.append(group);}
        groups.get(category).append(createRow(row));
    }
    refreshSummary();applyFilters();void refreshInventory();
    if(data.operations?.actual_products_enabled){
        const actual=node('section',null,'erp-workspace'),legacy=node('details',null,'ep-category');
        legacy.append(node('summary','Equipos identificados y preparación anterior'));
        for(const child of [...content.children])legacy.append(child);
        content.append(actual,legacy);
        actualWorkspace=realPreparationWorkspace({eventId,userId:ctx.userId,host:actual,api,openDeparture:id=>{localStorage.setItem(`psr:event-operation:${ctx.userId}:view`,JSON.stringify({view:'departure',id}));location.href='/panel/events/operations';}});
    }
    if(data.event.active_departure_id) api(`events/${eventId}/technician-sheet`).then(result=>{if(!disposed){sheet=result.data;refreshSummary();}}).catch(()=>{});
    return {get overview(){return data;},dispose(){disposed=true;actualWorkspace?.dispose();content.removeEventListener('keydown',closeMenus);for(const timer of timers)clearTimeout(timer);}};
}
