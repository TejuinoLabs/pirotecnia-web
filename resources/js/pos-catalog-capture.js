export function posCatalogCapture() {
 return {
  captureDraft:null,captureRequest:null,captureResult:null,captureSaving:false,captureError:'',captureCandidates:[],captureSequence:0,
  async openCapture(product=null){
   if(this.locked||!(this.context?.can_capture_products??this.context?.can_configure_products))return;
   this.captureDraft={product_id:product?.id||null,name:product?'':this.q.trim(),sku:'',unit:'',unit_price:'',quantity:1,product_role_id:'',identity_confirmed:false,duplicate_reviewed:false,save_price:false};
   this.captureError='';this.captureCandidates=[];this.captureRequest=null;this.captureResult=null;
   this.showDialog('captureDialog','captureName');
   await this.captureMatches();
  },
  async captureMatches(){
   const sequence=++this.captureSequence;
   if(!this.captureDraft||this.captureDraft.product_id||!this.captureDraft.name.trim()){this.captureCandidates=[];return;}
   this.captureDraft.duplicate_reviewed=false;
   try{const r=await this.api('/catalog-candidates?q='+encodeURIComponent(this.captureDraft.name.trim()));if(sequence===this.captureSequence&&this.captureDraft)this.captureCandidates=r.data;}catch(e){if(sequence===this.captureSequence)this.captureError=e.message;}
  },
  closeCapture(){if(this.captureSaving||this.captureRequest)return;this.captureDraft=null;this.captureSequence++;this.closeDialog('captureDialog');},
  async reuseCapture(candidate,presentation=false){
   if(this.captureSaving||this.captureRequest)return;
   if(presentation){this.captureDraft.product_id=candidate.id;this.captureDraft.name='';this.captureCandidates=[];this.captureDraft.duplicate_reviewed=false;return;}
   this.closeCapture();this.q=candidate.sku||candidate.name;await this.search();
  },
  async saveCapture(){
   if(!this.captureDraft||this.captureSaving)return;
   const d=this.captureDraft;
   if(!Number.isInteger(Number(d.quantity))||Number(d.quantity)<1||Number(d.quantity)>999999){this.captureError='Captura una cantidad entera entre 1 y 999999.';return;}
   this.captureSaving=true;this.captureError='';
   try{
    this.captureRequest??={save_price:d.save_price,...(this.form.client_type_id?{client_type_id:this.form.client_type_id}:{}),request_id:crypto.randomUUID(),location_id:this.form.warehouse_location_id,...(d.product_id?{product_id:d.product_id}:{}),name:d.name.trim(),sku:d.sku.trim(),unit:d.unit.trim(),unit_price:String(d.unit_price).trim().replace(',','.'),...(!d.product_id?{product_role_id:Number(d.product_role_id)}:{}),identity_confirmed:d.identity_confirmed,duplicate_reviewed:d.duplicate_reviewed};
    this.captureResult??=(await this.api('/catalog-capture','POST',this.captureRequest)).data;
    // Resolve the saved identity through the same server catalog and availability rules as any sale.
    const result=this.captureResult;
    const context=(await this.api('/context?'+new URLSearchParams({q:result.sku,location_id:this.form.warehouse_location_id,...(this.form.client_type_id?{client_type_id:this.form.client_type_id}:{})}))).data;
    const card=context.products.data.find(p=>p.id===result.catalog_product_id);
    const offer=card?.price_options?.find(o=>(o.product_id||card.id)===result.product_id&&(o.price_tier||o.key)==='unit');
    if(!card||!offer)throw Error('El artículo se guardó. Reintenta para recuperar su presentación.');
    this.captureDraft=null;this.captureRequest=null;this.captureResult=null;this.captureSequence++;
    this.closeDialog('captureDialog');if(result.price_saved===false)this.appendLine({...card,selected_tier:offer.key},offer,Number(d.quantity),{price:result.unit_price||String(d.unit_price),manual:true});else this.add({...card,selected_tier:offer.key},Number(d.quantity));
   }catch(e){if(!this.captureResult&&e.status&&e.status<500&&e.status!==429)this.captureRequest=null;this.captureError=e.message||'Sin respuesta. Reintenta para recuperar el mismo artículo.';}
   finally{this.captureSaving=false;}
  },
 };
}
