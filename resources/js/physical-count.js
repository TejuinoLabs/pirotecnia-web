import {formatInventoryQuantity as quantity} from './inventory-quantity.js';

// Only a preview; all stock arithmetic and permissions are checked again by the server.
export function physicalCountMilli(value) {
    const text=String(value).trim().replace(',', '.');
    if(!/^\d+(?:\.\d{1,3})?$/.test(text))throw Error('Captura una cantidad igual o mayor que cero, con hasta tres decimales.');
    const [whole,fraction='']=text.split('.');const milli=Number(whole)*1000+Number(fraction.padEnd(3,'0'));
    if(!Number.isSafeInteger(milli))throw Error('La cantidad es demasiado grande.');return milli;
}
export function physicalCountDifference(registered,counted,known=true){
    if(String(counted).trim()==='')return 'Captura el conteo físico';
    const difference=physicalCountMilli(counted)-physicalCountMilli(registered);
    return (known?'Diferencia preliminar: ':'Primer registro · diferencia preliminar: ')+(difference>0?'+':'')+quantity((difference/1000).toFixed(3));
}
const element=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;};
const areas={polvorin:'Polvorín',stand:'Puesto',raw_material:'Materia prima'};

export function physicalCountEditor({api,dialog,content,catalogs,onSaved,onFeedback}){
    let context=null,sequence=0,busy=false,pending=null,saved=false,trigger=null,options={},productId,locationId,form,input,notes,feedback,save,reload,next,difference,readout,loose,looseToggle,looseDetails,purpose,productTitle,placeTitle,unit,registered,chooseArea;
    const closeButton=document.getElementById('inventory-dialog-close');
    const field=(title,control,parent)=>{const label=element('label');label.append(element('span',title),control);parent.append(label);return control;};
    const button=(title,action,parent,cls='pc-button')=>{const b=element('button',title,cls);b.type='button';b.addEventListener('click',action);parent.append(b);return b;};
    function status(message,state='idle'){feedback.textContent=message;feedback.dataset.state=state;dialog.dataset.countState=state;}
    function dirty(){return input.value!==''||notes.value.trim()!==''||looseToggle?.checked;}
    function controls(){save.disabled=busy||!context||saved||dialog.dataset.countState==='conflict';save.textContent=pending?'Recuperar mismo conteo':'Registrar conteo';closeButton.disabled=Boolean(busy&&pending);reload.hidden=dialog.dataset.countState!=='conflict'&&dialog.dataset.countState!=='load-error';next.hidden=!saved||!options.queue?.some(id=>Number(id)!==Number(productId)&&options.queue.indexOf(id)>options.queue.findIndex(x=>Number(x)===Number(productId)));}
    function preview(){try{difference.textContent=physicalCountDifference(context?.quantity??0,input.value,context?.registered);difference.dataset.direction=input.value===''?'none':String(Math.sign(physicalCountMilli(input.value)-physicalCountMilli(context?.quantity??0)));input.removeAttribute('aria-invalid');}catch(e){difference.textContent=e.message;difference.dataset.direction='invalid';}}
    function changed(){if(saved||pending||busy)return;preview();if(dialog.dataset.countState!=='conflict')status(dirty()?'Cambios pendientes de registrar.':'Sin cambios.');controls();}
    async function load(preserve=false){
        const current=++sequence;context=null;busy=true;for(const e of [input,notes,loose,purpose])e.disabled=true;status('Consultando existencia registrada…','loading');controls();
        try{
            const data=await api(`inventory/balances/${productId}?location_id=${locationId}`);if(current!==sequence)return;
            if(Number(data.product_id)!==Number(productId)||Number(data.location_id)!==Number(locationId))throw Error('La respuesta no corresponde a la referencia seleccionada.');
            context=data;productTitle.textContent=data.product.name;placeTitle.textContent=[areas[data.location.area]||'Área de inventario',data.location.name].join(' · ');
            const labels=[...new Set(data.presentations.map(p=>p.name))];unit.textContent=data.inventory_pack_size>1?'Paquetes cerrados · '+data.inventory_pack_size+' '+(data.product.open_unit_name||'unidades sueltas')+' por paquete':'Unidad de conteo: '+(data.product.unit||'Sin configurar');
            registered.textContent=labels.length?'Presentación: '+labels.join(' / '):'Presentación de inventario: '+(data.product.unit||'Sin configurar');
            if(labels.length>1)registered.textContent+=' · comparten esta referencia física; no se convierten cantidades.';
            readout.textContent=data.registered?quantity(data.quantity)+' '+(data.product.unit||''):'Sin registro';
            if(data.initial_balance_pending)readout.append(element('small','Saldo inicial por conciliar'));
            form.querySelector('[data-count-advanced]').hidden=!data.can_initial;
            purpose.replaceChildren();for(const [value,label] of [['correction','Conteo físico'],...(data.can_initial?[['initial','Carga inicial sin movimientos anteriores']]:[])]){const option=element('option',label);option.value=value;purpose.append(option);}
            looseDetails.hidden=data.inventory_pack_size<=1;looseToggle.disabled=looseDetails.hidden;
            form.querySelector('[data-count-loose-label]').textContent='Contar también '+(data.product.open_unit_name||'unidades sueltas');
            form.querySelector('[data-count-loose-recorded]').textContent='Sueltos registrados: '+quantity(data.loose_quantity)+' '+(data.product.open_unit_name||'unidades');
            if(!preserve){input.value='';notes.value='';loose.value='';looseToggle.checked=false;loose.disabled=true;form.querySelector('[data-count-loose-field]').hidden=true;}
            if(!data.product.tracks_inventory||data.product.tracks_individual_assets){context=null;status(data.product.tracks_individual_assets?'Este producto se controla por unidades identificadas. Utiliza el flujo de activos y sus autorizaciones.':'El producto no controla inventario.','load-error');}
            else { chooseArea.hidden=true; status(preserve?'Saldo actualizado. Conservamos tu captura; revisa la diferencia antes de registrar.':'Sin cambios. Captura la existencia que contaste.'); }
            preview();if(context){input.focus();input.select();}
        }catch(e){if(current===sequence)status(e.status>=500?'No pudimos consultar el saldo. Puedes volver a intentar.':e.message,'load-error');}
        finally{if(current===sequence){busy=false;if(context){for(const e of [input,notes,purpose])e.disabled=false;loose.disabled=!looseToggle.checked;}controls();if(context){input.focus();input.select();}}}
    }
    function invalid(control,message){control.setAttribute('aria-invalid','true');status(message,'validation-error');control.focus();}
    async function submit(event){
        event.preventDefault();if(busy||saved||(!context&&!pending)||dialog.dataset.countState==='conflict')return;
        if(!pending){
            status('Validando conteo…','validating');
            try{physicalCountMilli(input.value);}catch(e){invalid(input,e.message);return;}
            const observations=notes.value.trim();
            if(observations.length>2000){invalid(notes,'Las observaciones admiten hasta 2,000 caracteres en total.');return;}
            const payload={product_id:Number(productId),location_id:Number(locationId),purpose:purpose.value,expected_quantity:String(context.quantity),expected_version:context.version,quantity:input.value.trim().replace(',','.'),notes:observations};
            if(looseToggle.checked){try{physicalCountMilli(loose.value);}catch(e){invalid(loose,e.message);return;}payload.loose_quantity=loose.value.trim().replace(',','.');}
            pending={key:crypto.randomUUID(),payload};
        }
        busy=true;dialog.dataset.pending='true';for(const n of form.elements)n.disabled=true;status('Guardando conteo…','saving');controls();
        try{
            const result=await api('inventory/counts','POST',pending.payload,pending.key);
            if(Number(result.product_id)!==Number(productId)||Number(result.location_id)!==Number(locationId)||result.quantity===undefined)throw Error('No se pudo confirmar el resultado.');
            pending=null;dialog.dataset.pending='';saved=true;status('Conteo registrado. Existencia confirmada: '+quantity(result.quantity)+' '+context.product.unit+(result.reconciled_sale_lines?' · Ventas pendientes conciliadas: '+result.reconciled_sale_lines:''),'saved');
            controls();
            // Refresh failure is not a failed write: never resend a count already confirmed.
            try{await onSaved?.(result);}catch{status('Conteo registrado. La tabla no se pudo actualizar; vuelve a consultar las existencias.','saved');}
            onFeedback?.('Conteo registrado para '+context.product.name+'.');
        }catch(e){
            if([400,401,403,404,409,422,419,429].includes(e.status)){
                pending=null;dialog.dataset.pending='';for(const n of form.elements)n.disabled=false;loose.disabled=!looseToggle.checked;
                status(e.status===409?'El saldo cambió. Conservamos tu captura: consulta el saldo actualizado antes de registrar.':e.message,e.status===409?'conflict':'validation-error');
                const first=Object.keys(e.fields||{})[0];const target={quantity:input,notes:notes,loose_quantity:loose}[first];if(target)target.setAttribute('aria-invalid','true');
            }else status('No pudimos confirmar el resultado. Conservamos el mismo conteo: usa «Recuperar mismo conteo» para evitar duplicados.','connection-error');
        }finally{busy=false;controls();if(saved){next.disabled=false;next.hidden?closeButton.focus():next.focus();}else if(pending){save.disabled=false;save.focus();}}
    }
    function cancel(event){if(pending){event?.preventDefault();return;}if(!saved&&dirty()&&!window.confirm('¿Descartar el conteo capturado? No se ha registrado.')){event?.preventDefault();return;}dialog.close();}
    dialog.addEventListener('keydown',event=>{if(event.key==='Escape'&&dialog.classList.contains('physical-count-dialog')){event.preventDefault();event.stopPropagation();cancel(event);}});
    const onCancel=event=>{if(!dialog.classList.contains('physical-count-dialog'))return;event.preventDefault();cancel(event);};dialog.addEventListener('cancel',onCancel);
    // Prevent the generic dialog close handler from discarding a contextual draft.
    closeButton.addEventListener('click',event=>{if(!dialog.classList.contains('physical-count-dialog'))return;event.preventDefault();event.stopImmediatePropagation();cancel();},true);
    dialog.addEventListener('close',()=>{if(!dialog.classList.contains('physical-count-dialog'))return;sequence++;dialog.classList.remove('physical-count-dialog');delete dialog.dataset.countState;delete dialog.dataset.pending;trigger?.isConnected?trigger.focus():document.querySelector(`[data-product-id="${productId}"] [data-physical-count-cell]`)?.focus();});
    window.addEventListener('beforeunload',event=>{if(dialog.open&&dialog.classList.contains('physical-count-dialog')&&(pending||(!saved&&dirty()))){event.preventDefault();event.returnValue='';}});
    function open(id,location,settings={}){
        if(dialog.open&&pending)return;
        options=settings;trigger=settings.trigger||document.activeElement;productId=id;locationId=location;context=null;pending=null;saved=false;busy=false;sequence++;
        dialog.classList.add('physical-count-dialog');dialog.dataset.pending='';document.getElementById('inventory-dialog-title').textContent='Actualizar existencia';content.replaceChildren();
        form=element('form',undefined,'physical-count-editor');form.noValidate=true;form.addEventListener('submit',submit);content.append(form);
        productTitle=element('h3','Selecciona una referencia');placeTitle=element('p','');registered=element('p','');unit=element('p','','count-unit');form.append(productTitle,registered,placeTitle);
        chooseArea=element('div',undefined,'count-context-choices');form.append(chooseArea);
        const choices=[];if(!id){const p=element('select');p.name='count-product';p.append(new Option('Selecciona un producto',''));for(const row of catalogs.products.filter(p=>p.tracks_inventory&&!p.tracks_individual_assets))p.append(new Option(row.name,row.id));field('Producto',p,chooseArea);p.addEventListener('change',()=>{productId=p.value;void ready();});choices.push(p);}
        if(!location){const places=catalogs.inventory_locations.filter(l=>['warehouse','stand'].includes(l.type)&&(!settings.inventoryArea||(l.type==='stand'?'stand':l.inventory_area)===settings.inventoryArea));if(places.length===1)locationId=places[0].id;else{const p=element('select');p.name='count-location';p.append(new Option('Selecciona la ubicación',''));for(const l of places)p.append(new Option((areas[l.inventory_area]||areas[l.type]||'Inventario')+' · '+l.name,l.id));field('Ubicación',p,chooseArea);p.addEventListener('change',()=>{locationId=p.value;void ready();});choices.push(p);}}
        const values=element('div',undefined,'count-values'),system=element('section');system.append(element('span','Existencia registrada'));readout=element('strong','—');system.append(readout);values.append(system);const main=element('div');input=element('input');input.name='quantity';input.inputMode='decimal';input.type='text';input.autocomplete='off';input.maxLength=18;input.addEventListener('keydown',event=>{if(event.key==='Enter'&&!event.isComposing){event.preventDefault();if(!save.disabled)form.requestSubmit(save);}});input.setAttribute('aria-describedby','count-unit count-difference');field('Existencia física contada',input,main);unit.id='count-unit';main.append(unit);values.append(main);form.append(values);difference=element('p','Captura el conteo físico','count-difference');difference.id='count-difference';difference.setAttribute('aria-live','polite');form.append(difference);
        const additional=element('details');additional.append(element('summary','Agregar observaciones (opcional)'));notes=element('textarea');notes.name='notes';notes.rows=2;notes.maxLength=2000;field('Observaciones del conteo',notes,additional);form.append(additional);
        looseDetails=element('details');looseDetails.hidden=true;looseDetails.append(element('summary','Paquetes abiertos y unidades sueltas'));const toggleLabel=element('label',undefined,'count-check');looseToggle=element('input');looseToggle.type='checkbox';looseToggle.name='count_loose';const toggleText=element('span');toggleText.dataset.countLooseLabel='';toggleLabel.append(looseToggle,toggleText);looseDetails.append(toggleLabel);const recordedLoose=element('p');recordedLoose.dataset.countLooseRecorded='';looseDetails.append(recordedLoose);loose=element('input');loose.type='text';loose.name='loose_quantity';loose.inputMode='decimal';loose.disabled=true;const looseBox=element('div');looseBox.dataset.countLooseField='';looseBox.hidden=true;field('Unidades sueltas contadas',loose,looseBox);looseDetails.append(looseBox);form.append(looseDetails);looseToggle.addEventListener('change',()=>{loose.disabled=!looseToggle.checked;looseBox.hidden=!looseToggle.checked;changed();if(looseToggle.checked)loose.focus();});
        const advanced=element('details');advanced.dataset.countAdvanced='';advanced.append(element('summary','Opciones del conteo'));purpose=element('select');purpose.name='purpose';field('Tipo de registro',purpose,advanced);advanced.append(element('p','El conteo registra la diferencia en Kardex. No es una entrada, salida ni transferencia.','count-help'));form.append(advanced);
        feedback=element('p','','count-feedback');feedback.id='count-feedback';feedback.tabIndex=-1;feedback.setAttribute('role','status');feedback.setAttribute('aria-live','polite');form.append(feedback);for(const e of [input,notes,loose]){e.setAttribute('aria-errormessage',feedback.id);e.addEventListener('input',()=>{e.removeAttribute('aria-invalid');changed();});}
        const actions=element('div',undefined,'count-actions');button('Cancelar',cancel,actions);save=element('button','Registrar conteo','count-primary');save.type='submit';actions.append(save);form.append(actions);reload=button('Consultar saldo actualizado',()=>void load(true),form);reload.hidden=true;next=button('Revisar siguiente producto',()=>{const index=options.queue.findIndex(id=>Number(id)===Number(productId));const id=options.queue[index+1];if(id)open(id,locationId,{...options,trigger});},form);next.hidden=true;
        if(!dialog.open)dialog.showModal();
        async function ready(){if(productId&&locationId)await load();else{context=null;for(const e of [input,notes,loose,purpose])e.disabled=true;status('Selecciona únicamente los datos que faltan para este conteo.');controls();}}
        void ready();if(choices.length)choices[0].focus();
    }
    const viewport=()=>{if(!dialog.open||!dialog.classList.contains('physical-count-dialog'))return;const v=window.visualViewport;if(v&&v.height<innerHeight-100){dialog.style.maxHeight=Math.max(120,v.height-12)+'px';dialog.style.top=(v.offsetTop+6)+'px';dialog.style.bottom='auto';dialog.style.margin='0 auto';}else for(const key of ['max-height','top','bottom','margin'])dialog.style.removeProperty(key);};
    window.visualViewport?.addEventListener('resize',viewport);
    window.visualViewport?.addEventListener('scroll',viewport);
    dialog.addEventListener('close',()=>{for(const key of ['max-height','top','bottom','margin'])dialog.style.removeProperty(key);});
    return {open};
}
