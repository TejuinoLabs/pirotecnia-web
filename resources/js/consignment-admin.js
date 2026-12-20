import {posConsignments} from './pos-consignments.js';
import {accessHeaders} from './access-context.js';
window.consignmentAdmin=()=>{
 const consignments=posConsignments();
 return {
 ...consignments, rows:[],totals:{},page:1,lastPage:1,filters:{q:'',client_id:'',kind:'',year:'',state:'',balance:'',pending_prices:'',from:'',to:''},busy:false,error:'',status:'',form:{date:new Date().toLocaleDateString('en-CA')},
 money(cents){return new Intl.NumberFormat('es-MX',{style:'currency',currency:'MXN'}).format(Number(cents)/100);},
 async api(path,method='GET',body){const response=await fetch('/inventory/operations/cashier'+path,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content,...accessHeaders()},...(body?{body:JSON.stringify(body)}:{})});const result=await response.json();if(!response.ok){const e=new Error(result.message||'No se pudo completar la operación.');e.status=response.status;throw e;}return result;},
 async run(fn){if(this.busy)return;this.busy=true;this.error='';try{await fn();}catch(e){this.error=e.message;}finally{this.busy=false;}},
 async init(){this.$watch("consignmentMoney",()=>this.queueConsignmentPreview());this.$watch("consignmentItems",()=>this.queueConsignmentPreview());await this.loadAccounts();},
 destroy(){clearTimeout(this.consignmentPreviewTimer);},
 async consignmentCommand(...args){await consignments.consignmentCommand.apply(this,args);if(!this.error&&!this.consignmentPending)await this.loadAccounts();},
 async loadAccounts(){await this.run(async()=>{const query=new URLSearchParams(Object.entries(this.filters).filter(([,v])=>v!==''));query.set('page',String(this.page));const result=(await this.api('/consignment-accounts?'+query)).data;this.rows=result.data;this.totals=result.totals;this.lastPage=result.last_page;});},
 reportUrl(){return '/inventory/operations/cashier/consignment-accounts/report.csv?'+new URLSearchParams(Object.entries(this.filters).filter(([,v])=>v!==''));},
 async detail(id){await this.run(async()=>{this.consignmentSelected=id;await this.selectConsignment();this.prepareConsignment('payment');});},
 };
};
