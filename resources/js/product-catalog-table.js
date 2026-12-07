import {createLiveSearch} from './live-search.js';
import {formatInventoryQuantity} from './inventory-quantity.js';

export const catalogColumns = [['product','Producto'],['category','Categoría'],['families','Familias'],['presentations','Presentaciones'],['prices','Precios'],['inventory','Inventario'],['state','Estado'],['actions','Acciones']];
export function catalogPreferences(raw) {
    let p;try { p=JSON.parse(raw || '{}'); } catch { p={}; }
    if (!p || typeof p!=='object') p={};
    return {density:['compact','comfortable','accessible'].includes(p.density)?p.density:'compact',columns:catalogColumns.map(([k])=>k).filter(k=>['product','actions'].includes(k)||!Array.isArray(p.columns)||p.columns.includes(k))};
}
export function stockLabel(row) {
    if(row.registration==='not_tracked')return 'No aplica · sin control';
    if(row.registration==='unknown')return 'Sin registro';
    return (row.registration==='partial'?'Parcial: ':'')+formatInventoryQuantity(row.physical)+' '+(row.unit||'')+(row.pending?' · Por conciliar':'');
}
const node=(tag,text,cls='')=>{const e=document.createElement(tag);if(text!=null)e.textContent=text;e.className=cls;return e;};

