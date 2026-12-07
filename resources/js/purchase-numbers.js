export const purchaseStates={draft:'Borrador',ordered:'Pendiente de recepción',partial:'Recepción parcial',received:'Recibida',cancelled:'Cancelada',confirmed:'Confirmada (histórica)'};
export function decimalUnits(value,scale=2){if(value===null||value===undefined||String(value).trim()==='')return null;const s=String(value).trim();if(!new RegExp('^\\d{1,15}(?:\\.\\d{1,'+scale+'})?$').test(s))return null;const [a,b='']=s.split('.');return BigInt(a)*10n**BigInt(scale)+BigInt(b.padEnd(scale,'0'));}
export function moneyText(cents){if(cents===null)return 'Sin dato';return '$'+(cents/100n).toString()+'.'+(cents%100n).toString().padStart(2,'0');}
export function lineCents(row){const q=decimalUnits(row.quantity,3),cost=decimalUnits(row.unit_cost);return q===null||cost===null?null:(q*cost+500n)/1000n;}
export function purchaseTotals(rows,tax){const amounts=rows.map(lineCents);const subtotal=!rows.length||amounts.some(a=>a===null)?null:amounts.reduce((a,b)=>a+b,0n),t=decimalUnits(tax);return {subtotal,tax:t,total:subtotal===null||t===null?null:subtotal+t};}
export function currentPurchase(row){return row?.uses_operational_inventory===true||Number(row?.uses_operational_inventory)===1;}
