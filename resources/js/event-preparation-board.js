import {createLiveSearch} from './live-search.js';
const node=(tag,text,cls='')=>{const el=document.createElement(tag);if(text!=null)el.textContent=text;el.className=cls;return el;};
export async function eventPreparationBoard({api,host,toolbar,userId,onCreateDeparture,onOpenDeparture}) {
    const key=`psr:event-preparation-board:${userId}`;
    let filters={period:'today',q:'',state:'',page:'1'},page=null,view='technician',disposed=false;
    const selected=new Map();
    try {const saved=JSON.parse(sessionStorage.getItem(key)||'null');if(saved){filters={...filters,...saved.filters};view=saved.view||view;}} catch {}
    const persist=()=>{try{sessionStorage.setItem(key,JSON.stringify({filters,view,scroll:window.scrollY}));}catch{}};
    const query=()=>new URLSearchParams(Object.entries(filters).filter(([,value])=>value!==''&&value!=null)).toString();
    const controls=node('div',null,'ep-board-controls'),indicators=node('div',null,'ep-board-indicators'),notice=node('div'),list=node('section'),pager=node('nav');
    notice.setAttribute('role','status');pager.setAttribute('aria-label','Paginación de preparación');toolbar.replaceChildren(controls);host.replaceChildren(indicators,notice,list,pager);
    const action=(label,fn,parent,cls='')=>{const button=node('button',label,'ep-board-button '+cls);button.type='button';button.addEventListener('click',fn);parent.append(button);return button;};
    const select=(label,key,values)=>{const wrapper=node('label',label),input=node('select');for(const [value,text]of values){const option=node('option',text);option.value=value;input.append(option);}input.value=filters[key]||'';input.addEventListener('change',()=>{filters[key]=input.value;filters.page='1';persist();void controller.run(query());});wrapper.append(input);controls.append(wrapper);return input;};
    const period=select('Fecha','period',[['yesterday','Ayer'],['today','Hoy'],['tomorrow','Mañana'],['week','Esta semana'],['custom','Otra fecha o rango']]);
    for(const [key,label]of [['from','Desde'],['to','Hasta']]){const wrapper=node('label',label),input=node('input');input.type='date';input.value=filters[key]||'';input.addEventListener('change',()=>{filters[key]=input.value;filters.period='custom';period.value='custom';filters.page='1';persist();void controller.run(query());});wrapper.append(input);controls.append(wrapper);}
    const states=select('Estado','state',[['','Todos'],['pending','Por preparar'],['preparing','En preparación'],['ready','Listos'],['shortages','Con faltantes'],['awaiting_return','Por recolectar'],['closed','Historial cerrado']]);
    select('Responsable','unassigned',[['','Todos'],['1','Sin asignar']]);
    const label=node('label','Buscar'),search=node('input');search.type='search';search.value=filters.q;search.placeholder='Folio, cliente, ubicación o técnico';search.maxLength=150;label.append(search);controls.append(label);
    search.addEventListener('input',()=>{filters.q=search.value.trim();filters.page='1';persist();controller.schedule(query());});
    const viewSelect=node('select');for(const [value,text]of [['technician','Por técnico'],['event','Por evento']]){const option=node('option',text);option.value=value;viewSelect.append(option);}viewSelect.value=view;viewSelect.setAttribute('aria-label','Agrupar preparación');viewSelect.addEventListener('change',()=>{view=viewSelect.value;persist();render();});controls.append(viewSelect);
    const print=node('a','Consolidado imprimible','ep-board-button');print.target='_blank';print.rel='noopener';controls.append(print);
    const create=onCreateDeparture?action('Crear salida (0)',()=>onCreateDeparture([...selected.values()]),controls):null;
    if(create)create.disabled=true;
    function render(){
        if(!page)return;
        print.href='/panel/events/preparations/consolidated?'+query();
        indicators.replaceChildren();
        for(const [key,label,state]of [['pending','Por preparar','pending'],['preparing','En preparación','preparing'],['ready','Listos','ready'],['shortages','Con faltantes','shortages']]){
            const button=action(`${label}: ${page.summary?.[key]??0}`,()=>{filters.state=state;states.value=state;filters.page='1';persist();void controller.run(query());},indicators);
            button.setAttribute('aria-pressed',String(filters.state===state));
        }
        indicators.append(node('small',page.summary_note||'Conteos de eventos del rango; los faltantes pueden coincidir con otros estados.'));
        list.replaceChildren();pager.replaceChildren();
        if(!page.data.length){list.append(node('p','No hay eventos para estos filtros.'));return;}
        const groups=new Map();for(const row of page.data){const key=view==='technician'?String(row.responsible_id||'unassigned'):String(row.id);if(!groups.has(key))groups.set(key,[]);groups.get(key).push(row);}
        for(const rows of groups.values()){
            const group=node('details',null,'ep-board-group');group.open=true;
            group.append(node('summary',view==='technician'?`${rows[0].responsible_name||'Sin responsable'} · ${rows.length} eventos`:`Evento #${rows[0].id}`));
            for(const row of rows){
                const card=node('article',null,'ep-board-event');card.append(node('h3',`#${row.id} · ${row.client_name||'Evento'}`),node('p',row.event_address||'Sin ubicación registrada'));
                if(onCreateDeparture&&!row.active_departure_id&&row.responsible_id){const label=node('label','Incluir en salida','ep-actions'),check=node('input');check.type='checkbox';check.checked=selected.has(row.id);check.addEventListener('change',()=>{if(check.checked)selected.set(row.id,row);else selected.delete(row.id);create.textContent=`Crear salida (${selected.size})`;create.disabled=!selected.size;});label.prepend(check);card.prepend(label);}
                if(row.active_departure_id&&onOpenDeparture)action('Abrir salida agrupada',()=>onOpenDeparture(row.active_departure_id),card);
                const date=row.planned_departure_at||row.event_date||row.date;
                card.append(node('p',`Salida: ${row.planned_departure_at?new Date(date).toLocaleString('es-MX'):'Sin hora de salida'} · Evento: ${row.event_date||row.date||'Sin fecha'}`));
                const physical=row.physical_preparation||{};card.append(node('p',`${physical.ready||0} de ${physical.total||0} partidas preparadas · ${physical.percent||0}%`));
                const progress=node('progress');progress.max=100;progress.value=physical.percent||0;progress.setAttribute('aria-label','Avance de partidas');card.append(progress);
                if(row.inventory_supply?.missing>0)card.append(node('p','Con faltantes de asignación: revisa productos y unidades en el detalle.','ep-alert'));
                for(const warning of row.warnings||[])card.append(node('span',warning,'ep-badge'));
                const link=node('a',row.next_action||'Preparar','ep-board-button');link.href=row.preparation_url||`/events/${row.id}/preparation`;link.addEventListener('click',persist);card.append(link);group.append(card);
            }
            list.append(group);
        }
        action('Anterior',()=>{filters.page=String(Math.max(1,Number(filters.page)-1));persist();void controller.run(query());},pager).disabled=!page.prev_page_url;
        pager.append(node('span',`Página ${page.current_page} de ${page.last_page} · ${page.total} eventos`));
        action('Siguiente',()=>{filters.page=String(Number(filters.page)+1);persist();void controller.run(query());},pager).disabled=!page.next_page_url;
    }
    const controller=createLiveSearch({request:q=>api('event-preparations?'+q),apply:data=>{page=data;notice.replaceChildren();render();},busy:value=>{host.setAttribute('aria-busy',String(value));if(value)notice.textContent='Cargando preparación…';},error:error=>{notice.replaceChildren(node('p',error.message));action('Reintentar',()=>controller.run(query()),notice);}});
    await controller.run(query());
    if(!disposed){try{const saved=JSON.parse(sessionStorage.getItem(key)||'null');if(saved?.scroll)window.scrollTo({top:saved.scroll});}catch{}}
    return {dispose(){disposed=true;persist();controller.dispose();},reload:()=>controller.run(query())};
}
