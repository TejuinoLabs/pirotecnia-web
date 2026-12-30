import {watchCatalogWidth} from './pos-layout.js';
import {createLiveSearch} from './live-search.js';
import {formatInventoryQuantity} from './inventory-quantity.js';
import {inventoryStockValue} from './inventory-stock.js';

const areas = [['polvorin','Polvorín'],['stand','Puestos'],['raw_material','Materia prima']];
const states = [['','Todas las existencias'],['available','Disponibles'],['low','Bajo mínimo'],['exhausted','Agotados'],['reserved','Con reservas'],['shortage','Con faltantes'],['unknown','Sin registro'],['partial','Registro parcial'],['reconciliation','Por conciliar']];
export function stockCell(row, key) {
    if (row.tracks_inventory === false || row.stock_registration === 'not_tracked') return 'No aplica';
    if (['physical_stock','available_stock'].includes(key) && row.stock_registration === 'unknown') return 'Sin registro';
    if (row[key] == null) return '—';
    const value = inventoryStockValue(row, key);
    return formatInventoryQuantity(value);
}
export function stockRegistrationLabel(row) {
    if (row.tracks_inventory === false || row.stock_registration === 'not_tracked') return 'No aplica';
    return {registered:'Registrado',unknown:'Sin registro',partial:'Parcial'}[row.stock_registration] || 'Sin información';
}
const node=(tag,text,cls='')=>{const e=document.createElement(tag);if(text!=null)e.textContent=text;e.className=cls;return e;};
const locationArea=l=>l.type==='stand'?'stand':l.inventory_area;

