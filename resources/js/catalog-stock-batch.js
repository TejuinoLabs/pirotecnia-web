const milli = value => /^\d{1,9}(?:\.\d{1,3})?$/.test(String(value)) ? BigInt(String(value).split('.')[0])*1000n+BigInt((String(value).split('.')[1]||'').padEnd(3,'0')) : null;
const quantity = value => (value<0n?'-':'')+(value<0n?-value:value)/1000n+'.'+String((value<0n?-value:value)%1000n).padStart(3,'0');
export function stockBatchReview(row, mode, value) {
    if(mode==='enable') return 'Activar control; conservar existencias';
    const amount=milli(value), before=row.quantity==null?null:milli(row.quantity);
    if(amount===null||(mode==='receipt'&&amount===0n)) throw Error('Captura una cantidad válida'+(mode==='receipt'?' mayor que cero':'')+'.');
    if(mode==='count'&&before===null)return `Conteo ${quantity(amount)} · Primer saldo físico verificado`;
    if(mode==='count') return `Conteo ${quantity(amount)} · Diferencia ${quantity(amount-(before??0n))} · Saldo conciliado`;
    return `Entrada +${quantity(amount)} · Saldo conocido ${quantity((before??0n)+amount)}${before===null||row.initial_balance_pending?' · Saldo inicial por conciliar':''}`;
}
export function catalogStockBatchDialog({body,mode,roots,locations,api,onPending,onSuccess}) {
    const node=(tag,text)=>{const e=document.createElement(tag);if(text!=null)e.textContent=text;return e;};
    const field=(text,input,parent)=>{const l=node('label',text);l.className='pc-filter';l.append(input);parent.append(l);};
    const intro=node('p',mode==='count'?'Captura el total que contaste físicamente. Se calculará la diferencia contra las existencias actuales.':mode==='receipt'?'Captura únicamente lo que recibiste. Se sumará a lo existente. Si el saldo inicial era desconocido, seguirá pendiente de conciliación.':'Activa el control sin cambiar cantidades, precios, atributos ni registrar una compra.');body.append(intro);
    body.append(node('p','Cada cantidad corresponde a la presentación y unidad indicadas. Marca solo las referencias que recibiste o verificaste; no se convierten cajas a piezas automáticamente.'));
    const form=node('form'), location=node('select'),load=node('button','Cargar productos'),area=node('div'),feedback=node('p');feedback.setAttribute('role','alert');load.type='button';load.className='pc-button';
    form.className='pc-bulk-form pc-stock-form';
    location.append(new Option('Selecciona almacén o punto de venta',''));for(const l of locations)location.append(new Option(l.name,l.id));
    field('Ubicación',location,form);form.append(load,area,feedback);body.append(form);
    let rows=[],inputs=[],pending=null,busy=false,stage=0,previewButton,confirmButton,notes;
    const lock=value=>{for(const input of form.querySelectorAll('input,select,textarea,button'))input.disabled=value;if(!value)for(const item of inputs)if(!item.row.eligible){item.check.disabled=true;item.input.disabled=true;}};
    const send=async()=>{
        if(busy)return;let confirmed=false;busy=true;lock(true);feedback.textContent='Registrando la misma operación…';onPending(pending);
        try{const result=(await api('products/admin-table/stock/confirm','POST',pending)).data;confirmed=true;pending=null;onPending(null);await onSuccess(result);}
        catch(e){if(confirmed){feedback.textContent='La operación ya fue registrada. Recarga el listado; no vuelvas a capturar esta entrada.';return;}feedback.textContent=e.message;if(e.status>=400&&e.status<500){pending=null;onPending(null);stage=0;lock(false);if(confirmButton)confirmButton.hidden=true;if(previewButton)previewButton.hidden=false;}
            else{feedback.textContent+=' Sin confirmación: conserva esta pantalla y reintenta la misma operación.';confirmButton.hidden=false;confirmButton.disabled=false;confirmButton.textContent='Reintentar misma operación';}}
        finally{busy=false;}
    };
    load.addEventListener('click',async()=>{
        if(busy||pending)return;if(!location.value){feedback.textContent='Selecciona una ubicación.';return;}
        busy=true;lock(true);feedback.textContent='Consultando existencias…';area.replaceChildren();
        try{
            const data=(await api('products/admin-table/stock/preview','POST',{product_ids:roots,location_id:Number(location.value),mode})).data;rows=data.rows;inputs=[];stage=0;
            if(!rows.length){feedback.textContent='La selección no tiene referencias activas de inventario.';return;}
            const table=node('table'),head=node('tr');for(const h of ['Incluir','Producto / presentación','Unidad','Saldo conocido',mode==='receipt'?'Recibido':mode==='count'?'Contado':'Control','Revisión'])head.append(node('th',h));const thead=node('thead');thead.append(head);table.append(thead);const tbody=node('tbody');table.append(tbody);const wrap=node('div');wrap.style.overflowX='auto';wrap.append(table);area.append(wrap);
            const perRoot=new Map();for(const r of rows)perRoot.set(r.root_id,(perRoot.get(r.root_id)||0)+1);
            for(const row of rows){
                const tr=node('tr'),check=node('input'),input=node('input'),effect=node('td');check.type='checkbox';check.checked=row.eligible&&perRoot.get(row.root_id)===1;check.disabled=!row.eligible;check.setAttribute('aria-label','Incluir '+row.name+' '+row.presentation);input.type='text';input.inputMode='decimal';input.placeholder=mode==='receipt'?'Cantidad recibida':'Cantidad contada';input.setAttribute('aria-label',(mode==='receipt'?'Recibido de ':'Conteo de ')+row.name+' '+row.presentation);input.disabled=!row.eligible;input.maxLength=13;
                const a=node('td');a.append(check);tr.append(a,node('td',row.name+' · '+row.presentation+' · '+(row.sku||'Sin SKU')),node('td',row.unit),node('td',row.quantity==null?'Desconocido':row.quantity+(row.initial_balance_pending?' · Inicial pendiente':'')));
                const q=node('td');if(mode==='enable')q.textContent=row.tracks_inventory?'Ya activo':'Se activará';else q.append(input);tr.append(q,effect);if(!row.eligible)effect.textContent='Inactivo o con identificación individual: requiere su flujo especializado.';
                const edit=()=>{stage=0;if(confirmButton)confirmButton.hidden=true;if(previewButton)previewButton.hidden=false;};check.addEventListener('change',edit);input.addEventListener('input',()=>{if(input.value.trim())check.checked=true;edit();});tbody.append(tr);inputs.push({row,check,input,effect});
            }
            const all=node('input');all.type='checkbox';all.setAttribute('aria-label','Marcar todas las presentaciones aptas');all.checked=inputs.filter(i=>i.row.eligible).every(i=>i.check.checked);head.children[0].append(all);all.addEventListener('change',()=>{for(const item of inputs)if(item.row.eligible){item.check.checked=all.checked;item.check.dispatchEvent(new Event('change'));}});
            notes=node('textarea');notes.value=mode==='receipt'?'Recepción de mercancía desde catálogo':mode==='count'?'Conteo físico desde catálogo':'Activación de control desde catálogo';notes.maxLength=1000;field('Observaciones de la operación',notes,area);notes.addEventListener('input',()=>{stage=0;confirmButton.hidden=true;previewButton.hidden=false;});
            previewButton=node('button','Revisar cantidades');previewButton.type='button';previewButton.className='pc-button';confirmButton=node('button','Confirmar operación');confirmButton.type='submit';confirmButton.className='pc-button pc-primary';confirmButton.hidden=true;area.append(previewButton,confirmButton);
            previewButton.addEventListener('click',()=>{feedback.textContent='';try{const chosen=inputs.filter(i=>i.check.checked&&i.row.eligible);if(!chosen.length)throw Error('Marca al menos una referencia.');if(notes.value.trim().length<3)throw Error('Agrega una observación de al menos tres caracteres.');for(const item of inputs){if(item.check.checked&&item.row.eligible){try{item.effect.textContent=stockBatchReview(item.row,mode,item.input.value.replace(',','.'));}catch(error){item.input.focus();throw Error(item.row.name+' · '+item.row.presentation+': '+error.message);}}else if(item.row.eligible)item.effect.textContent='No se modificará.';}stage=1;confirmButton.hidden=false;previewButton.hidden=true;feedback.textContent='Revisa los cambios por presentación y pulsa Confirmar operación.';}catch(e){feedback.textContent=e.message;}});
            feedback.textContent='Captura y revisa antes de confirmar. El control se activará únicamente en las referencias marcadas.';
        }catch(e){feedback.textContent=e.message;}finally{busy=false;lock(false);for(const item of inputs)if(!item.row.eligible){item.check.disabled=true;item.input.disabled=true;}}
    });
    location.addEventListener('change',()=>{area.replaceChildren();rows=[];inputs=[];stage=0;feedback.textContent='Vuelve a cargar los productos para esta ubicación.';});
    form.addEventListener('submit',async e=>{e.preventDefault();if(pending)return send();if(stage!==1||busy)return;pending={request_id:crypto.randomUUID(),product_ids:[...roots],location_id:Number(location.value),mode,notes:notes.value.trim(),rows:inputs.filter(i=>i.check.checked&&i.row.eligible).map(i=>({product_id:i.row.product_id,version:i.row.version,...(mode==='enable'?{}:{quantity:i.input.value.replace(',','.')})}))};await send();});
}
