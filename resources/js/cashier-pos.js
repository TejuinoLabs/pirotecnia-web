import './administrative-workflows.js';
import { watchPosViewport } from './pos-viewport.js';
import { posPreferences } from './pos-preferences.js';
import { createLiveSearch } from './live-search.js';

// Preferences contain only accessibility options, keyed to the signed-in user.
window.cashierPOS = (user, review, own, record) => ({
 ...window.administrativeWorkflow('cashier', review, own),
 async run(f){if(this.busy)return;this.busy=true;this.error='';try{await f();}catch(e){this.error=e.status?e.message:'Sin conexión o respuesta no válida. Conservamos el borrador; vuelve a intentar.';}finally{this.busy=false;}},
 viewportCleanup:null,keyboardOpen:false,searchKeyboard:false,
 paymentOpen:false,cashReceived:'',paymentError:'',mobilePane:'catalog',category:'',viewport:window.innerWidth,dialogTrigger:null,
 pdfBusy:false,pdfError:'',
 stockSaving:false,stockCount:'',stockReason:'',stockStatus:'',priceSaving:false,priceDraft:null,priceInput:'',priceError:'',blockedProduct:null, canRecord:record, saleMode:false, group:'all', settings:false, history:false, confirming:false, pending:null, catalogPage:1,
 catalogSearch:null,catalogLoading:false,
 visibleProducts:[], catalogLocation:null, prefs:posPreferences(), prefError:'', status:'',
 async init(){
  try{const p=JSON.parse(localStorage.getItem('pos.accessibility.'+user)||'{}'); this.prefs=posPreferences(p);}catch(e){this.prefError='No se pudo leer la configuración local.';}
  document.body.classList.add('pos-workspace');
  this.$nextTick(()=>{if(!this.$root?.isConnected)return;this.viewportCleanup=watchPosViewport(this.$root,state=>{this.keyboardOpen=state.keyboard;this.searchKeyboard=state.searchKeyboard;});});
  const d=new Date(); this.form.date=[d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
  await this.run(async()=>{if(this.canRecord)await this.catalog();await this.load();});
 },
 preference(){try{localStorage.setItem('pos.accessibility.'+user,JSON.stringify(this.prefs));this.prefError='';}catch(e){this.prefError='No se pudo guardar la configuración en este navegador.';}},
 get visualMode(){return !this.prefs.enabled?'standard':this.prefs.size===2?'xl':'accessible';},
 matchLabel(p){const m=p.search_match;if(!m||m.kind==='name')return '';return (m.exact_code?'Código de presentación':({alias:'Coincide con',family:'Familia',keyword:'Palabra clave',category:'Categoría',presentation:'Presentación'}[m.kind]||'Coincidencia'))+': '+m.term;},
 get itemCount(){return this.form.items.reduce((sum,line)=>sum+line.count,0);},
 get columns(){const w=this.viewport/Math.max(1,parseFloat(getComputedStyle(document.documentElement).fontSize)/16),mode=this.visualMode;const cap=mode==='standard'?(w>=1800?6:w>=1300?4:w>=900?3:w>=600?3:w>=350?2:1):mode==='xl'?(w>=1000?2:1):(w>=1600?4:w>=900?2:w>=600?2:1);return Math.max(1,Math.min(this.prefs.columns||cap,cap));},
 get cashCents(){const raw=this.cashReceived.trim().replace(',','.');return /^\d{1,9}(?:\.\d{1,2})?$/.test(raw)?this.cents(raw):0n;},
 get change(){return this.cashCents>this.total?this.cashCents-this.total:0n;},
 get cashShortage(){return this.total>this.cashCents?this.total-this.cashCents:0n;},
 get cashSuggestions(){return [...new Set([this.total,...[5000n,10000n,20000n,50000n].map(step=>(this.total+step-1n)/step*step)].map(String))];},
 setPreset(mode){this.prefs.enabled=mode!=='standard';this.prefs.size=mode==='xl'?2:1;this.prefs.text=1;this.prefs.image=1;this.prefs.buttons=1;this.prefs.columns=0;this.preference();},
 toggleAccessibility(){this.prefs.enabled=!this.prefs.enabled;this.preference();},
 showDialog(name,focus){this.dialogTrigger=document.activeElement;this.$nextTick(()=>{this.$refs[name].showModal();if(focus)this.$refs[focus]?.focus();});},
 closeDialog(name){this.$refs[name].close();if(this.dialogTrigger?.isConnected)this.dialogTrigger.focus();},
 openSettings(){this.settings=true;this.showDialog('settingsDialog');},
 closeSettings(){this.settings=false;this.closeDialog('settingsDialog');},
 openClient(){if(!this.locked)this.showDialog('clientDialog','clientInput');},
 clearSearch(){this.q='';this.$refs.searchInput?.focus({preventScroll:true});return this.search();},
 changeCategory(){return this.search();},
 openPayment(){if(this.pending){this.paymentOpen=true;this.showDialog('paymentDialog');return;}if(this.locked)return;if(this.hasPendingPrices||!this.form.items.length||!this.form.warehouse_location_id){this.error=this.hasPendingPrices?'Asigna los precios pendientes desde el carrito.':'Selecciona un punto de venta y agrega al menos un artículo.';this.mobilePane='cart';return;}this.form.client_name=this.form.client_name.trim()||'Venta al público';this.cashReceived=this.money(this.total).slice(1);this.paymentError='';this.paymentOpen=true;this.showDialog('paymentDialog','cashInput');},
 closePayment(){if(this.pending||this.busy){this.paymentError='Recupera el comprobante de la misma operación antes de cerrar.';return;}this.paymentOpen=false;this.closeDialog('paymentDialog');},
 async confirmPayment(){if(!this.pending&&this.cashShortage>0n){this.paymentError='El efectivo recibido no cubre el total.';return;}await this.save(true);if(!this.pending&&this.selected?.receipt){this.paymentOpen=false;this.closeDialog('paymentDialog');this.$nextTick(()=>this.$refs.receiptTitle?.focus());}},
 newSale(){if(this.pending)return;this.selected=null;this.history=false;this.mobilePane='catalog';if(!this.form.items.length){this.form.client_name='';this.cashReceived='';}this.$nextTick(()=>this.$refs.searchInput?.focus());},
 get locked(){return this.catalogLoading||this.busy||this.pending!==null||this.priceDraft!==null;},
 get hasPendingPrices(){return this.form.items.some(l=>l.price_pending===true||l.unit_price==null);},
 get total(){return this.form.items.reduce((n,l)=>n+(l.price_pending||l.unit_price==null?0n:this.cents(l.unit_price)*BigInt(l.count)),0n);},
 cents(price){const [whole,decimal='']=String(price).split('.');return BigInt(whole)*100n+BigInt(decimal.padEnd(2,'0').slice(0,2));},
 priceOptions(p){return p.price_options?.length?p.price_options:[{key:'unit',label:'Unidad',unit_price:p.unit_price,unit_name:p.unit,units:1}];},
 presentationKey(p,o){return o.presentation_id?'presentation:'+o.presentation_id:'product:'+(o.product_id||p.product_id||p.id);},
 presentationOptions(p){const seen=new Set();return this.priceOptions(p).filter(o=>{const key=this.presentationKey(p,o);if(seen.has(key))return false;seen.add(key);return true;});},
 presentationName(p,o=this.offer(p)){return o.presentation_name||p.unit||o.presentation||o.label;},
 rateLabel(o){return o.price_tier_label||({unit:'Precio base',package:'Paquete',wholesale_package:'Paquete mayoreo',distributor:'Distribuidor'}[o.price_tier||o.key])||o.label;},
 presentationRates(p){const key=this.presentationKey(p,this.offer(p));return this.priceOptions(p).filter(o=>this.presentationKey(p,o)===key);},
 selectPresentation(p,key){if(this.locked)return;const options=this.priceOptions(p).filter(o=>this.presentationKey(p,o)===key);p.selected_tier=(options.find(o=>(o.price_tier||o.key)==='unit')||options[0])?.key;this.error='';this.blockedProduct=null;},
 refreshCatalog(){if(!this.canRecord||!this.context||this.locked||document.visibilityState==='hidden')return;return this.search();},
 offer(p){return this.priceOptions(p).find(o=>o.key===(p.selection_key||p.price_tier||p.selected_tier))||this.priceOptions(p)[0];},
 count(id,tier='unit'){return this.form.items.find(l=>l.product_id===id&&(l.price_tier||'unit')===tier)?.count||0;},
 cardCount(p){const o=this.offer(p);return this.count(o.product_id||p.product_id||p.id,o.price_tier||o.key);},
 setCardQuantity(p,value){if(this.locked)return;const quantity=Number(value);if(String(value).trim()===''||!Number.isInteger(quantity)||quantity<0||quantity>999999){this.error='Ingresa una cantidad entera entre 0 y 999999.';return;}const current=this.cardCount(p);if(quantity>current){this.add(p,quantity-current);return;}if(quantity===current)return;const o=this.offer(p),id=o.product_id||p.product_id||p.id,tier=o.price_tier||o.key,line=this.form.items.find(l=>l.product_id===id&&(l.price_tier||'unit')===tier);if(!line)return;if(quantity===0)this.form.items=this.form.items.filter(l=>l!==line);else line.count=quantity;this.error='';this.status=quantity===0?'✓ '+p.name+' · '+(o.presentation||o.label)+' retirado del carrito.':'✓ '+p.name+' · '+(o.presentation||o.label)+': '+quantity+' en el carrito.';},
 catalogQuery(page=1){return {q:this.q.trim(),category:this.category,group:this.group,page,location:this.form.warehouse_location_id};},
 searchController(){
  if(!this.catalogSearch)this.catalogSearch=createLiveSearch({
   request:query=>this.api('/context?'+new URLSearchParams({group:query.group,q:query.q,page:query.page,...(query.category?{category_id:query.category}:{}),...(query.location?{location_id:query.location}:{})})),
   apply:(c,query)=>{this.context=c.data;this.visibleProducts=this.context.products.data.map(p=>({...p,selected_tier:(p.search_match?.exact_code&&p.search_match.presentation_id?p.price_options?.find(o=>Number(o.presentation_id)===Number(p.search_match.presentation_id)&&(o.price_tier||o.key)==='unit')?.key:null)||p.price_options?.[0]?.key||'unit',photoFailed:false}));this.catalogPage=query.page;this.catalogLocation=this.context.selected_location_id??(this.context.locations.length===1?this.context.locations[0].id:null);if(this.context.selected_location_id)this.form.warehouse_location_id=this.context.selected_location_id;if(this.context.locations.length===1)this.form.warehouse_location_id??=this.context.locations[0].id;},
   error:e=>{this.error=e.message||'No se pudo actualizar el catálogo. Vuelve a buscar.';},
   busy:value=>{this.catalogLoading=value;},
  });return this.catalogSearch;
 },
 catalog(page=1){return this.searchController().run(this.catalogQuery(page));},
 queueSearch(){if(this.busy||this.pending||this.priceDraft)return;this.error='';this.blockedProduct=null;this.searchController().schedule(this.catalogQuery());},
 destroy(){this.viewportCleanup?.();this.catalogSearch?.dispose();document.body.classList.remove('pos-workspace','pos-sale-mode');},
 async changeLocation(id){if(this.locked){this.form.warehouse_location_id=this.catalogLocation;return;}if(this.form.items.length&&!window.confirm('Cambiar de punto descartará este borrador. ¿Continuar?')){this.form.warehouse_location_id=this.catalogLocation;return;}this.form.items=[];this.form.warehouse_location_id=id;this.visibleProducts=[];await this.run(()=>this.catalog());},
 async changeGroup(value){if(this.busy)return;this.group=value;await this.search();},
 async toggleSaleMode(){this.saleMode=!this.saleMode;document.body.classList.toggle('pos-sale-mode',this.saleMode);if(!this.saleMode&&document.fullscreenElement){try{await document.exitFullscreen();}catch{}}},
 async fullscreen(){this.saleMode=true;document.body.classList.add('pos-sale-mode');try{await document.documentElement.requestFullscreen();}catch{this.status='Modo venta activado. El navegador no permitió ocultar sus controles.';}},
 async search(scan=false){if(this.busy||this.pending||this.priceDraft)return;this.error='';const query=this.catalogQuery();const applied=await this.searchController().run(query);if(!applied||!scan||this.locked)return;const matches=[];for(const p of this.visibleProducts)for(const o of this.priceOptions(p))if([o.reference,o.barcode,o.qr_code].includes(query.q)&&!matches.some(m=>(m.o.product_id||m.p.id)===(o.product_id||p.id)))matches.push({p,o});if(matches.length===1){const {p,o}=matches[0];p.selected_tier=o.key;this.add(p);}else if(matches.length>1)this.status='Varias referencias coinciden con el código; selecciona la presentación.';},
 async catalogNext(delta){await this.run(()=>this.catalog(this.catalogPage+delta));},
 stockState(p,o,amount=0,editing=false){
  const tracks=(o.tracks_inventory??p.tracks_inventory)===true,untracked=(o.tracks_inventory??p.tracks_inventory)===false,stockId=o.product_id||p.product_id||p.id,tier=o.price_tier||o.key;
  const units=Number(o.units||1),availableUnits=o.available_units==null?null:Number(o.available_units);
  const requestedUnits=this.form.items.filter(l=>l.product_id===stockId&&!(editing&&(l.price_tier||'unit')===tier)).reduce((n,l)=>n+Number(l.count)*Number(l.offer_units||1),0)+Number(amount)*units;
  const available=availableUnits===null?null:availableUnits/units,requested=requestedUnits/units,missing=available===null?0:Math.max(0,requested-available);
  return {tracks,untracked,available,requested,missing,warning:tracks&&available!==null&&missing>0,unregistered:tracks&&o.inventory_registered===false,location:this.context?.locations?.find(l=>l.id===this.form.warehouse_location_id)?.name||'Punto de venta seleccionado'};
 },
 stockMessage(s){if(s.untracked)return 'Sin control de stock; existencias no verificables. '+s.location;if(!s.tracks||s.available===null)return '';return (s.unregistered?'Inventario no registrado. ':'')+(s.missing>0?`Existencias insuficientes: tienes ${Number(s.available.toFixed(3))} presentaciones registradas y solicitas ${Number(s.requested.toFixed(3))}. Faltan ${Number(s.missing.toFixed(3))}. `:`Disponibles: ${Number(s.available.toFixed(3))}. `)+s.location;},
 lineStock(l){return this.stockState(l,this.offer(l));},
 add(p,amount=1){
  if(this.locked)return;const o=this.offer(p),id=o.product_id||p.product_id||p.id;
  if(p.can_sell===false||o.can_sell===false){this.error=p.name+' · '+this.presentationName(p,o)+': '+(o.sale_blockers?.length?o.sale_blockers:(p.sale_blockers||['Selecciona el punto de venta y revisa la configuración del producto.'])).join(' ');this.blockedProduct=id;return;}
  amount=Number(amount);if(!Number.isInteger(amount)||amount<1||amount>999999){this.error='Ingresa una cantidad entera entre 1 y 999999.';return;}
  const line=this.form.items.find(l=>l.product_id===id&&(l.price_tier||'unit')===(o.price_tier||o.key));
  if((line?.count||0)+amount>999999){this.error='Máximo 999999 por presentación.';return;}
  if(line?.price_pending){this.appendLine(p,o,amount,{pending:true});return;}
  const missing=this.cents(o.unit_price||'0')<=0n,stock=this.stockState(p,o,amount);
  if((missing&&!line?.entered_price)||stock.warning){this.openResolution(p,o,amount,false);return;}
  this.appendLine(p,o,amount);
 },
 openResolution(p,o,amount,edit=false){
  const id=o.product_id||p.product_id||p.id,line=this.form.items.find(l=>l.product_id===id&&(l.price_tier||'unit')===(o.price_tier||o.key));
  if(line&&!edit){amount+=line.count;edit=true;}
  this.stockCount='';this.stockReason='';this.stockStatus='';
  this.priceDraft={product:{...p},offer:{...o},amount,edit,stock:this.stockState(p,o,amount,edit),request:null};
  this.priceInput=(this.cents(o.unit_price||'0')<=0n||this.context?.can_override_prices?line?.entered_price:null)||(this.cents(o.unit_price||'0')>0n?o.unit_price:'');this.priceError='';
  this.$nextTick(()=>{this.$refs.priceDialog.showModal();this.$refs.priceInput.focus();});
 },
 editPrice(l){if(!this.locked)this.openResolution(l,this.offer(l),l.count,true);},
 appendLine(p,o,amount,options={}){
  const id=o.product_id||p.product_id||p.id,tier=o.price_tier||o.key,l=this.form.items.find(l=>l.product_id===id&&(l.price_tier||'unit')===tier);
  if(!l&&this.form.items.length>=50){this.error='Máximo 50 presentaciones distintas por venta.';return;}
  const count=options.edit?amount:(l?.count||0)+amount;if(count>999999){this.error='Máximo 999999 por presentación.';return;}
  const next={...p,...(l||{}),id,product_id:id,selection_key:o.key,price_tier:tier,...(o.presentation_id?{presentation_id:o.presentation_id}:{}),presentation_label:o.presentation||o.label,unit:o.label,offer_units:Number(o.units||1),count};
  if(options.pending){next.price_pending=true;next.unit_price=null;delete next.entered_price;delete next.price_override;delete next.expected_unit_price;}
  else if(options.price!==undefined){next.price_pending=false;next.unit_price=options.price;delete next.entered_price;delete next.price_override;delete next.expected_unit_price;
   if(options.manual){next.entered_price=options.price;if(this.cents(o.unit_price||'0')>0n){next.price_override=true;next.expected_unit_price=o.unit_price;}}
  }else if(!l){next.unit_price=o.unit_price;next.price_pending=false;}
  if(l)Object.assign(l,next);else this.form.items.push(next);
  if(l){for(const key of ['entered_price','price_override','expected_unit_price'])if(!(key in next))delete l[key];}
  this.error='';this.blockedProduct=null;this.status='✓ '+p.name+' · '+(o.presentation||o.label)+': '+count+' en el carrito.';
 },
 async requestStockCount(){
  if(!this.priceDraft||this.stockSaving||!this.context?.can_request_stock)return;
  if(!/^\d{1,9}(?:\.\d{1,3})?$/.test(this.stockCount.trim())||this.stockReason.trim().length<5){this.stockStatus='Captura el conteo físico real y un motivo de al menos cinco caracteres.';return;}
  this.stockSaving=true;const d=this.priceDraft;
  try{d.stockRequest??={request_id:crypto.randomUUID(),product_id:d.offer.product_id||d.product.product_id||d.product.id,location_id:this.form.warehouse_location_id,quantity:this.stockCount.trim(),expected_quantity:String(d.offer.physical_stock||0),purpose:'correction',notes:this.stockReason.trim()};const result=(await this.api('/stock-requests','POST',d.stockRequest)).data;this.stockStatus='Solicitud #'+result.id+' enviada para revisión independiente. Las existencias no se modificaron.';}catch(e){this.stockStatus=e.message;}finally{this.stockSaving=false;}
 },
 async confirmPrice(saveCatalog=false){
  if(!this.priceDraft||this.priceSaving||this.pending)return;const raw=String(this.priceInput).trim().replace(',','.');
  if(!/^\d{1,9}(?:\.\d{1,2})?$/.test(raw)||this.cents(raw)<=0n){this.priceError='Captura un precio mayor a cero, con máximo dos decimales.';return;}
  const draft=this.priceDraft,o=draft.offer,price=this.money(this.cents(raw)).slice(1),configured=this.cents(o.unit_price||'0')>0n;
  if(configured&&this.cents(price)!==this.cents(o.unit_price)&&!this.context?.can_override_prices){this.priceError='Tu perfil permite usar el precio configurado; su modificación requiere autorización.';return;}
  if(saveCatalog){
   if(!this.context?.can_save_prices){this.priceError='No tienes permiso para modificar precios del catálogo.';return;}
   this.priceSaving=true;
   try{draft.request??={request_id:crypto.randomUUID(),location_id:this.form.warehouse_location_id,product_id:o.product_id||draft.product.product_id||draft.product.id,...(o.presentation_id?{presentation_id:o.presentation_id}:{}),price_tier:o.price_tier||o.key,expected_price:o.unit_price||'0.00',unit_price:price};
    const result=(await this.api('/prices','POST',draft.request)).data;
    for(const p of [...this.visibleProducts,...this.form.items])for(const offer of p.price_options||[]){if((offer.product_id||p.product_id||p.id)===result.product_id&&(offer.price_tier||offer.key)===result.price_tier){offer.unit_price=result.unit_price;offer.requires_price=false;}}
    o.unit_price=result.unit_price;
   }catch(e){this.priceError=e.message+' Puedes volver a pulsar Guardar para recuperar la misma operación.';return;}finally{this.priceSaving=false;}
  }
  const manual=!saveCatalog&&(!configured||this.cents(price)!==this.cents(o.unit_price));
  this.priceDraft=null;this.$refs.priceDialog.close();this.appendLine(draft.product,o,draft.amount,{edit:draft.edit,price:saveCatalog?o.unit_price:price,manual});
 },
 pendingPrice(){if(!this.priceDraft||this.priceSaving)return;const d=this.priceDraft;this.priceDraft=null;this.$refs.priceDialog.close();this.appendLine(d.product,d.offer,d.amount,{edit:d.edit,pending:true});},
 cancelPrice(){if(this.priceSaving)return;this.priceDraft=null;this.priceInput='';this.priceError='';this.$refs.priceDialog.close();},
 decrease(l){if(!this.locked&&l.count>1)l.count--;},
 remove(l){if(!this.locked&&window.confirm('¿Quitar '+l.name+' del borrador?'))this.form.items=this.form.items.filter(v=>v!==l);},
 async downloadReceipt(){if(this.pdfBusy||!this.selected?.receipt)return;const sale=this.selected.sale,receipt=this.selected.receipt;this.pdfBusy=true;this.pdfError='';try{const r=await fetch(this.base+'/sales/'+sale.id+'/receipt.pdf',{credentials:'same-origin',headers:{Accept:'application/pdf'}});if(!r.ok||!r.headers.get('Content-Type')?.includes('application/pdf'))throw Error('PDF no disponible');const url=URL.createObjectURL(await r.blob()),a=document.createElement('a');a.href=url;a.download='Nota-'+receipt.folio+'.pdf';document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),30000);}catch(e){this.pdfError='La venta está confirmada. No se pudo descargar la nota PDF; pulsa Descargar nota PDF para reintentar.';}finally{this.pdfBusy=false;}},
 async save(fromPayment=false){
  if(this.busy)return;
  if(!this.pending&&this.hasPendingPrices){this.error='Resuelve todos los precios pendientes antes de confirmar la venta.';return;}
  if(!this.pending){for(const l of this.form.items){const weight=String(l.unit_weight_kg??'').trim();if(weight&&!/^\d{1,5}(?:\.\d{1,3})?$/.test(weight)){this.error='El peso debe expresarse en kg, entre 0 y 99999.999, con máximo tres decimales.';return;}}if(!this.form.items.length||!this.form.client_name.trim()||!this.form.warehouse_location_id){this.error='Indica cliente, punto de venta y al menos un artículo.';return;}if(!fromPayment&&!window.confirm('Confirma únicamente si recibiste el efectivo. Total estimado: '+this.money(this.total)+' MXN. El servidor comprobará precio y existencia.'))return;
   if(fromPayment&&this.cashCents<this.total){this.paymentError='El efectivo recibido no cubre el total.';return;}
   this.pending={...(fromPayment?{cash_received_cents:Number(this.cashCents)}:{}),request_id:this.requestId,date:this.form.date,client_name:this.form.client_name.trim(),client_address:(this.form.client_address||'').trim(),client_phone:(this.form.client_phone||'').trim(),client_permit:(this.form.client_permit||'').trim(),warehouse_location_id:this.form.warehouse_location_id,method:'cash',expected_total_cents:Number(this.total),items:this.form.items.map(l=>({product_id:l.product_id,quantity:String(l.count),...(l.price_tier&&l.price_tier!=='unit'?{price_tier:l.price_tier}:{}),...(l.entered_price?{entered_price:l.entered_price}:{}),...(l.price_override?{price_override:true,expected_unit_price:l.expected_unit_price}:{}),...(l.presentation_id?{presentation_id:l.presentation_id}:{}),...(l.unit_weight_kg!==undefined&&l.unit_weight_kg!==null&&String(l.unit_weight_kg).trim()!==''?{unit_weight_kg:String(l.unit_weight_kg).trim()}:{} )}))};
  }
  await this.run(async()=>{try{const r=await this.api('/sales','POST',this.pending);this.selected=r.data;this.pending=null;this.requestId=crypto.randomUUID();this.form.items=[];this.form.client_address='';this.form.client_phone='';this.form.client_permit='';this.status='✓ Venta confirmada. Efectivo registrado. Comprobante disponible.';if((r.data.stock_reconciliation||[]).some(p=>p.status==='pending'))this.status+=' Hay cantidades por conciliar en el próximo conteo físico.';
   // Optional feedback accompanies the persistent visual confirmation.
   if(this.prefs.enabled&&this.prefs.haptic&&navigator.vibrate)navigator.vibrate(100);
   if(this.prefs.enabled&&this.prefs.sound){try{const a=new (window.AudioContext||window.webkitAudioContext)();const o=a.createOscillator();const g=a.createGain();g.gain.value=.05;o.connect(g);g.connect(a.destination);o.start();o.stop(a.currentTime+.15);o.onended=()=>a.close();}catch(e){}}
  }catch(e){if(e.status===422)this.pending=null;throw e;}
  await this.downloadReceipt();if(this.canRecord)await this.catalog();await this.load();});
 },
 async api(path='',method='GET',body){const r=await fetch(this.base+path,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('[data-workflow-csrf]').dataset.workflowCsrf},body:body?JSON.stringify(body):undefined});const j=await r.json();if(!r.ok){const detail=Object.values(j.errors||{}).flat().join(' ')||j.message||'';const messages={401:'Tu sesión expiró. Inicia sesión nuevamente y consulta el historial antes de volver a cobrar.',403:'Ya no tienes permiso para esta operación. Consulta a tu responsable.',404:'El registro o punto de venta ya no está disponible para tu cuenta.',409:'La operación cambió. Recupera su comprobante antes de volver a cobrar.',429:'Hay demasiadas solicitudes. Espera un momento y vuelve a intentar.'};const e=Error(messages[r.status]||(r.status===422?(detail&&!detail.startsWith('The ')?detail:'Revisa cliente, fecha, punto de venta y cantidades antes de confirmar.'):'No se pudo comunicar con el punto de venta. Conservamos el borrador; vuelve a intentar.'));e.status=r.status;throw e;}return j;},
 async cancel(){if(!window.confirm('¿Solicitar la cancelación a otra persona autorizada?'))return;await this.run(async()=>{await this.api('/sales/'+this.selected.sale.id+'/cancellation-requests','POST',{request_id:crypto.randomUUID(),reason:this.reason});this.status='✓ Cancelación solicitada. Pendiente de revisión independiente.';await this.load();});},
 async review(id,action){if(!window.confirm('¿Confirmar esta decisión de cancelación?'))return;await this.run(async()=>{await this.api('/cancellation-requests/'+id+'/'+action,'POST',{reason:this.reason});this.status='✓ Decisión registrada.';await this.load();});},
 beforeLeave(e){if(this.pending||this.form.items.length){e.preventDefault();e.returnValue='';}},
});
