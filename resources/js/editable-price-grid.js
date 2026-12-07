export function priceCellState(value) {
    if (value===null||value===undefined||value==='') return 'pending';
    if (!/^\d{1,9}(?:\.\d{1,2})?$/.test(String(value))) return 'review';
    return /^0+(?:\.0+)?$/.test(String(value))?'zero':'configured';
}
export function presentationUnits(p) {
    if (p.equivalence_verified===true||p.equivalence_verified===1) return `1 presentación = ${p.multiplier_to_base} ${p.base_unit||'unidades base'} · verificada`;
    const pack=Number(p.inventory_pack_size);
    return pack>1?`1 empaque = ${pack} ${p.open_unit_name||'unidades'} registradas · equivalencia entre presentaciones sin verificar`:'Equivalencia sin verificar · '+(p.unit||'unidad pendiente');
}
export function buildPriceGrid(rows=[],presentations=[],types=[]) {
    const cells=new Map(rows.map(r=>[`${r.client_type_id}:${r.presentation_id}`,r]));
    const actualTypes=new Set(rows.map(r=>String(r.client_type_id)));
    const actualPresentations=new Set(rows.map(r=>String(r.presentation_id)));
    const ps=presentations.filter(p=>actualPresentations.has(String(p.id)));
    const ts=types.filter(t=>actualTypes.has(String(t.id)));
    const stats={configured:0,pending:0,zero:0,review:0,changed:0};
    for(const row of rows){stats[priceCellState(row.price)]++;if(row.price!==row.expected_price)stats.changed++;}
    return {presentations:ps,rows:ts.map(type=>({type,cells:ps.map(p=>({presentation:p,row:cells.get(`${type.id}:${p.id}`)||null}))})),stats};
}
export const editablePriceGrid=(getRows,getPresentations,getTypes,isLocked)=>({
    selectedPresentation:'',
    get model(){return buildPriceGrid(getRows(),getPresentations(),getTypes());},
    get selectedId(){const ps=this.model.presentations;return ps.some(p=>String(p.id)===String(this.selectedPresentation))?this.selectedPresentation:String(ps[0]?.id||'');},
    get selected(){return this.model.presentations.find(p=>String(p.id)===String(this.selectedId));},
    get phoneRows(){return this.model.rows.map(r=>({type:r.type,cell:r.cells.find(c=>String(c.presentation.id)===String(this.selectedId))}));},
    units:p=>presentationUnits(p),
    state:row=>row?priceCellState(row.price):'unavailable',
    stateLabel(row){return ({pending:'Pendiente',zero:'En cero · requiere revisión',review:'Valor por revisar',configured:'Configurado',unavailable:'Combinación no disponible'})[this.state(row)];},
    changed:row=>!!row&&row.price!==row.expected_price,
    edit(row,value){if(row&&!isLocked())row.price=value===''?null:value;},
    get disabled(){return isLocked();},
    navigate(event){
        const input=event.target.closest('input[data-price-row]');if(!input)return;
        let dr=0,dc=0;if(event.key==='Enter')dr=event.shiftKey?-1:1;
        else if(event.altKey)({ArrowDown:()=>dr=1,ArrowUp:()=>dr=-1,ArrowLeft:()=>dc=-1,ArrowRight:()=>dc=1}[event.key]?.());
        if(!dr&&!dc)return;event.preventDefault();
        const row=Number(input.dataset.priceRow)+dr,col=Number(input.dataset.priceCol)+dc;
        const next=input.closest('[data-price-surface]').querySelector(`input[data-price-row="${row}"][data-price-col="${col}"]`);
        if(next&&!next.disabled){next.focus({preventScroll:true});next.scrollIntoView({block:'nearest',inline:'nearest'});}
    },
});

if(typeof window!=='undefined')window.editablePriceGrid=editablePriceGrid;
