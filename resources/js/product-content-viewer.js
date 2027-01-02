import {openMediaViewer} from './media-viewer.js';
const boundViews=new WeakSet();
export function bindProductContentViews(root=document){
 for(const view of root.querySelectorAll('[data-product-content-view]')){
  if(boundViews.has(view))continue;boundViews.add(view);
  view.addEventListener('click',event=>{
   const button=event.target.closest('[data-product-photo],[data-product-video]');if(!button)return;event.preventDefault();
   const triggers=[...view.querySelectorAll('[data-product-photo],[data-product-video]')],unique=[],keys=[];
   const key=b=>b.dataset.productPhoto||b.dataset.productUrl;
   for(const trigger of triggers){if(keys.includes(key(trigger)))continue;keys.push(key(trigger));unique.push({title:trigger.dataset.productTitle||trigger.dataset.productAlt,alt:trigger.dataset.productAlt,image:trigger.dataset.productPhoto,video:trigger.hasAttribute('data-product-video')?{provider:trigger.dataset.productProvider,url:trigger.dataset.productUrl,embed:trigger.dataset.productVideo}:null});}
   openMediaViewer(unique,{index:keys.indexOf(key(button)),trigger:button,label:'Contenido del producto'});
  });
 }
}
bindProductContentViews();
