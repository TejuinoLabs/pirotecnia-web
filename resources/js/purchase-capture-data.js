import {decimalUnits, lineCents, moneyText} from './purchase-numbers.js';
export {decimalUnits, lineCents, moneyText};
export const blankLine = () => ({key:crypto.randomUUID(),presentation_id:null,name:'',presentation:'',quantity:'',unit_cost:'',amount:'',source_description:'',reviewed:false});
export function captureSummary(items, tax) {
    let known=0n, pending=0;
    for(const item of items){
        const amount=lineCents(item) ?? decimalUnits(item.amount);
        if(amount===null) pending++; else {known+=amount;const quantity=decimalUnits(item.quantity,3);if(quantity===null||quantity<=0n||(lineCents(item)!==null&&decimalUnits(item.amount)!==null&&lineCents(item)!==decimalUnits(item.amount)))pending++;}
    }
    const taxes=decimalUnits(tax);
    return {known,pending,total:items.length&&pending===0&&taxes!==null?known+taxes:null};
}
const normalize = value => String(value).normalize('NFD').replace(/[\u0300-\u036f]/g,'').trim().toLowerCase();
/** Quoted CSV/TSV; headers are explicit. Missing values are never turned into zero. */
export function parsePurchasePaste(text) {
    if(text.length>200000) throw Error('El texto supera 200 KB. Divide la captura.');
    const first=text.split(/\r?\n/)[0];
    const delimiter=first.includes('\t')?'\t':first.includes(';')?';':',';
    const rows=[];let row=[],cell='',quoted=false;
    for(let i=0;i<text.length;i++){
        const char=text[i];
        if(char==='"'){if(quoted&&text[i+1]==='"'){cell+='"';i++;}else quoted=!quoted;}
        else if(!quoted&&char===delimiter){row.push(cell);cell='';}
        else if(!quoted&&(char==='\n'||char==='\r')){if(char==='\r'&&text[i+1]==='\n')i++;row.push(cell);if(row.some(v=>v.trim()))rows.push(row);row=[];cell='';}
        else cell+=char;
    }
    if(quoted)throw Error('Hay comillas sin cerrar. Revisa el texto pegado.');
    row.push(cell);if(row.some(v=>v.trim()))rows.push(row);
    const names={descripcion:'name',producto:'name',material:'name',presentacion:'presentation',cantidad:'quantity',costo:'unit_cost','costo unitario':'unit_cost',importe:'amount'};
    const headers=(rows.shift()||[]).map(value=>names[normalize(value)]||null);
    if(!headers.includes('name')) throw Error('Incluye encabezados: Descripción, Presentación, Cantidad, Costo unitario, Importe.');
    const used=headers.filter(Boolean);if(new Set(used).size!==used.length)throw Error('Hay columnas repetidas. Usa un encabezado por campo.');
    if(rows.length>200)throw Error('Máximo 200 conceptos por documento.');
    return rows.map(cells=>{
        if(cells.length>headers.length)throw Error('Un renglón tiene más columnas que el encabezado. Revisa separadores y comillas.');
        const line=blankLine();
        headers.forEach((key,index)=>{if(key)line[key]=(cells[index]||'').trim();});
        for(const key of ['quantity','unit_cost','amount']){
            let value=line[key].replace(/\$/g,'').trim();
            if(delimiter!==',' && /^\d+,\d{1,3}$/.test(value))value=value.replace(',','.');
            if(value!==''&&decimalUnits(value,key==='quantity'?3:2)===null)throw Error('Número no reconocido en '+key+'. Usa decimales sin separadores de miles.');
            line[key]=value;
        }
        line.source_description=line.name;
        return line;
    });
}

export function derivedUnitCost(line) {
    if(decimalUnits(line.unit_cost)!==null)return null;
    const quantity=decimalUnits(line.quantity,3),amount=decimalUnits(line.amount);
    if(quantity===null||quantity<=0n||amount===null)return null;
    const cost=(amount*1000n+quantity/2n)/quantity;
    return (quantity*cost+500n)/1000n===amount?moneyText(cost).slice(1):null;
}