export async function productCatalogTable({api,host,toolbar,permissions,userId,base,csrf,onDetail,onError=()=>{}}) {
    const canManage=permissions.has('products.manage'),canStock=permissions.has('inventory.view'),canPrices=permissions.has('prices.view');
    const storageKey='psr:catalog-table:v1:'+userId;
    let saved;try { saved=localStorage.getItem(storageKey); } catch {}
    let preferences=catalogPreferences(saved),page=null,loading=false,pending=null,working=false;
    const selected=new Map(),filters={q:new URLSearchParams(location.search).get('q')||'',sort:'name',direction:'asc',per_page:'30',page:'1'};
    const persist=()=>{try{localStorage.setItem(storageKey,JSON.stringify(preferences));}catch{status.textContent='Preferencias disponibles solo durante esta sesión.';}};
    host.classList.add('product-catalog');host.dataset.density=preferences.density;
    const status=node('p','','pc-status');status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    const selectionBar=node('div',null,'pc-selection'),tableHost=node('div'),pagination=node('nav',null,'pc-pagination');pagination.setAttribute('aria-label','Paginación de productos');
    host.replaceChildren(status,selectionBar,tableHost,pagination);
    const action=(text,fn,parent,extra='')=>{const b=node('button',text,'pc-button '+extra);b.type='button';b.addEventListener('click',async()=>{try{await fn();}catch(e){status.textContent=e.message;onError(e);}});parent.append(b);return b;};
    const label=(text,input,parent=toolbar)=>{const l=node('label',null,'pc-filter');l.append(node('span',text),input);parent.append(l);return input;};
    const filterDetails=node('details',null,'pc-filters');filterDetails.open=matchMedia('(min-width:1024px)').matches;filterDetails.append(node('summary','Filtros del catálogo'));const filterFields=node('div',null,'pc-filter-fields');filterDetails.append(filterFields);
    const select=(text,key,options)=>{const s=node('select');for(const [value,title] of options){const o=node('option',title);o.value=value;s.append(o);}s.value=filters[key]||'';label(text,s,filterFields);s.addEventListener('change',()=>{filters[key]=s.value;filters.page='1';selected.clear();refreshSelection();void controller.run(query());});return s;};
    const search=node('input');search.type='search';search.maxLength=255;search.value=filters.q;search.placeholder='Nombre, alias, familia, SKU o código';label('Buscar productos',search);search.closest('label').classList.add('pc-search');
    let options;
    try{options=(await api('products/admin-table/options')).data;}catch(e){let replacement=null;status.textContent=e.message;action('Reintentar carga',async()=>{for(const e of toolbar.querySelectorAll('.pc-filter,.pc-columns,.pc-filters'))e.remove();replacement=await productCatalogTable({api,host,toolbar,permissions,userId,base,csrf,onDetail,onError});},host);return {get selected(){return replacement?.selected;},dispose(){replacement?.dispose();}};}
    select('Categoría','category_id',[['','Todas'],...options.categories.map(c=>[c.id,c.name])]);
    select('Familia','family_id',[['','Todas'],...options.families.map(f=>[f.id,f.name+(f.active?'':' (inactiva)')])]);
    select('Estado','active',[['','Todos'],['1','Activos'],['0','Inactivos']]);
    if(canPrices)select('Precios por tipo','price_state',[['','Todos'],['complete','Completos'],['partial','Parciales'],['unconfigured','Sin configurar']]);
    select('Productos por página','per_page',[['15','15'],['30','30'],['50','50']]);
    toolbar.append(filterDetails);
    const density=node('select');for(const [v,t] of [['compact','Compacta'],['comfortable','Cómoda'],['accessible','Accesible']]){const o=node('option',t);o.value=v;density.append(o);}density.value=preferences.density;label('Densidad',density);density.addEventListener('change',()=>{preferences.density=density.value;host.dataset.density=density.value;persist();});
    const columnMenu=node('details',null,'pc-columns');columnMenu.append(node('summary','Columnas visibles'));
    for(const [key,title] of catalogColumns.filter(([k])=>!['product','actions'].includes(k)&&(k!=='inventory'||canStock)&&(k!=='prices'||canPrices))){const check=node('input');check.type='checkbox';check.checked=preferences.columns.includes(key);const l=node('label',null,'pc-column-option');l.append(check,node('span',title));columnMenu.append(l);check.addEventListener('change',()=>{preferences.columns=catalogColumns.map(([k])=>k).filter(k=>k===key?check.checked:preferences.columns.includes(k));persist();render();});}toolbar.append(columnMenu);
    const modal=node('dialog',null,'pc-dialog');const modalTitle=node('h2');modalTitle.id='catalog-dialog-title';modal.setAttribute('aria-labelledby',modalTitle.id);const close=action('Cerrar',()=>modal.close(),modal);const modalBody=node('div');modal.prepend(modalTitle);modal.append(modalBody);host.append(modal);
    modal.addEventListener('cancel',e=>{if(working||pending)e.preventDefault();});
    function open(title){modalTitle.textContent=title;modalBody.replaceChildren();modal.showModal();}
    const editLink=(row,section,text,parent)=>{const a=node('a',text,'pc-button');a.href=`/settings/products/${row.id}/edit?section=${section}`;parent.append(a);return a;};
    function showName(row){open('Nombre completo');modalBody.append(node('p',row.name,'pc-full-name'),node('p','SKU: '+(row.sku||'Sin configurar')));}
    function showMenu(row){open('Acciones del producto');if(canManage)for(const [section,text] of [['general','Información general'],['presentations','Presentaciones'],['prices','Precios'],['classification','Clasificación y familias'],['search','Alias y búsqueda'],['inventory','Inventario'],['advanced','Configuración avanzada'],['history','Historial de cambios']])if(section!=='prices'||canPrices)editLink(row,section,text,modalBody);action('Consultar detalle',()=>{modal.close();onDetail(row.id);},modalBody);}
    function refreshSelection(){selectionBar.replaceChildren();selectionBar.append(node('span',`${selected.size} seleccionados · máximo 200. Selección explícita entre páginas.`));if(selected.size)action('Limpiar selección',()=>{selected.clear();render();},selectionBar);
        if(canManage&&selected.size){for(const [kind,text] of [['family','Asignar familias'],['category','Cambiar categoría'],['activate','Activar'],['deactivate','Desactivar']])action(text,()=>bulkDialog(kind,text),selectionBar).disabled=!selected.size||loading||!!pending;
            action('Etiquetas de barras',()=>download('labels'),selectionBar).disabled=!selected.size||loading;
            action('Exportar selección',()=>download('export'),selectionBar).disabled=!selected.size||loading;}
    }
    function download(kind){const f=node('form');f.method='POST';f.action=base+'/products/admin-table/'+kind;f.target='_blank';f.rel='noopener';for(const [name,value] of [['_token',csrf],...[...selected.keys()].map(id=>['product_ids[]',id])]){const i=node('input');i.type='hidden';i.name=name;i.value=value;f.append(i);}document.body.append(f);f.submit();f.remove();}
    function bulkDialog(kind,title){if(!selected.size||pending)return;open(title);modalBody.append(node('p',`Se aplicará a ${selected.size} productos seleccionados. No modifica precios ni existencias.`));const f=node('form',null,'pc-bulk-form');modalBody.append(f);
        if(kind==='family'){const fs=node('fieldset');fs.append(node('legend','Familias que se agregarán (se conservan las actuales)'));for(const family of options.families){const i=node('input');i.type='checkbox';i.name='family_ids';i.value=family.id;const l=node('label',null,'pc-column-option');l.append(i,node('span',family.name));fs.append(l);}f.append(fs);}
        if(kind==='category'){const s=node('select');s.name='category_id';for(const [id,name] of [['','Sin configurar'],...options.categories.map(c=>[c.id,c.name])]){const o=node('option',name);o.value=id;s.append(o);}label('Nueva categoría',s,f);}
        const feedback=node('p');feedback.setAttribute('role','alert');f.append(feedback);const submit=node('button','Aplicar a la selección','pc-button pc-primary');submit.type='submit';f.append(submit);
        f.addEventListener('submit',async e=>{e.preventDefault();if(working||pending)return;const body={request_id:crypto.randomUUID(),action:kind,product_ids:[...selected.keys()],versions:Object.fromEntries([...selected].map(([id,r])=>[id,r.version]))};if(kind==='category')body.category_id=f.elements.category_id.value?Number(f.elements.category_id.value):null;if(kind==='family'){body.family_ids=[...f.querySelectorAll('input:checked')].map(i=>Number(i.value));if(!body.family_ids.length){feedback.textContent='Selecciona al menos una familia.';return;}}
            pending=structuredClone(body);await sendBulk(feedback,submit,f);
        });
    }
    async function sendBulk(feedback,submit,form){if(working)return;working=true;close.disabled=true;submit.disabled=true;for(const i of form.querySelectorAll('input,select'))i.disabled=true;feedback.textContent='Aplicando cambios…';
        try {const result=await api('products/admin-table/bulk','POST',pending);pending=null;selected.clear();working=false;modal.close();await controller.run(query());status.textContent=`${result.data.updated} productos actualizados.`;}
        catch(e){feedback.textContent=e.message;if(e.status>=400&&e.status<500){pending=null;for(const i of form.querySelectorAll('input,select'))i.disabled=false;submit.disabled=false;}else{feedback.textContent+=' No hay confirmación. Reintenta la misma operación.';action('Reintentar misma operación',()=>sendBulk(feedback,submit,form),form);}}
        finally{working=false;close.disabled=!!pending;refreshSelection();}
    }
    const beforeUnload=e=>{if(pending){e.preventDefault();e.returnValue='';}};window.addEventListener('beforeunload',beforeUnload);
    const query=()=>new URLSearchParams(Object.entries(filters).filter(([,v])=>v!=='')).toString();
    function render(){if(!page)return;const sortFocus=tableHost.contains(document.activeElement)?document.activeElement.dataset.sort:null;filterDetails.querySelector('summary').textContent='Filtros del catálogo'+(['category_id','family_id','active','price_state'].filter(k=>filters[k]!==undefined&&filters[k]!=='').length?' · '+['category_id','family_id','active','price_state'].filter(k=>filters[k]!==undefined&&filters[k]!=='').length+' activos':'');tableHost.replaceChildren();pagination.replaceChildren();refreshSelection();
        if(!page.data.length){tableHost.append(node('p','No hay productos que coincidan. Ajusta los filtros o la búsqueda.','pc-empty'));return;}
        tableHost.append(node('p','Desplázate horizontalmente para consultar todas las columnas.','pc-scroll-hint'));const wrap=node('div',null,'pc-scroll');wrap.tabIndex=0;wrap.setAttribute('role','region');wrap.setAttribute('aria-label','Tabla de productos; desplázate horizontalmente para consultar todas las columnas');const table=node('table');table.append(node('caption','Catálogo de productos · '+page.total+' resultados'));wrap.append(table);tableHost.append(wrap);
        const cols=catalogColumns.filter(([k])=>preferences.columns.includes(k)&&(k!=='inventory'||canStock)&&(k!=='prices'||canPrices));const head=node('thead'),tr=node('tr');head.append(tr);table.append(head);
        const th=node('th');th.scope='col';const all=node('input');all.type='checkbox';all.setAttribute('aria-label','Seleccionar productos de esta página');all.disabled=!canManage||loading;all.checked=page.data.every(r=>selected.has(r.id));all.indeterminate=!all.checked&&page.data.some(r=>selected.has(r.id));all.addEventListener('change',()=>{for(const row of page.data){if(!all.checked)selected.delete(row.id);else if(selected.size<200)selected.set(row.id,row);}render();tableHost.querySelector('thead input')?.focus();});th.append(all);tr.append(th);
        const sorts={product:'name',category:'category',presentations:'presentations',prices:'prices',state:'active'};
        for(const [k,title] of cols){const th=node('th');th.scope='col';if(sorts[k]){th.setAttribute('aria-sort',filters.sort===sorts[k]?(filters.direction==='asc'?'ascending':'descending'):'none');action(title+(filters.sort===sorts[k]?(filters.direction==='asc'?' ↑':' ↓'):''),()=>{filters.direction=filters.sort===sorts[k]&&filters.direction==='asc'?'desc':'asc';filters.sort=sorts[k];filters.page='1';return controller.run(query());},th).dataset.sort=sorts[k];}else th.textContent=title;tr.append(th);}
        const body=node('tbody');table.append(body);
        for(const row of page.data){const tr=node('tr');const td=node('td');const checkbox=node('input');checkbox.type='checkbox';checkbox.checked=selected.has(row.id);checkbox.disabled=!canManage||loading;checkbox.setAttribute('aria-label','Seleccionar '+row.name);checkbox.addEventListener('change',()=>{if(checkbox.checked&&selected.size>=200){checkbox.checked=false;status.textContent='Máximo 200 productos por operación.';return;}checkbox.checked?selected.set(row.id,row):selected.delete(row.id);refreshSelection();all.checked=page.data.every(r=>selected.has(r.id));all.indeterminate=!all.checked&&page.data.some(r=>selected.has(r.id));});td.append(checkbox);tr.append(td);
            for(const [key] of cols){const cell=node('td');tr.append(cell);
                if(key==='product'){cell.className='pc-product';const media=node('div',null,'pc-identity');const fallback=node('span','Sin foto','pc-photo pc-photo-fallback');media.append(fallback);if(row.image_url){const img=node('img',null,'pc-photo');img.src=row.image_url;img.alt='';img.loading='lazy';img.addEventListener('load',()=>fallback.hidden=true);img.addEventListener('error',()=>img.remove());media.append(img);}const text=node('div',null,'pc-product-text');const name=action(row.name,()=>showName(row),text,'pc-name');name.title=row.name;name.setAttribute('aria-label','Consultar nombre completo: '+row.name);text.append(node('span','SKU: '+(row.sku||'Sin configurar'),'pc-sku'));media.append(text);cell.append(media);}
                else if(key==='category')cell.textContent=row.category_name||'Sin configurar';
                else if(key==='families'){if(!row.families.length)cell.textContent='Sin configurar';else {cell.append(node('span',row.families.slice(0,2).map(f=>f.name).join(' · '),'pc-clamp'));if(row.families.length>2)action('+'+(row.families.length-2)+' familias',()=>{open('Familias del producto');modalBody.append(node('p',row.families.map(f=>f.name).join(' · ')));},cell);}}
                else if(key==='presentations'){const text=row.presentation_count?`${row.presentation_count} registradas`:'Sin configurar';if(canManage)editLink(row,'presentations',text,cell);else cell.textContent=text;}
                else if(key==='prices'){const text=!row.price_applicable?'No aplica · no vendible':({complete:'Completos',partial:'Parciales',unconfigured:'Sin configurar'}[row.price_state]||'Sin permiso')+(row.zero_prices?' · '+row.zero_prices+' en cero':'');if(canManage)editLink(row,'prices',text,cell);else cell.textContent=text;}
                else if(key==='inventory'){if(row.inventory===null)cell.textContent='Sin permiso';else if(row.inventory.length===1)cell.textContent=stockLabel(row.inventory[0]);else {const details=node('details');details.append(node('summary',row.inventory.length+' referencias físicas'));for(const s of row.inventory)details.append(node('p',(s.sku||'Sin SKU')+': '+stockLabel(s)));cell.append(details);}}
                else if(key==='state'){const s=node('span',row.active?'Activo':'Inactivo','pc-state');s.dataset.active=String(row.active);cell.append(s);}
                else if(key==='actions'){const actions=node('div',null,'pc-row-actions');if(canManage)editLink(row,'general','Editar',actions);action('Más',()=>showMenu(row),actions).setAttribute('aria-label','Más acciones de '+row.name);cell.append(actions);}
            }body.append(tr);
        }
        action('Anterior',()=>{filters.page=String(page.current_page-1);return controller.run(query());},pagination).disabled=!page.prev_page_url||loading;
        pagination.append(node('span',`Página ${page.current_page} de ${page.last_page} · ${page.total} productos`));
        action('Siguiente',()=>{filters.page=String(page.current_page+1);return controller.run(query());},pagination).disabled=!page.next_page_url||loading;
        if(sortFocus)tableHost.querySelector('[data-sort="'+sortFocus+'"]')?.focus();
    }
    const controller=createLiveSearch({request:q=>api('products/admin-table?'+q),apply:data=>{page=data;loading=false;render();status.textContent=data.total?data.total+' productos encontrados.':'Sin resultados.';},busy:value=>{loading=value;host.setAttribute('aria-busy',String(value));if(value){status.textContent='Cargando productos…';for(const control of tableHost.querySelectorAll('button,input'))control.disabled=true;for(const b of pagination.querySelectorAll('button'))b.disabled=true;}else if(page)render();refreshSelection();},error:e=>{status.textContent='No se pudo actualizar la tabla: '+e.message;action('Reintentar consulta',()=>controller.run(query()),status);onError(e);}});
    search.addEventListener('input',()=>{filters.q=search.value.trim();filters.page='1';selected.clear();controller.schedule(query());});search.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();void controller.run(query());}});
    await controller.run(query());
    return {dispose(){controller.dispose();window.removeEventListener('beforeunload',beforeUnload);modal.remove();},selected};
}
