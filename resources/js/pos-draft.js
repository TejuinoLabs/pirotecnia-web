// Server drafts contain the cart and customer data. No sale/PII is written to browser storage.
export function posDraft() {
 return {
  draftReady:false,draftCreated:false,draftClosed:false,draftUuid:null,draftRevision:0,
  draftSavedJson:'',draftRequest:null,draftSavePromise:null,draftTimer:null,draftError:'',draftSaving:false,draftIds:new Map(),
  get draftUnsaved(){return this.draftReady&&!this.draftClosed&&JSON.stringify(this.draftSnapshot())!==this.draftSavedJson;},
  hasUnsavedDraft(){return this.draftReady&&!this.draftClosed&&JSON.stringify(this.draftSnapshot())!==this.draftSavedJson;},
  async initDraft(){
   const draft=(await this.api('/drafts/current')).data.draft;
   if(draft)await this.applyDraft(draft);else{this.draftUuid=crypto.randomUUID();this.draftSavedJson=JSON.stringify(this.draftSnapshot());}
   this.draftReady=true;
   this.$watch('form',()=>this.queueDraftSave());
  },
  draftSnapshot(){return {sale_mode:this.form.sale_mode||'cash',mode_amounts:this.form.mode_amounts||{},discounts:this.form.discounts||{},customer_id:this.form.customer_id||null,season_id:this.form.season_id||null,client_type_id:this.form.client_type_id||null,date:this.form.date,location_id:this.form.warehouse_location_id||null,client_name:this.form.client_name||'',client_address:this.form.client_address||'',client_phone:this.form.client_phone||'',client_permit:this.form.client_permit||'',items:this.form.items.map(l=>{
   const key=l.line_uuid??=(crypto.randomUUID());if(!this.draftIds.has(key))this.draftIds.set(key,l.line_uuid||crypto.randomUUID());
   const offer=this.offer(l),manual=l.entered_price!=null;
   return {line_uuid:this.draftIds.get(key),product_id:l.product_id,...(l.presentation_id?{presentation_id:l.presentation_id}:{}),price_tier:l.price_tier||'unit',captured_name:l.captured_name||l.name,display_name:l.name,presentation_label:l.presentation_label||null,quantity:String(l.count),unit_price:l.unit_price==null?null:String(l.unit_price),price_state:l.price_pending?'pending':manual?'manual':'registered',reference_price:String(l.expected_unit_price??offer.unit_price??'0.00'),...(l.unit_weight_kg!=null&&String(l.unit_weight_kg).trim()!==''?{unit_weight_kg:String(l.unit_weight_kg).trim()}:{} )};
  })};},
  queueDraftSave(){if(!this.draftReady||this.draftClosed||this.pending)return;clearTimeout(this.draftTimer);this.draftTimer=setTimeout(()=>this.flushDraft().catch(()=>{}),700);},
  async flushDraft(){
   clearTimeout(this.draftTimer);
   if(!this.draftReady)throw Error('Recupera el borrador antes de continuar.');
   if(this.draftClosed)return;
   if(this.draftSavePromise){await this.draftSavePromise;return this.flushDraft();}
   const state=this.draftSnapshot(),json=JSON.stringify(state);
   if(this.draftCreated&&!this.draftRequest&&json===this.draftSavedJson)return;
   this.draftSaving=true;this.draftError='';
   this.draftSavePromise=(async()=>{
    if(!this.draftCreated){const d=(await this.api('/drafts','POST',{uuid:this.draftUuid})).data;this.draftCreated=true;this.draftRevision=d.revision;}
    this.draftRequest??={request_id:crypto.randomUUID(),revision:this.draftRevision,...state};
    const sent=this.draftRequest;
    const d=(await this.api('/drafts/'+this.draftUuid,'PUT',sent)).data;
    this.draftRevision=d.revision;
    const {request_id,revision,...saved}=sent;this.draftSavedJson=JSON.stringify(saved);this.draftRequest=null;
   })();
   try{await this.draftSavePromise;}catch(e){this.draftError=e.status===409?'Esta venta cambió en otra pestaña. Conservamos tus cambios; recupera y revisa la versión guardada.':'No se guardaron los últimos cambios. Reintenta guardar antes de salir o cobrar.';if(e.status===422)this.draftRequest=null;throw e;}
   finally{this.draftSaving=false;this.draftSavePromise=null;}
   if(JSON.stringify(this.draftSnapshot())!==this.draftSavedJson)return this.flushDraft();
  },
  async applyDraft(d){
   this.draftUuid=d.uuid;this.draftRevision=d.revision;this.draftCreated=true;this.draftClosed=d.status==='confirmed';this.draftIds=new Map();
   this.form.sale_mode=d.sale_mode||'cash';this.form.mode_amounts=d.mode_amounts&&!Array.isArray(d.mode_amounts)?d.mode_amounts:{};this.form.discounts=d.discounts&&!Array.isArray(d.discounts)?d.discounts:{};this.totalDiscountType=this.form.discounts.total?.type||'';this.totalDiscountValue=this.form.discounts.total?.value||'';this.form.customer_id=d.customer_id||null;this.form.season_id=d.season_id||null;this.form.client_type_id=d.client_type_id||null;this.form.date=d.sale_date||this.form.date;this.form.warehouse_location_id=d.location_id;this.form.client_name=d.client_name;this.form.client_address=d.client_address;this.form.client_phone=d.client_phone;this.form.client_permit=d.client_permit;
   this.form.items=d.items.map(l=>{
    const o=l.product.price_options?.[0],manual=l.price_state!=='registered'&&l.price_state!=='pending';
    return {...l.product,discount_type:this.form.discounts.lines?.[l.line_uuid]?.type||'',discount_value:this.form.discounts.lines?.[l.line_uuid]?.value||'',commercial_mode:l.commercial_mode||'cash',product_id:l.product_id,name:l.product.name,captured_name:l.captured_name,line_uuid:l.line_uuid,presentation_id:l.presentation_id,price_tier:l.price_tier,selection_key:o?.key,unit_price:l.unit_price,count:Number(l.quantity),presentation_label:l.presentation_label,offer_units:Number(o?.units||1),unit_weight_kg:l.unit_weight_kg,price_pending:l.price_state==='pending',...(manual?{entered_price:l.unit_price,...(this.cents(l.reference_price||'0')>0n?{price_override:true,expected_unit_price:l.reference_price}:{})}:{})};
   });
   this.pending=d.status==='payment_pending'?d.confirmation:null;this.commercialAccountId=d.commercial_account_id||this.commercialAccountId; if(this.context)this.syncCurrentSeason();
   this.draftRequest=null;this.draftSavedJson=JSON.stringify(this.draftSnapshot());this.draftError='';
   if(d.status==='confirmed'){this.selected=(await this.api(d.checkout_uuid?'/checkouts/'+d.checkout_uuid:'/sales/'+d.sale_id)).data;this.form.items=[];this.status='Venta recuperada. Este comprobante ya fue registrado.';}
   if(this.pending){this.cashReceived=this.money(this.pending.cash_received_cents).slice(1);this.paymentMethod=this.pending.method||'cash';this.transferReceived=this.money(this.pending.transfer_received_cents||0).slice(1);this.transferReference=this.pending.transfer_reference||'';this.physicalConfirmed=this.pending.physical_stock_confirmed;this.paymentOpen=true;this.showDialog('paymentDialog');}
  },
  async leavePos(event){
   const href=event.currentTarget.href;event.preventDefault();
   if(this.pending){this.error='Recupera el comprobante antes de salir de esta venta.';return;}
   if(this.form.items.length&&!window.confirm('La venta queda guardada para continuar después. ¿Salir?'))return;
   try{if(this.canRecord&&this.draftReady&&!this.draftClosed&&(this.draftCreated||this.draftUnsaved))await this.flushDraft();window.location.assign(href);}catch{this.error='No se guardaron los últimos cambios. Reintenta antes de salir.';}
  },
  async recoverDraft(){
   if(this.draftSaving)return;if(this.draftReady&&this.form.items.length&&!window.confirm('¿Recuperar la versión guardada? Los cambios locales sin guardar se reemplazarán.'))return;
   await this.run(async()=>{const d=(await this.api('/drafts/current')).data.draft;if(d)await this.applyDraft(d);this.draftReady=true;});
  },
  async resetDraft(){this.commercialAccountId=null;this.customerEditId=null;this.form.sale_mode='cash';this.form.mode_amounts={};this.form.discounts={};this.totalDiscountType='';this.totalDiscountValue='';this.form.customer_id=null;this.form.season_id=null;this.form.client_type_id=this.context?.default_client_type_id??null;this.draftClosed=false;this.draftCreated=false;this.draftRevision=0;this.draftUuid=crypto.randomUUID();this.draftRequest=null;this.draftIds=new Map();this.draftSavedJson='';this.syncCurrentSeason();await this.flushDraft();},
 };
}
