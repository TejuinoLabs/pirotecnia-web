import { posToday } from './pos-date.js';
import { posDeviceId } from './pos-device.js';
import { posPriceTier } from './pos-price-tier.js';
const normalizeSaleWeight = form => String(form.total_weight_kg??'').trim().replace(',','.')||null;
// Server drafts remain authoritative; pos-continuity protects minimal emergency snapshots in the encrypted vault.
export function posDraft() {
 return {
  priceReason:'',keepCart:false,
  promotionApplying:false,promotionFeedback:null,promotionFeedbackSnapshot:'',draftPromotionCodeResult:null,
  promotionMessage(){if(!this.promotionFeedback)return '';return this.promotionFeedbackSnapshot&&JSON.stringify(this.draftSnapshot())!==this.promotionFeedbackSnapshot?'El carrito o el código cambió. Aplica la promoción de nuevo.':this.promotionFeedback.message;},
  appliedPromotions(){return this.form.sale_mode==='cash'&&this.draftPromotionSummary&&this.draftPromotion?.discount_cents>0&&JSON.stringify(this.draftSnapshot())===this.draftSavedJson?this.draftPromotion.benefits||[]:[];},
  promotionBenefitLabel(benefit){const name=benefit.name||benefit.title;return benefit.discount_type==='percent'&&benefit.percentage!=null?name+' · '+new Intl.NumberFormat('es-MX',{maximumFractionDigits:2}).format(benefit.percentage)+'% de descuento':name+' · '+this.money(BigInt(benefit.discount_cents))+' de descuento';},
  async applyPromotion(){
   if(this.promotionApplying||this.locked)return;
   if(!this.form.items.length){this.promotionFeedback={status:'rejected',message:'Agrega al menos un producto para aplicar una promoción.'};this.promotionFeedbackSnapshot='';return;}
   if(this.form.sale_mode!=='cash'){this.promotionFeedback={status:'rejected',message:'Las promociones solo se aplican a ventas al contado.'};this.promotionFeedbackSnapshot='';return;}
   this.promotionApplying=true;this.promotionFeedback=null;this.draftPromotion=null;this.draftPromotionSummary=null;
   try{await this.flushDraft(true,true);this.promotionFeedback=this.draftPromotionCodeResult||{status:'none',message:'Importes recalculados sin código promocional.'};this.promotionFeedbackSnapshot=this.draftSavedJson;}
   catch{this.promotionFeedback={status:'error',message:'No se pudo validar la promoción. Revisa la conexión y vuelve a aplicarla.'};this.promotionFeedbackSnapshot='';}
   finally{this.promotionApplying=false;}
  },
  presentationLine:null,presentationRows:[],presentationChoice:'',presentationQuantity:1,presentationKeepManual:false,
  deviceId:null,recoveryDraft:null,recoveryRequired:false,suspendedDrafts:[],legacyDrafts:[],suspendedQuery:'',
  draftReady:false,draftCreated:false,draftClosed:false,draftUuid:null,draftRevision:0,
  draftOnlinePayment:null,draftPromotion:null,draftPromotionSummary:null,draftSavedJson:'',draftRequest:null,draftSavePromise:null,draftTimer:null,draftError:'',draftSaving:false,draftIds:new Map(),
  get draftUnsaved(){return this.keepCart&&this.draftReady&&!this.draftClosed&&JSON.stringify(this.draftSnapshot())!==this.draftSavedJson;},
  hasUnsavedDraft(){return this.keepCart&&this.draftReady&&!this.draftClosed&&JSON.stringify(this.draftSnapshot())!==this.draftSavedJson;},
  async initDraft(){
   this.deviceId=posDeviceId();
   let draft=(await this.api('/drafts/current')).data.draft;
   if(draft&&['open','suspended'].includes(draft.status)&&!draft.preserve_cart){if(draft.status==='open')await this.api('/drafts/'+draft.uuid+'/suspend','POST');draft=null;}
   if(draft)await this.applyDraft(draft);else{this.draftUuid=crypto.randomUUID();this.draftSavedJson=JSON.stringify(this.draftSnapshot());}
   if(draft?.items?.length&&['open','suspended'].includes(draft.status)){this.recoveryDraft=draft;this.recoveryRequired=true;this.showDialog('recoveryDialog');}
   this.draftReady=true;
   this.$watch('form',()=>this.queueDraftSave());
  },
  saleWeight(){return normalizeSaleWeight(this.form);},
  saleWeightValid(){return this.saleWeight()===null||/^\d{1,5}(?:\.\d{1,3})?$/.test(this.saleWeight());},
  draftSnapshot(){return {total_weight_kg:normalizeSaleWeight(this.form),shipping_cost:String(this.form.shipping_cost||'0.00').replace(',','.'),promotion_code:this.form.promotion_code||null,preserve_cart:!!this.keepCart,sale_mode:this.form.sale_mode||'cash',mode_amounts:this.form.mode_amounts||{},discounts:this.form.discounts||{},customer_id:this.form.customer_id||null,season_id:this.form.season_id||null,client_type_id:this.form.client_type_id||null,date:this.form.date,location_id:this.form.warehouse_location_id||null,client_name:this.form.client_name||'',client_address:this.form.client_address||'',client_phone:this.form.client_phone||'',client_email:this.form.client_email||null,client_permit:this.form.client_permit||'',items:this.form.items.map(l=>{
   const key=l.line_uuid??=(crypto.randomUUID());if(!this.draftIds.has(key))this.draftIds.set(key,l.line_uuid||crypto.randomUUID());
   const offer=this.offer(l),manual=l.entered_price!=null;
   return {line_uuid:this.draftIds.get(key),product_id:l.product_id,...(l.presentation_id?{presentation_id:l.presentation_id}:{}),price_tier:posPriceTier(l),captured_name:l.captured_name||l.name,display_name:l.name,presentation_label:l.presentation_label||null,quantity:String(l.count),notes:l.notes||null,unit_price:l.unit_price==null?null:String(l.unit_price),price_state:l.price_pending?'pending':manual?'manual':'registered',reference_price:offer.requires_price?null:String(l.expected_unit_price??offer.unit_price??'0.00'),...(l.unit_weight_kg!=null&&String(l.unit_weight_kg).trim()!==''?{unit_weight_kg:String(l.unit_weight_kg).trim()}:{} )};
  })};},
  queueDraftSave(){void this.protectPosState?.();if(!this.keepCart||!this.draftReady||this.draftClosed||this.pending||this.recoveryRequired)return;clearTimeout(this.draftTimer);this.draftTimer=setTimeout(()=>this.flushDraft().catch(()=>{}),700);},
  async flushDraft(force=false,refresh=false){
   clearTimeout(this.draftTimer);
   if(!this.keepCart&&!force)return;
   if(this.posLegacyConflict)throw Error('Compara las versiones del carrito antes de sincronizar.');
   if(!this.draftReady)throw Error('Recupera el borrador antes de continuar.');
   if(this.draftClosed)return;
   if(this.draftSavePromise){await this.draftSavePromise;return this.flushDraft(force,refresh);}
   const state=this.draftSnapshot(),json=JSON.stringify(state);
   if(this.draftCreated&&!this.draftRequest&&json===this.draftSavedJson&&!refresh)return;
   this.draftSaving=true;this.draftError='';this.markPosSyncing?.(this.draftUuid);
   this.draftSavePromise=(async()=>{
    if(!this.draftCreated){const d=(await this.api('/drafts','POST',{uuid:this.draftUuid})).data;this.draftCreated=true;this.draftRevision=d.revision;}
    this.draftRequest??={request_id:crypto.randomUUID(),revision:this.draftRevision,...state};
    const sent=this.draftRequest;
    const d=(await this.api('/drafts/'+this.draftUuid,'PUT',sent)).data;
    this.draftRevision=d.revision;this.markPosSynced?.(this.draftUuid);this.completeSafeRetry?.('draft:'+this.draftUuid);
    const {request_id,revision,...saved}=sent;this.draftSavedJson=JSON.stringify(saved);this.draftRequest=null;this.draftPromotion=d.promotion_summary||null;this.draftPromotionSummary=d.discount_summary||null;this.draftPromotionCodeResult=d.promotion_code_result||null;
   })();
   try{await this.draftSavePromise;}catch(e){this.scheduleSafeRetry?.('draft:'+this.draftUuid,this.draftUuid,'draft',this.draftRequest||state,()=>this.flushDraft(true),e);this.reportPosError?.(e,'autosave_failed',this.draftUuid);this.draftError=e.status===409?'Esta venta cambió en otra pestaña. Conservamos tus cambios; recupera y revisa la versión guardada.':'No se guardaron los últimos cambios. Reintenta guardar antes de salir o cobrar.';if(e.status===422)this.draftRequest=null;throw e;}
   finally{this.draftSaving=false;this.draftSavePromise=null;await this.protectPosState?.();}
   if(JSON.stringify(this.draftSnapshot())!==this.draftSavedJson)return this.flushDraft(force,refresh);
  },
  async applyDraft(d){this.draftOnlinePayment=d.online_payment||null;
   this.promotionFeedback=null;this.promotionFeedbackSnapshot='';
   this.form.promotion_code=d.promotion_code||'';this.draftPromotion=d.promotion_summary||null;this.draftPromotionSummary=d.discount_summary||null;this.draftPromotionCodeResult=d.promotion_code_result||null;
   this.consignmentMode=!!d.consignment_season_id;if(d.consignment_season_id)this.consignmentSelected=d.consignment_season_id;this.keepCart=!!d.preserve_cart;this.draftUuid=d.uuid;this.draftRevision=d.revision;this.draftCreated=true;this.draftClosed=d.status==='confirmed';this.draftIds=new Map();
   this.form.total_weight_kg=d.total_weight_kg??'';this.form.shipping_cost=d.shipping_cost||'0.00';this.form.sale_mode=d.sale_mode||'cash';this.form.mode_amounts=d.mode_amounts&&!Array.isArray(d.mode_amounts)?d.mode_amounts:{};this.form.discounts=d.discounts&&!Array.isArray(d.discounts)?d.discounts:{};this.totalDiscountType=this.form.discounts.total?.type||'';this.totalDiscountValue=this.form.discounts.total?.value||'';this.form.customer_id=d.customer_id||null;this.form.season_id=d.season_id||null;this.form.client_type_id=d.client_type_id||null;this.form.date=['confirmed','consigned','payment_pending'].includes(d.status)?(d.sale_date||this.form.date):posToday();this.form.warehouse_location_id=d.location_id;this.form.client_name=d.client_name;this.form.client_address=d.client_address;this.form.client_phone=d.client_phone;this.form.client_email=d.client_email||'';this.form.client_permit=d.client_permit;
   this.form.items=d.items.map(l=>{
    const o=l.product.price_options?.[0],manual=l.price_state!=='registered'&&l.price_state!=='pending';
    return {...l.product,discount_type:this.form.discounts.lines?.[l.line_uuid]?.type||'',discount_value:this.form.discounts.lines?.[l.line_uuid]?.value||'',commercial_mode:l.commercial_mode||'cash',product_id:l.product_id,name:l.product.name,captured_name:l.captured_name,line_uuid:l.line_uuid,presentation_id:l.presentation_id,price_tier:posPriceTier(l),selection_key:o?.key,unit_price:l.unit_price,count:Number(l.quantity),presentation_label:l.presentation_label,offer_units:Number(o?.units||1),unit_weight_kg:l.unit_weight_kg,notes:l.notes||'',price_pending:l.price_state==='pending',...(manual?{entered_price:l.unit_price,...(this.cents(l.reference_price||'0')>0n?{price_override:true,expected_unit_price:l.reference_price}:{})}:{})};
   });
   this.pending=d.status==='payment_pending'?d.confirmation:null;this.commercialAccountId=d.commercial_account_id||this.commercialAccountId; if(this.context)this.syncCurrentSeason();
   this.draftRequest=null;this.draftSavedJson=JSON.stringify(this.draftSnapshot());this.draftError='';
   if(d.status==='confirmed'){this.selected=(await this.api(d.checkout_uuid?'/checkouts/'+d.checkout_uuid:'/sales/'+d.sale_id)).data;this.form.items=[];this.status='Venta recuperada. Este comprobante ya fue registrado.';}
   if(this.pending){this.cashReceived=this.money(this.pending.cash_received_cents).slice(1);this.paymentMethod=this.pending.method||'cash';this.transferReceived=this.money(this.pending.transfer_received_cents||0).slice(1);this.transferReference=this.pending.transfer_reference||'';this.physicalConfirmed=this.pending.physical_stock_confirmed;this.paymentOpen=true;this.showDialog('paymentDialog');}
  },
  async editPresentation(line){if(this.locked)return;await this.run(async()=>{this.presentationRows=(await this.api('/products/'+line.product_id+'/presentations?'+new URLSearchParams({location_id:this.form.warehouse_location_id,...(this.form.client_type_id?{client_type_id:this.form.client_type_id}:{})}))).data.options;this.presentationLine=line;this.presentationChoice=String(line.presentation_id||'');this.presentationQuantity=line.count;this.presentationKeepManual=false;this.showDialog('presentationDialog');});},
  applyPresentation(){const line=this.presentationLine,o=this.presentationRows.find(o=>String(o.presentation_id)===this.presentationChoice);if(!o){this.error='Selecciona una presentación disponible.';return;}const quantity=Number(this.presentationQuantity);if(!Number.isInteger(quantity)||quantity<1||quantity>999999){this.error='Captura una cantidad entera válida.';return;}if(line.entered_price!=null&&!window.confirm(this.presentationKeepManual?'¿Conservar el precio manual para la nueva presentación?':'¿Reemplazar el precio manual por el de la nueva presentación?'))return;const duplicate=this.form.items.find(l=>l!==line&&l.product_id===o.product_id&&l.price_tier==='unit');if(duplicate){this.error='Esta presentación ya está en el carrito. Ajusta su cantidad para evitar duplicados.';return;}const manual=this.presentationKeepManual?line.entered_price:null;Object.assign(line,{product_id:o.product_id,id:o.product_id,presentation_id:o.presentation_id,presentation_label:o.presentation||o.label,price_options:[o],selection_key:o.key,price_tier:'unit',count:quantity,offer_units:Number(o.units||1),unit_price:manual??o.unit_price,price_pending:manual==null&&o.requires_price});delete line.entered_price;delete line.price_override;delete line.expected_unit_price;if(manual!=null){line.entered_price=manual;line.expected_unit_price=o.unit_price;line.price_override=!o.requires_price;}if(line.price_pending){line.unit_price=null;this.form.sale_mode='consignment';this.form.mode_amounts={};}this.presentationLine=null;this.closeDialog('presentationDialog');},
  async recoveryChoice(action){
   if(action==='cancel'){window.location.assign('/workspace');return;}
   if(action==='discard'&&!window.confirm('¿Descartar esta venta pendiente? Se conservará su auditoría.'))return;
   await this.run(async()=>{if(action==='suspend'||action==='discard'){await this.api('/drafts/'+this.draftUuid+(action==='suspend'?'/suspend':''),action==='suspend'?'POST':'DELETE');this.form.items=[];this.draftCreated=false;this.draftClosed=true;await this.resetDraft();}this.recoveryRequired=false;this.closeDialog('recoveryDialog');});
  },
  async suspendSale(){if(this.pending||!this.form.items.length)return;if(!this.keepCart){this.error='Un administrador debe activar Guardar este carrito para suspenderlo y conservarlo.';return;}await this.run(async()=>{await this.flushDraft();await this.api('/drafts/'+this.draftUuid+'/suspend','POST');this.form.items=[];this.draftClosed=true;await this.resetDraft();this.status='Venta suspendida. Puedes iniciar otra venta.';});},
  async listSuspended(){await this.run(async()=>{this.suspendedDrafts=(await this.api('/drafts')).data.drafts.filter(d=>d.status==='suspended');this.legacyDrafts=(await this.api('/drafts/legacy')).data.drafts;this.showDialog('suspendedDialog');});},
  async restoreSuspended(uuid,legacy=false){if(this.form.items.length){this.error='Suspende o descarta la venta actual antes de recuperar otra.';return;}await this.run(async()=>{if(this.draftCreated&&!this.draftClosed)await this.api('/drafts/'+this.draftUuid,'DELETE');const claimed=legacy?(await this.api('/drafts/'+uuid+'/claim','POST')).data:null;const d=claimed?.status==='payment_pending'?claimed:(await this.api('/drafts/'+uuid+'/resume','POST')).data;await this.applyDraft(d);this.closeDialog('suspendedDialog');await this.catalog();});},
  async discardSuspended(uuid){if(!window.confirm('¿Descartar definitivamente este borrador?'))return;await this.run(async()=>{await this.api('/drafts/'+uuid,'DELETE');this.suspendedDrafts=this.suspendedDrafts.filter(d=>d.uuid!==uuid);});},
  async changeCartRetention(){if(!this.context?.can_manage_public_catalog){this.keepCart=false;return;}await this.run(async()=>{await this.flushDraft(true);this.status=this.keepCart?'Carrito guardado para continuar después.':'Guardado del carrito desactivado.';});},
  requestSaleUuid:null,
  async openRequestSale(){
   const uuid=this.requestSaleUuid||new URLSearchParams(window.location.search).get('solicitud_venta');
   if(!uuid||!/^[0-9a-f-]{36}$/i.test(uuid))return;
   this.requestSaleUuid=uuid;
   if(this.draftUuid!==uuid){
    if(this.form.items.length||this.pending){this.error='Hay una venta en curso. Suspéndela o termina su cobro antes de abrir la solicitud.';return;}
    this.selected=null;this.history=false;
    const target=(await this.api('/drafts/'+uuid)).data;
    if(target.status==='confirmed'){await this.applyDraft(target);}else await this.restoreSuspended(uuid);
    if(this.draftUuid!==uuid)return;
   }
   this.requestSaleUuid=null;
   const url=new URL(window.location.href);url.searchParams.delete('solicitud_venta');window.history.replaceState(null,'',url.pathname+url.search+url.hash);
   this.status='Solicitud abierta. Revisa los productos e importes y confirma la forma de pago para registrar la venta.';
  },
  async leavePos(event){
   const href=event.currentTarget.href;event.preventDefault();
   if(this.pending){this.error='Recupera el comprobante antes de salir de esta venta.';return;}
   if(this.form.items.length&&!window.confirm(this.keepCart?'La venta queda guardada para continuar después. ¿Salir?':'Este carrito no está guardado y se perderá al salir. ¿Continuar?'))return;
   try{if(this.canRecord&&this.draftReady&&!this.draftClosed&&(this.draftCreated||this.draftUnsaved))await this.flushDraft();window.location.assign(href);}catch{this.error='No se guardaron los últimos cambios. Reintenta antes de salir.';}
  },
  async recoverDraft(){
   if(this.inspectPosRecovery)return this.inspectPosRecovery();
   if(this.draftSaving)return;if(this.draftReady&&this.form.items.length&&!window.confirm('¿Recuperar la versión guardada? Los cambios locales sin guardar se reemplazarán.'))return;
   await this.run(async()=>{const d=(await this.api('/drafts/current')).data.draft;if(d)await this.applyDraft(d);this.draftReady=true;});
  },
  async resetDraft(){this.form.total_weight_kg='';this.form.date=posToday();this.draftOnlinePayment=null;this.form.shipping_cost='0.00';this.promotionFeedback=null;this.promotionFeedbackSnapshot='';this.draftPromotionCodeResult=null;this.form.promotion_code='';this.draftPromotion=null;this.draftPromotionSummary=null;this.keepCart=false;this.form.client_name='';this.form.client_phone='';this.form.client_address='';this.form.client_email='';this.form.client_permit='';this.commercialAccountId=null;this.customerEditId=null;this.form.sale_mode='cash';this.form.mode_amounts={};this.form.discounts={};this.totalDiscountType='';this.totalDiscountValue='';this.form.customer_id=null;this.form.season_id=null;this.form.client_type_id=this.context?.default_client_type_id??null;this.draftClosed=false;this.draftCreated=false;this.draftRevision=0;this.draftUuid=crypto.randomUUID();this.draftRequest=null;this.draftIds=new Map();this.draftSavedJson='';this.syncCurrentSeason();await this.flushDraft();},
 };
}