export async function inventoryWorkspace({api,host,toolbar,catalogs,userId,locationRequired=false,permissions,onInspect,onCount,onMinimum,onProduct}) {
    const initial=new URLSearchParams(location.search), locations=(catalogs.inventory_locations||[]).filter(l=>['warehouse','stand'].includes(l.type));
    const filters={q:initial.get('q')||'',inventory_area:areas.some(([k])=>k===initial.get('inventory_area'))?initial.get('inventory_area'):locationArea(locations[0]||{})||'polvorin',location_id:initial.get('location_id')||'',stock_state:states.some(([k])=>k===initial.get('stock_state'))?initial.get('stock_state'):'',page:initial.get('page')||'1'};
    let data=null, busy=false, stale=false, density='compact', errorMessage='';
    const preferenceKey='psr:inventory-table:v1:'+userId;
    try { const p=JSON.parse(localStorage.getItem(preferenceKey));if(['compact','comfortable','accessible'].includes(p?.density))density=p.density; } catch {}
    host.classList.add('iw-stock');host.dataset.density=density;
    const chips=node('div',null,'pc-active-filters'),status=node('p','','iw-status'),tableHost=node('div'),footer=node('nav',null,'pc-pagination');
    status.setAttribute('role','status');footer.setAttribute('aria-label','Paginación de existencias');
    toolbar.className='pc-toolbar iw-stock-toolbar';host.replaceChildren(toolbar,chips,status,tableHost,footer);
    const button=(text,action,parent)=>{const b=node('button',text,'pc-button');b.type='button';b.addEventListener('click',async()=>{b.disabled=true;try{await action();}catch(e){status.textContent=e.message;}finally{b.disabled=busy||stale;}});parent.append(b);return b;};
    const label=(text,input,parent)=>{const l=node('label',null,'pc-filter');l.append(node('span',text),input);parent.append(l);return input;};
    const search=node('input');search.type='search';search.maxLength=255;search.value=filters.q;search.placeholder='Buscar producto o SKU';label('Buscar producto o SKU',search,toolbar).parentElement.classList.add('pc-search');
    const makeSelect=(text,entries,parent)=>{const s=node('select');for(const [value,title]of entries){const o=node('option',title);o.value=value;s.append(o);}label(text,s,parent);return s;};
    const availableAreas=locationRequired?areas.filter(([key])=>locations.some(l=>locationArea(l)===key)):areas;
    const area=makeSelect('Área de inventario',availableAreas,toolbar);if(!availableAreas.some(([key])=>key===filters.inventory_area))filters.inventory_area=availableAreas[0]?.[0]||'polvorin';area.value=filters.inventory_area;
    const settings=node('details',null,'pc-menu iw-filters');settings.append(node('summary','Filtros'));const panel=node('div',null,'pc-popover pc-filter-fields');settings.append(panel);toolbar.append(settings);
    const state=makeSelect('Existencias',states,panel);state.value=filters.stock_state;
    const place=makeSelect('Ubicación',[],panel);
    const refreshPlaces=()=>{place.replaceChildren();for(const l of [...(locationRequired?[]:[{id:'',name:'Todas las ubicaciones del área'}]),...locations.filter(l=>locationArea(l)===filters.inventory_area)]){const o=node('option',l.name);o.value=l.id;place.append(o);}if(![...place.options].some(o=>o.value===filters.location_id))filters.location_id=locationRequired?(place.options[0]?.value||''):'';place.value=filters.location_id;};refreshPlaces();
    const size=makeSelect('Densidad',[['compact','Compacta'],['comfortable','Cómoda'],['accessible','Accesible']],toolbar);size.value=density;
    const query=()=>new URLSearchParams(Object.entries(filters).filter(([,v])=>v!=='')).toString();
    const setBusy=value=>{busy=value;host.setAttribute('aria-busy',String(value));if(value)errorMessage='';status.textContent=value?'Actualizando existencias…':errorMessage;if(!value&&errorMessage)button('Reintentar',()=>controller.run(query()),status);for(const b of tableHost.querySelectorAll('button'))b.disabled=value||stale;for(const b of footer.querySelectorAll('button'))b.disabled=value;};
    const updateNavigation=params=>{
        const url=new URL(location.href);for(const k of ['q','inventory_area','location_id','stock_state','page']){if(params.get(k))url.searchParams.set(k,params.get(k));else url.searchParams.delete(k);}history.replaceState(null,'',url);
        for(const a of document.querySelectorAll('[data-inventory-link]')){
            const active=a.dataset.inventoryLink===(params.get('stock_state')==='reconciliation'?'reconciliation':'stock');if(active)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');
            const href=new URL(a.href);for(const k of ['q','inventory_area','location_id']){if(params.get(k))href.searchParams.set(k,params.get(k));else href.searchParams.delete(k);}a.href=href.href;
        }
        window.dispatchEvent(new Event('panel:location-changed'));
    };
    function renderChips() {
        chips.replaceChildren();for(const [key,title] of [['q','Búsqueda'],['stock_state','Existencias'],['location_id','Ubicación']])if(filters[key]&&!(locationRequired&&key==='location_id')){
            const value=key==='stock_state'?states.find(([k])=>k===filters[key])?.[1]:key==='location_id'?locations.find(l=>String(l.id)===filters[key])?.name:filters[key];
            const chip=button(title+': '+value+' ×',()=>{filters[key]='';filters.page='1';if(key==='q')search.value='';if(key==='stock_state')state.value='';if(key==='location_id')place.value='';void controller.run(query());search.focus();},chips);chip.classList.add('pc-filter-chip');chip.setAttribute('aria-label','Quitar filtro '+title);
        }chips.hidden=!chips.childElementCount;
    }
    function render(page, params) {
        tableHost.replaceChildren();footer.replaceChildren();renderChips();const scope={inventory_area:params.get('inventory_area'),location_id:params.get('location_id')||null};
        const caption=[areas.find(([k])=>k===scope.inventory_area)?.[1],locations.find(l=>String(l.id)===scope.location_id)?.name||'Todas las ubicaciones del área'].filter(Boolean).join(' · ');
        const context=document.querySelector('[data-inventory-area-context]');if(context)context.textContent=caption;const heading=document.querySelector('.iw-header h1');if(heading)heading.textContent=params.get('stock_state')==='reconciliation'?'Conciliación':'Existencias';
        const scroll=node('div',null,'iw-table-scroll');scroll.tabIndex=0;scroll.setAttribute('role','region');scroll.setAttribute('aria-label','Existencias por producto; '+caption);tableHost.append(scroll);
        const table=node('table',null,'iw-data-table iw-stock-table responsive-stack-table-dark');table.dataset.mobileCards='off';const cap=node('caption','Existencias · '+caption,'sr-only');table.append(cap);
        const tr=node('tr');for(const text of ['Producto','Físico','Reservado','Disponible','Faltante','Registro','Acciones']){const th=node('th',text);th.scope='col';tr.append(th);}const head=node('thead');head.append(tr);table.append(head);const body=node('tbody');table.append(body);scroll.append(table);
        for(const row of page.data||[]){const tr=node('tr');tr.dataset.productId=row.id;
            const product=node('th');product.scope='row';const identity=node('div',null,'iw-product');
            if(row.image_url){const img=node('img');img.src=row.image_url;img.alt='';img.loading='lazy';img.width=36;img.height=36;img.addEventListener('error',()=>img.remove(),{once:true});identity.append(img);}
            const text=node('div'),name=node('span',row.display_name||row.name,'iw-product-name');name.title=row.display_name||row.name;text.append(name,node('span',[row.sku?`SKU: ${row.sku}`:'Sin SKU',row.unit||'Unidad sin configurar',row.active===false?'Inactivo':''].filter(Boolean).join(' · '),'iw-product-reference'));identity.append(text);product.append(identity);tr.append(product);
            const startCount=()=>onCount(row.id,scope.location_id,{inventoryArea:scope.inventory_area,queue:(page.data||[]).filter(p=>p.tracks_inventory!==false&&!p.tracks_individual_assets).map(p=>p.id),trigger:document.activeElement});
            for(const [key,title] of [['physical_stock','Físico'],['reserved_stock','Reservado'],['available_stock','Disponible'],['shortage_stock','Faltante']]){const td=node('td',undefined,'iw-quantity');td.dataset.label=title;if(key==='physical_stock'&&permissions.has('inventory.adjust')&&row.tracks_inventory!==false&&!row.tracks_individual_assets){const edit=button('',startCount,td);edit.classList.add('physical-stock-cell');edit.dataset.physicalCountCell='';edit.append(node('strong',stockCell(row,key)),node('span','✎','count-edit-icon'));edit.setAttribute('aria-label','Revisar conteo físico de '+(row.display_name||row.name)+(scope.location_id?' en '+locations.find(l=>String(l.id)===scope.location_id)?.name:''));edit.title='Registrar conteo físico';}else td.textContent=stockCell(row,key);tr.append(td);}
            const registration=node('td');registration.dataset.label='Registro';registration.append(node('span',stockRegistrationLabel(row),'iw-badge'));
            if(row.needs_reconciliation||Number(row.pending_sale_stock)>0||Number(row.pending_commercial_stock)>0)registration.append(node('span',row.initial_balance_pending?'Saldo inicial pendiente':'Por conciliar','iw-reconciliation'));tr.append(registration);
            const actions=node('td'),group=node('div',null,'iw-row-controls');actions.dataset.label='Acciones';actions.append(group);tr.append(actions);
            const inspect=button('Ver',()=>onInspect(row,scope,inspect),group);inspect.setAttribute('aria-label','Ver existencias de '+(row.display_name||row.name));
            const choices=[];if(permissions.has('products.view'))choices.push(['Ficha del producto',()=>onProduct(row.id)]);if(permissions.has('products.manage'))choices.push(['Configurar mínimo',()=>onMinimum(row.id,scope.location_id)]);if(permissions.has('inventory.adjust'))choices.push(['Actualizar existencia',startCount]);
            if(choices.length){const menu=node('details',null,'pc-menu iw-row-menu'),summary=node('summary','Más');summary.setAttribute('aria-label','Más acciones de '+(row.display_name||row.name));menu.append(summary);const options=node('div',null,'pc-popover iw-row-popover');menu.append(options);for(const [title,act]of choices)button(title,()=>{menu.open=false;summary.focus();return act();},options);group.append(menu);}
            body.append(tr);
        }
        if(!page.data?.length){const tr=node('tr'),td=node('td','No hay productos para estos filtros. Prueba otra búsqueda o ubicación.','iw-empty');td.colSpan=7;tr.append(td);body.append(tr);}
        const previous=button('Anterior',()=>{filters.page=String(page.current_page-1);void controller.run(query());},footer);previous.disabled=!page.prev_page_url;
        const count=node('span',`${page.from??(page.total?1:0)}–${page.to??page.data?.length??0} de ${page.total||0} productos · Página ${page.current_page||1} de ${page.last_page||1}`);count.setAttribute('role','status');footer.append(count);
        const next=button('Siguiente',()=>{filters.page=String(page.current_page+1);void controller.run(query());},footer);next.disabled=!page.next_page_url;
        updateNavigation(params);
    }
    const controller=createLiveSearch({request:q=>api('inventory?'+q),apply:(page,q)=>{stale=false;data=page;render(page,new URLSearchParams(q));},busy:value=>{setBusy(value);if(!value&&data){const b=footer.querySelectorAll('button');b[0].disabled=stale||!data.prev_page_url;b[1].disabled=stale||!data.next_page_url;}},error:e=>{stale=true;errorMessage='No se actualizó la consulta. Se conserva el resultado anterior. '+e.message;}});
    search.addEventListener('input',()=>{filters.q=search.value;filters.page='1';renderChips();controller.schedule(query());});search.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();void controller.run(query());}});
    area.addEventListener('change',()=>{filters.inventory_area=area.value;filters.page='1';refreshPlaces();void controller.run(query());});state.addEventListener('change',()=>{filters.stock_state=state.value;filters.page='1';void controller.run(query());});place.addEventListener('change',()=>{filters.location_id=place.value;filters.page='1';void controller.run(query());});
    size.addEventListener('change',()=>{density=size.value;host.dataset.density=density;updateLayout(host.getBoundingClientRect().width,parseFloat(getComputedStyle(document.documentElement).fontSize)/16);try{localStorage.setItem(preferenceKey,JSON.stringify({density}));}catch{status.textContent='La densidad solo se conserva durante esta sesión.';}});
    const closeMenus=e=>{for(const menu of host.querySelectorAll('details[open]'))if(!menu.contains(e.target))menu.open=false;};document.addEventListener('click',closeMenus);window.addEventListener('scroll',closeMenus,true);
    const menuToggle=e=>{const menu=e.target;if(!menu.matches?.('details')||!menu.open)return;for(const other of host.querySelectorAll('details[open]'))if(other!==menu)other.open=false;if(menu.classList.contains('iw-row-menu')){const box=menu.querySelector('.iw-row-popover'),r=menu.querySelector('summary').getBoundingClientRect();const width=box.getBoundingClientRect().width;box.style.left=Math.max(8,Math.min(innerWidth-width-8,r.right-width))+'px';box.style.top=Math.max(8,Math.min(innerHeight-box.offsetHeight-8,r.bottom+4))+'px';}};host.addEventListener('toggle',menuToggle,true);const resized=()=>{for(const menu of host.querySelectorAll('details[open]'))menu.open=false;};window.addEventListener('resize',resized);
    const escape=e=>{if(e.key!=='Escape')return;const open=host.querySelector('details[open]');if(open){e.preventDefault();open.open=false;open.querySelector('summary').focus();}};host.addEventListener('keydown',escape);
    const updateLayout=(width,scale)=>{host.dataset.layout=width/(16*scale*(density==='accessible'?1.25:1))<40?'cards':'table';};
    const layoutCleanup=watchCatalogWidth(host,updateLayout);
    await controller.run(query());
    return {dispose(){layoutCleanup();controller.dispose();document.removeEventListener('click',closeMenus);window.removeEventListener('scroll',closeMenus,true);host.removeEventListener('toggle',menuToggle,true);window.removeEventListener('resize',resized);host.removeEventListener('keydown',escape);},reload:()=>controller.run(query())};
}
