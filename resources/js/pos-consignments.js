import {accessHeaders} from './access-context.js';
/** Only presentation/orchestration: all amounts, permissions and stock are decided by the API. */
export function posConsignments() {
 return {
  consignmentPreview:null, consignmentPreviewError:'', consignmentPreviewTimer:null, consignmentPreviewGeneration:0, consignmentIntent:null, consignmentDocument:null, consignmentProof:null, consignmentRows:[], consignment:null, consignmentSelected:'', consignmentMode:false, consignmentGeneration:0, consignmentSelectionGeneration:0,
  consignmentForm:{separate_account:false,account_name:'',kind:'person',name:'',year:new Date().getFullYear()}, consignmentAction:'payment', consignmentMoney:'', consignmentMethod:'cash', consignmentReference:'', consignmentCash:'', consignmentOverpay:false, consignmentClosed:false, consignmentReason:'', consignmentItems:[], consignmentQuery:'', consignmentReceipt:null, consignmentPending:null,
  async sendConsignmentPending(){if(this.consignmentPending?.requires_reconciliation){const p=this.consignmentPending;const answer=(await this.api('/recovery/requests/'+p.body.request_id+'?location_id='+p.location_id)).data;if(answer.state==='CONFIRMED')return {data:answer.result};throw new Error('El resultado del movimiento anterior sigue sin confirmar. No se enviará otro movimiento; consulta el historial o la referencia de soporte.');}try{return await this.api(this.consignmentPending.path,'POST',this.consignmentPending.body);}catch(e){if(e.status===422)this.consignmentPending=null;throw e;}},
  async uploadConsignmentDocument(event){const file=event.target.files?.[0];if(!file||!this.consignmentSelected)return;await this.run(async()=>{this.consignmentProof??={file,key:crypto.randomUUID()};const form=new FormData();form.append('file',this.consignmentProof.file);form.append('request_id',this.consignmentProof.key);const response=await fetch('/inventory/operations/cashier/consignment-accounts/'+this.consignmentSelected+'/documents',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content,...accessHeaders()},body:form});const result=await response.json();if(!response.ok)throw new Error(result.message||'No se pudo adjuntar el documento.');this.consignmentDocument=result.data.document_id;this.consignmentProof=null;this.status='Documento adjuntado de forma privada.';});},
  async setConsignmentIntent(enabled){await this.run(async()=>{await this.flushDraft(true);this.consignmentIntent??={request_id:crypto.randomUUID(),revision:this.draftRevision,season_id:enabled?Number(this.consignmentSelected):null};const d=(await this.api('/drafts/'+this.draftUuid+'/consignment-intent','POST',this.consignmentIntent).catch(e=>{if(e.status===422)this.consignmentIntent=null;throw e;})).data;this.consignmentIntent=null;this.draftRevision=d.revision;this.consignmentMode=enabled;this.closeDialog('consignmentDialog');});},
  async loadConsignmentLink(){const id=this.consignmentMode?String(this.consignmentSelected):new URLSearchParams(location.search).get('consignment');if(!id||!/^[0-9]+$/.test(id))return;if(this.form.items.length&&!this.consignmentMode){this.status='Conservamos tu carrito. Selecciona la consignación al terminar la operación actual.';return;}try{const c=(await this.api('/consignment-accounts/'+id)).data;if(!this.form.items.length)await this.chooseCustomer(c.account.client_id);this.consignmentSelected=Number(id);await this.selectConsignment();await this.openConsignment();}catch(e){this.error=e.message;}},
  async refreshConsignments() {
   if(this.consignmentPending)return;
   const generation=++this.consignmentGeneration, customer=this.form.customer_id;
   ++this.consignmentSelectionGeneration;
   ++this.consignmentPreviewGeneration;
   this.consignment=null;
   this.consignmentPreview=null;
   this.consignmentPreviewError='';
   if(!customer){this.consignmentRows=[];this.consignmentMode=false;return;}
   try{
    const rows=(await this.api('/consignment-accounts?client_id='+customer)).data.data;
    if(generation!==this.consignmentGeneration||customer!==this.form.customer_id)return;
    this.consignmentRows=rows;
    const selected=rows.find(r=>Number(r.id)===Number(this.consignmentSelected))||rows.find(r=>r.state==='open');
    this.consignmentSelected=selected?.id||'';
    await this.selectConsignment();
   }catch(e){if(generation===this.consignmentGeneration&&customer===this.form.customer_id)this.error=e.message;}
  },
  async selectConsignment(){
   if(this.consignmentPending)return;
   const generation=++this.consignmentSelectionGeneration, id=this.consignmentSelected, customer=this.form.customer_id;
   ++this.consignmentPreviewGeneration;
   this.consignment=null;
   this.consignmentPreview=null;
   this.consignmentPreviewError='';
   if(!id)return;
   const current=()=>generation===this.consignmentSelectionGeneration&&String(id)===String(this.consignmentSelected)&&customer===this.form.customer_id;
   try{const account=(await this.api('/consignment-accounts/'+id)).data;if(current())this.consignment=account;}catch(e){if(current())this.error=e.message;}
  },
  consignmentReceiptUrl(id){return '/inventory/operations/cashier/consignment-accounts/'+this.consignmentSelected+'/receipts/'+id;},
  consignmentMoneyText(value){return this.money(BigInt(value||0));},
  consignmentKind(kind){return kind==='stand'?'Puesto':'Persona';},
  consignmentState(value){return {open:'Abierta',pending_settlement:'Pendiente de liquidación',settled:'Liquidada',reconciling:'En conciliación',cancelled:'Cancelada'}[value]||value;},
  consignmentOperation(value){return {delivery:'Entrega / resurtido',payment:'Abono',return:'Devolución',refund:'Reembolso',price:'Asignación de precio',partial_cut:'Corte parcial',final_cut:'Corte definitivo',reversal:'Reversión',reopen:'Reapertura'}[value]||value;},
  async openConsignment(){await this.run(async()=>{await this.refreshConsignments();this.showDialog('consignmentDialog');});},
  async createConsignment(){await this.run(async()=>{if(this.consignmentPending&&this.consignmentPending.path!=='/consignment-accounts')throw new Error('Reintenta primero el movimiento pendiente.');this.consignmentPending??={path:'/consignment-accounts',body:{request_id:crypto.randomUUID(),client_id:this.form.customer_id,location_id:this.form.warehouse_location_id,...this.consignmentForm}};const result=(await this.sendConsignmentPending()).data;this.consignmentPending=null;this.consignmentSelected=result.summary.id;await this.refreshConsignments();});},
  async deliverConsignment(){if(!this.consignment||!this.form.items.length)return;await this.run(async()=>{if(this.consignmentPending&&!this.consignmentPending.path.endsWith('/delivery'))throw new Error('Reintenta primero el movimiento pendiente.');if(!this.consignmentPending)await this.flushDraft(true);this.consignmentPending??={path:'/consignment-accounts/'+this.consignmentSelected+'/delivery',body:{request_id:crypto.randomUUID(),date:this.form.date,draft_uuid:this.draftUuid,revision:this.draftRevision,physical_stock_confirmed:this.consignmentClosed,document_reviewed:this.consignmentClosed,reference:this.consignmentReference,document_id:this.consignmentDocument}};const r=(await this.sendConsignmentPending()).data;this.consignmentPending=null;this.consignmentReceipt=r.receipt;this.consignment=r.account;const customer=Object.fromEntries(['customer_id','client_name','client_phone','client_address','client_email','client_type_id'].map(k=>[k,this.form[k]]));this.form.items=[];this.draftClosed=true;await this.resetDraft();Object.assign(this.form,customer);this.form.sale_mode='cash';await this.flushDraft(true);this.consignmentMode=false;this.status='Entrega registrada. El cliente sigue seleccionado para la próxima operación.';});},
  prepareConsignment(action){if(this.consignmentPending)return;clearTimeout(this.consignmentPreviewTimer);++this.consignmentPreviewGeneration;this.consignmentPreview=null;this.consignmentPreviewError='';this.consignmentAction=action;this.consignmentMoney='';this.consignmentReason='';this.consignmentClosed=false;this.consignmentOverpay=false;this.consignmentItems=(this.consignment?.goods||[]).map(l=>({line_id:l.id,quantity:'0',sold:'0',kept:(l.remaining_milli/1000).toFixed(3),unit_price:''}));},
  queueConsignmentPreview(){clearTimeout(this.consignmentPreviewTimer);++this.consignmentPreviewGeneration;this.consignmentPreview=null;this.consignmentPreviewTimer=setTimeout(()=>this.previewConsignment(),350);},
  async previewConsignment(){
   if(!this.consignment||!['payment','refund','return'].includes(this.consignmentAction))return;
   const generation=++this.consignmentPreviewGeneration, id=this.consignmentSelected, action=this.consignmentAction;
   const items=this.consignmentItems.filter(l=>Number(l.quantity)>0).map(({line_id,quantity})=>({line_id,quantity}));
   if(action==='return'?!items.length:!this.consignmentMoney)return;
   const current=()=>generation===this.consignmentPreviewGeneration&&String(id)===String(this.consignmentSelected)&&action===this.consignmentAction;
   try{const r=(await this.api('/consignment-accounts/'+id+'/preview','POST',{action,amount:this.consignmentMoney||null,items})).data;if(current()){this.consignmentPreview=r;this.consignmentPreviewError='';}}catch(e){if(current())this.consignmentPreviewError=e.message;}
  },
  consignmentCanCapture(){return ['payment','return','price','refund.execute','refund.authorize','payment.approve','return.approve','cut.partial','cut.final','reverse','reopen'].some(p=>this.consignment?.permissions[p]);},
  async resolveConsignmentScan(code,signal,format='exact'){const id=this.consignmentSelected;const r=(await this.api('/consignment-accounts/'+id+'/scan?'+new URLSearchParams({scan_code:code,scan_format:format}))).data;if(id!==this.consignmentSelected)throw new Error('La cuenta cambió. Vuelve a escanear.');if(r.status==='recognized'){this.consignmentQuery=r.product.name;this.status='Selecciona la entrega original entre las coincidencias.';}else this.error=r.message;return r;},
  async openConsignmentScanner(){this.scannerCartBeforeConsignment=this.scannerCartEnabled;this.scannerCartEnabled=false;this.consignmentScanning=true;await this.openScanner();},
  consignmentReturnRows(){const q=this.consignmentQuery.toLocaleLowerCase().trim();return (this.consignment?.goods||[]).filter(l=>!q||[l.product_name,l.sku,l.presentation_label,l.id].join(' ').toLocaleLowerCase().includes(q));},
  consignmentItem(id){return this.consignmentItems.find(l=>l.line_id===id);},
  async consignmentCommand(action=this.consignmentAction,extra={}){await this.run(async()=>{if(this.consignmentPending&&this.consignmentPending.path!=='/consignment-accounts/'+this.consignmentSelected+'/'+action)throw new Error('Reintenta primero el movimiento pendiente.');let items=this.consignmentItems;if(action==='return')items=items.filter(l=>Number(l.quantity)>0).map(({line_id,quantity})=>({line_id,quantity}));if(action==='price')items=items.filter(l=>l.unit_price!=='').map(({line_id,unit_price})=>({line_id,unit_price}));this.consignmentPending??={path:'/consignment-accounts/'+this.consignmentSelected+'/'+action,body:{request_id:crypto.randomUUID(),date:this.form.date,amount:this.consignmentMoney||null,method:this.consignmentMethod,reference:this.consignmentReference||null,reason:this.consignmentReason,closed_goods:this.consignmentClosed,overpay_confirmed:this.consignmentOverpay,cash_received_cents:this.consignmentCash?Number(this.cents(this.consignmentCash)):undefined,items,...extra}};try{const r=(await this.sendConsignmentPending()).data;this.consignment=r.account;this.consignmentReceipt=r.receipt;this.consignmentPending=null;this.status='Movimiento registrado: '+r.status;this.prepareConsignment('payment');}catch(e){if(e.status===422)this.consignmentPending=null;throw e;}});},
 };
}
