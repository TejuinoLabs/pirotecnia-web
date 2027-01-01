import {bindProductContentViews} from './product-content-viewer.js';
let benefitTimer,benefitGeneration=0,benefitQuote=null,benefitState='pending',appliedPromotionCode='';
import './public-navigation.js';
import './public-analytics.js';
import {createPublicCart} from './public-cart-store.js';
import {createRequestRevisionCart} from './request-revision-cart.js';
let sending = false, confirmed = false, currentStep = 'catalogo', feedbackTimer, trackingUrl = '';
const cartContext=JSON.parse(document.querySelector('[data-public-cart-context]')?.textContent||'{}');
const account=cartContext.account,revisionContext=cartContext.request;
const storage={getItem:key=>localStorage.getItem(key),setItem:(key,value)=>localStorage.setItem(key,value),removeItem:key=>localStorage.removeItem(key)};
const cartStatus=message=>document.querySelectorAll('[data-cart-save-status],[data-draft-save-status]').forEach(node=>node.textContent=message);
async function draftRequest(path,method='GET',data){const response=await fetch(path,{method,credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:data?JSON.stringify(data):undefined});const json=await response.json();if(!response.ok){const error=Error(Object.values(json.errors||{}).flat().join(' ')||json.message||'No pudimos guardar tus cambios.');error.status=response.status;throw error;}return json.data;}
const cartStore = revisionContext ? createRequestRevisionCart({context:revisionContext,storage,request:draftRequest,onChange:()=>renderCart(),onNotice:notice,onStatus:cartStatus,
 readCustomer:()=>{const values={};for(const name of ['name','phone','email','address','address_references','notes','delivery_method','payment_method'])values[name]=form.elements[name].value;values.delivery=form.elements.delivery_method.value!=='pickup';values.privacy_consent=form.elements.privacy_consent.checked;return values;},
 onCustomer:customer=>{if(!customer.delivery_method)form.elements.delivery_method.value=customer.delivery?'legacy':'pickup';for(const [name,value] of Object.entries(customer)){const input=form.elements[name];if(!input)continue;if(input.type==='checkbox')input.checked=!!value;else input.value=value??'';}updateAddressRequired();updateTransferInstructions();updateCustomerSummary();},
 onConflict:remote=>{const node=document.querySelector('[data-draft-conflict]');node.hidden=!remote;node.querySelector('ul').replaceChildren();if(remote)for(const item of remote.latest.items){const li=document.createElement('li');li.textContent=item.name+' · '+item.presentation_label+' · '+item.quantity;node.querySelector('ul').append(li);}}
}) : createPublicCart({account,storage, onChange:()=>renderCart(), onNotice:notice,
 onStatus:cartStatus,isBusy:()=>sending,
 request:async(method,data)=>{const response=await fetch('/catalogo/carrito',{method,credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content,'X-Public-Cart-Owner':String(account)},body:data?JSON.stringify(data):undefined});const json=await response.json();if(!response.ok){const error=Error(Object.values(json.errors||{}).flat().join(' ')||json.message||'No se pudo guardar el carrito.');error.status=response.status;throw error;}return json.data;}
});
const cart = cartStore.cart;
const container = document.querySelector('[data-request-cart]');
const form = document.querySelector('[data-public-request]');
const money = cents => '$' + (cents / 100n).toLocaleString('es-MX') + '.' + String(cents % 100n).padStart(2, '0') + ' MXN';
const cents = price => { const [whole, fraction = ''] = String(price).split('.'); return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0').slice(0, 2)); };
function totals() {
 let known = 0n, pending = 0, quantity = 0;
 for (const line of cart.values()) { quantity += line.quantity; if (line.price === null) pending++; else known += cents(line.price) * BigInt(line.quantity); }
 return { known, pending, quantity };
}
function notice(message) {
 const node = document.querySelector('[data-cart-feedback]'); node.textContent = message; node.hidden = false;
 clearTimeout(feedbackTimer); feedbackTimer = setTimeout(() => { node.hidden = true; }, 3500);
}
function updateProductQuantities(){for(const article of document.querySelectorAll('.shop-product')){const select=article.querySelector('.public-presentation'),quantity=cart.get(Number(select?.value))?.quantity||0,control=article.querySelector('[data-product-quantity]'),add=article.querySelector('[data-public-add]');if(!control||!add)continue;control.hidden=quantity===0;add.hidden=quantity>0;control.querySelector('[data-public-quantity]').textContent=quantity;control.querySelector('[data-public-more]').disabled=quantity>=999999||sending;control.querySelector('[data-public-less]').disabled=sending;const name=select.selectedOptions[0]?.dataset.name||'producto';control.querySelector('[data-public-less]').setAttribute('aria-label','Quitar una unidad de '+name);control.querySelector('[data-public-more]').setAttribute('aria-label','Agregar una unidad de '+name);}}
function renderRequestCard() {
 const node=document.querySelector('[data-cart-summary] [data-public-summary]');if(!node)return;
 node.replaceChildren();
 const list=document.createElement('ul');list.className='shop-card-products';list.setAttribute('aria-label','Productos de la solicitud');
 for(const line of cart.values()){
  const item=document.createElement('li'),info=document.createElement('div'),name=document.createElement('strong'),price=document.createElement('span'),amount=document.createElement('strong');
  name.textContent=line.name;price.textContent=line.price==null?`${line.quantity} × Precio por confirmar`:`${line.quantity} × ${money(cents(line.price))}`;
  amount.textContent=line.price==null?'Pendiente':money(cents(line.price)*BigInt(line.quantity));amount.className='shop-card-line-amount';info.className='shop-card-product-meta';info.append(price,amount);item.append(name,info);list.append(item);
 }
 const {known,pending}=totals(),details=document.createElement('dl');details.className='shop-card-totals';
 const row=(label,value,className='')=>{const r=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');r.className=className;dt.textContent=label;dd.textContent=value;r.append(dt,dd);details.append(r);};
 const discount=benefitQuote&&Number.isSafeInteger(benefitQuote.discount_cents)&&benefitQuote.discount_cents>=0?BigInt(benefitQuote.discount_cents):0n;
 const ready=benefitState==='ready',discountLabel=ready?(discount?`− ${money(discount)}`:money(0n)):benefitState==='error'?'Por confirmar':'Calculando…';
 row(pending?'Subtotal conocido':'Subtotal',money(known));
 row('Descuentos aplicados',discountLabel,'shop-card-discount');
 if(ready)for(const benefit of benefitQuote?.benefits||[])if(Number.isSafeInteger(benefit.discount_cents)&&benefit.discount_cents>0)row(benefit.title,`− ${money(BigInt(benefit.discount_cents))}`,'shop-card-benefit');
 row(pending?'Total conocido':'Total',ready?money(known>discount?known-discount:0n):benefitState==='error'?'Por confirmar':'Calculando…','shop-card-total');
 node.append(list,details);
 if(pending){const note=document.createElement('p');note.className='shop-card-price-note';note.textContent='El total no incluye los productos con precio pendiente de confirmar.';node.append(note);}
}
function updateSummary() {
 updateProductQuantities();
 if (!form) return;
 const { known, pending, quantity } = totals();
 document.querySelectorAll('[data-cart-count]').forEach(node => { node.textContent = quantity; });
 document.querySelector('[data-open-cart]').setAttribute('aria-label', `Ver carrito, ${quantity} artículos`);
 for (const node of document.querySelectorAll('[data-public-summary]')) {
  if(node.closest('[data-cart-summary]')){renderRequestCard();continue;}
  node.replaceChildren();
  const deliveryControl=form.elements.delivery_method,method=deliveryControl.value,fee=method==='rapid'?deliveryControl.dataset.rapidFee:method==='scheduled'?deliveryControl.dataset.scheduledFee:'0';const shipping=cents(fee||'0');
  for (const [label, value] of [['Productos', `${cart.size} presentaciones · ${quantity} artículos`], [pending ? 'Importe conocido' : 'Importe de referencia', money(known)],['Envío',method==='legacy'?'Por confirmar':money(shipping)],['Total antes de beneficios',money(known+shipping)]]) {
   const row = document.createElement('p'), text = document.createElement('span'), amount = document.createElement('strong'); text.textContent = label; amount.textContent = value; row.append(text, amount); node.append(row);
  }
  if (pending) { const note = document.createElement('p'); note.className = 'shop-pending'; note.textContent = `${pending} ${pending === 1 ? 'precio pendiente' : 'precios pendientes'} de confirmar`; node.append(note); }
 }
 document.querySelector('[data-cart-summary]').hidden = !cart.size;
 document.querySelector('[data-cart-dock]').hidden = !cart.size || !['catalogo', 'carrito'].includes(currentStep);
 document.querySelector('[data-cart-dock]').classList.toggle('is-cart', currentStep === 'carrito');
 document.querySelector('[data-dock-cart-link]').hidden = currentStep !== 'catalogo';
 document.querySelector('[data-dock-checkout-link]').hidden = currentStep !== 'carrito';
 document.querySelector('[data-cart-dock-count]').textContent = `${quantity} ${quantity === 1 ? 'artículo' : 'artículos'} en tu carrito`;
 document.querySelector('[data-cart-dock-total]').textContent = (pending ? 'Importe conocido: ' : '') + money(known);
}
function changeQuantity(id, value) {
 const quantity = Number(value), line = cart.get(id);
 if (!line || !Number.isInteger(quantity) || quantity < 1 || quantity > 999999) return false;
 return cartStore.set(id,quantity);
}
function renderCheckout() {
 const node = document.querySelector('[data-checkout-items]'); node.replaceChildren();
 for (const line of cart.values()) { const row = document.createElement('p'), name = document.createElement('span'), count = document.createElement('strong'); name.textContent = line.name; count.textContent = `× ${line.quantity}`; row.append(name, count); node.append(row); }
}
function renderCart() {
 if (!container) return;
 const focus=document.activeElement?.dataset.cartFocus;
 container.replaceChildren();
 if (!cart.size) {
  const empty = document.createElement('div'); empty.className = 'shop-empty';
  const title = document.createElement('h2'), text = document.createElement('p'), link = document.createElement('a'); title.textContent = 'Tu carrito está vacío'; text.textContent = 'Elige los productos que necesitas para preparar tu solicitud.'; link.href = '#catalogo'; link.className = 'shop-button'; link.textContent = 'Explorar productos'; empty.append(title, text, link); container.append(empty);
 }
 for (const [id, line] of cart) {
  const row = document.createElement('article'); row.className = 'shop-cart-line';
  const info = document.createElement('div'), title = document.createElement('h2'), price = document.createElement('p'); title.textContent = line.name; price.textContent = line.price === null ? 'Precio por confirmar' : money(cents(line.price)) + ' por presentación'; info.append(title, price);
  const controls = document.createElement('div'); controls.className = 'shop-quantity';
  const less = document.createElement('button'), input = document.createElement('input'), more = document.createElement('button'), remove = document.createElement('button');
  less.type = more.type = remove.type = 'button'; less.textContent = '−'; more.textContent = '+'; less.setAttribute('aria-label', 'Disminuir cantidad de ' + line.name); more.setAttribute('aria-label', 'Aumentar cantidad de ' + line.name);
  less.dataset.cartFocus='less-'+id;more.dataset.cartFocus='more-'+id;input.dataset.cartFocus='quantity-'+id;remove.dataset.cartFocus='remove-'+id;input.type = 'number'; input.min = '1'; input.max = '999999'; input.value = line.quantity; input.setAttribute('aria-label', 'Cantidad de ' + line.name); less.disabled = line.quantity === 1; more.disabled = line.quantity === 999999;
  const sync = value => { if (!changeQuantity(id, value)) { input.value = line.quantity; notice('Ingresa una cantidad entera entre 1 y 999999.'); return; } input.value = line.quantity; less.disabled = line.quantity === 1; more.disabled = line.quantity === 999999; };
  input.addEventListener('change', () => sync(input.value)); less.addEventListener('click', () => sync(line.quantity - 1)); more.addEventListener('click', () => sync(line.quantity + 1));
  remove.className = 'shop-remove'; remove.textContent = 'Quitar'; remove.setAttribute('aria-label', 'Quitar ' + line.name); remove.addEventListener('click', () => { cartStore.set(id,0); notice('Producto retirado del carrito.'); document.querySelector('#cart-title').focus({ preventScroll: true }); });
  controls.append(less, input, more); row.append(info, controls, remove); container.append(row);
 }
 renderCheckout(); updateSummary(); scheduleBenefits();
 if(focus)container.querySelector('[data-cart-focus="'+focus+'"]')?.focus({preventScroll:true});
}
function navigate() {
 clearTimeout(feedbackTimer); document.querySelector('[data-cart-feedback]').hidden = true;
 let step = form ? (location.hash.slice(1) || 'catalogo') : 'catalogo';
 if (!['catalogo', 'carrito', 'datos', 'confirmacion'].includes(step)) step = 'catalogo';
 if (step === 'confirmacion' && !confirmed) step = 'catalogo';
 if (step === 'datos' && !cart.size) { step = 'carrito'; notice('Agrega productos al carrito antes de completar tus datos.'); }
 if (sending && step !== currentStep) { history.replaceState(null, '', '#' + currentStep); return; }
 currentStep = step;
 document.querySelectorAll('[data-shop-panel]').forEach(panel => { panel.hidden = panel.dataset.shopPanel !== step; });
 if (location.hash !== '#' + step) history.replaceState(null, '', '#' + step);
 updateSummary(); window.scrollTo({ top: 0, behavior: 'instant' });
 document.querySelector(`[data-shop-panel="${step}"] h1`)?.focus({ preventScroll: true });
}
function bindCatalog(){
 bindProductContentViews(document.querySelector('[data-catalog-browser]'));
const region=document.querySelector('[data-catalog-browser]'),drawer=region.querySelector('[data-filter-drawer]');
cartStore.prune(new Set(JSON.parse(region.querySelector('[data-public-eligibility]').dataset.publicEligibility)));
cartStore.updateNames?.([...region.querySelectorAll('.public-presentation option')].map(option=>({presentation_id:Number(option.value),name:option.dataset.name})));
region.querySelector('[data-catalog-search]').addEventListener('submit',event=>{event.preventDefault();const data=new URLSearchParams(new FormData(event.target));updateCatalog('/catalogo?'+data);});
region.querySelector('[data-open-filters]').addEventListener('click',()=>{drawer.showModal();document.body.classList.add('shop-drawer-open');});
region.querySelector('[data-close-filters]').addEventListener('click',()=>drawer.close());
drawer.addEventListener('close',()=>{document.body.classList.remove('shop-drawer-open');region.querySelector('[data-open-filters]')?.focus({preventScroll:true});});
drawer.addEventListener('click',event=>{if(event.target===drawer){const r=drawer.getBoundingClientRect();if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)drawer.close();}});
const filters=region.querySelector('[data-catalog-filters]'),maximum=filters.elements.max_price;
filters.addEventListener('input',()=>maximum.setCustomValidity(''));
filters.addEventListener('submit',async event=>{event.preventDefault();maximum.setCustomValidity('');const min=filters.elements.min_price.value,max=maximum.value;if(min!==''&&max!==''&&Number(max)<Number(min)){maximum.setCustomValidity('El precio máximo debe ser mayor o igual al mínimo.');maximum.reportValidity();return;}if(!filters.reportValidity())return;const data=new URLSearchParams(new FormData(filters));drawer.close();await updateCatalog('/catalogo?'+data);document.querySelector('[data-open-filters]')?.focus({preventScroll:true});});
for (const select of region.querySelectorAll('.public-presentation')) {
 select.addEventListener('change',()=>{updateProductQuantities();const option=select.selectedOptions[0];if(option)select.closest('article').querySelector('[data-product-price]').textContent=option.dataset.price===''?'Precio por confirmar':money(cents(option.dataset.price));});
}
for(const article of region.querySelectorAll('.shop-product')){const select=article.querySelector('.public-presentation');for(const [selector,delta]of [['[data-public-less]',-1],['[data-public-more]',1]])article.querySelector(selector)?.addEventListener('click',()=>{if(sending)return;const option=select.selectedOptions[0],id=Number(option.value);if(delta>0&&(cart.get(id)?.quantity||0)>=999999)return;cartStore.adjust(id,delta,{name:option.dataset.name,price:option.dataset.price===''?null:option.dataset.price,quantity:0});if(delta<0&&!cart.has(id))article.querySelector('[data-public-add]')?.focus({preventScroll:true});});}
for (const button of document.querySelectorAll('[data-public-add]')) {
 const select = button.closest('article').querySelector('select'), price = button.closest('article').querySelector('[data-product-price]');
 select.addEventListener('change', () => { const option = select.selectedOptions[0]; price.textContent = option.dataset.price === '' ? 'Precio por confirmar' : money(cents(option.dataset.price)); });
 button.addEventListener('click', () => {
  const option = select.selectedOptions[0]; if (!option || sending) return;
  const id = Number(option.value), previous = cart.get(id); if (previous?.quantity >= 999999) { notice('Alcanzaste la cantidad máxima de esta presentación.'); return; }
  if(cartStore.adjust(id,1,{name:option.dataset.name,price:option.dataset.price===''?null:option.dataset.price,quantity:0}))notice('Agregado al carrito. Puedes seguir eligiendo o ajustar la cantidad.');
 });
}
updateProductQuantities();
}
bindCatalog();
let catalogController;
let catalogQuery=location.pathname+location.search;
async function updateCatalog(target,push=true){const url=new URL(target,location.origin);if(url.origin!==location.origin||url.pathname!=='/catalogo')return;if(revisionContext)url.searchParams.set('solicitud',new URL(revisionContext.tracking).pathname.split('/').pop());catalogController?.abort();const controller=new AbortController();catalogController=controller;const region=document.querySelector('[data-catalog-browser]');region.setAttribute('aria-busy','true');try{const r=await fetch(url.pathname+url.search,{signal:controller.signal,headers:{Accept:'text/html'}});if(!r.ok)throw Error();const html=new DOMParser().parseFromString(await r.text(),'text/html').querySelector('[data-catalog-browser]');if(!html)throw Error();document.querySelector('[data-filter-drawer]')?.close();document.body.classList.remove('shop-drawer-open');region.replaceChildren(...html.childNodes);catalogQuery=url.pathname+url.search;bindCatalog();region.querySelector('#catalog-title')?.focus({preventScroll:true});if(push)history.pushState(null,'',url.pathname+url.search+'#catalogo');}catch(e){if(e.name!=='AbortError')notice('No se pudieron actualizar los productos. Tu carrito sigue disponible.');}finally{if(controller===catalogController)region.removeAttribute('aria-busy');}}
document.addEventListener('click',async event=>{const link=event.target.closest('[data-catalog-browser] a');if(link&&!event.metaKey&&!event.ctrlKey&&!event.shiftKey){const url=new URL(link.href);if(url.pathname==='/catalogo'&&url.origin===location.origin){event.preventDefault();const pagination=Boolean(link.closest('.shop-pagination'));await updateCatalog(url.href);if(pagination)document.querySelector('#catalog-title')?.scrollIntoView({block:'start'});}}});
window.addEventListener('popstate',()=>{if(location.pathname+location.search!==catalogQuery)void updateCatalog(location.href,false);});
if(!revisionContext)try { const previous = localStorage.getItem('psr.public.request'); if (previous && /^[0-9a-f-]{36}$/i.test(previous)) form.elements.request_id.value = previous; else localStorage.setItem('psr.public.request', form.elements.request_id.value); } catch {}
form?.addEventListener('submit', async event => {
 event.preventDefault(); if (sending) return;
 const error = form.querySelector('[data-request-error]'), button = form.querySelector('[type=submit]'); error.hidden = true;
 if (!cart.size) { location.hash = 'carrito'; notice('Agrega productos antes de enviar la solicitud.'); return; }
 const data = Object.fromEntries(new FormData(form)); data.promotion_code=appliedPromotionCode||null; data.items = [...cart].map(([id, line]) => ({ presentation_id: id, quantity: line.quantity })); data.delivery = form.elements.delivery_method.value !== 'pickup'; data.privacy_consent = form.elements.privacy_consent.checked; if (event.submitter?.name === 'assistance') data.assistance = true;
 sending = true; form.querySelectorAll('input,textarea,select,button').forEach(control => { control.disabled = true; }); button.disabled = true; button.textContent = 'Enviando solicitud…'; form.setAttribute('aria-busy', 'true');
 try {
  if(revisionContext){await cartStore.submit();location.assign(revisionContext.tracking);return;}
  const response = await fetch('/catalogo/solicitudes', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(data) });
  const json = await response.json();
  if (!response.ok) {
   const retryHeader=Number(response.headers.get('Retry-After'));
   const retrySeconds=Number.isFinite(retryHeader)&&retryHeader>0?Math.ceil(retryHeader):60;
   const messages = { 403: 'No se puede enviar esta solicitud. Consulta a nuestro equipo.', 404: 'El catálogo cambió o dejó de estar disponible. Conservamos tu carrito para que puedas revisarlo.', 419: 'La sesión del formulario venció. Conserva tus datos y recarga el catálogo antes de reintentar.', 429: 'Se alcanzó el límite de envíos. Espera '+retrySeconds+' segundos y vuelve a intentar. Tu carrito se conserva.', 500: 'No se pudo confirmar la solicitud. Reintenta la misma operación.' };
   throw Error(response.status === 422 ? (Object.values(json.errors || {}).flat().join(' ') || json.message || 'Revisa los datos de tu solicitud.') : (messages[response.status] || 'No se pudo registrar la solicitud. Reintenta la misma operación.'));
  }
  document.querySelector('[data-request-reference]').textContent = 'Tu referencia: ' + json.data.reference;
  document.querySelector('[data-request-result]').textContent = json.data.message || 'Nuestro equipo revisará tu solicitud antes de confirmar la operación.';
  trackingUrl=typeof json.data.tracking_url==='string'?json.data.tracking_url:'';
  const tracking=document.querySelector('[data-tracking-link]');tracking.href=trackingUrl;tracking.hidden=!trackingUrl;
  const copyTracking=document.querySelector('[data-copy-tracking]');copyTracking.hidden=!trackingUrl;copyTracking.textContent='Copiar enlace de seguimiento';
  document.querySelector('[data-copy-tracking-status]').textContent='';document.querySelector('[data-copy-tracking-fallback]').hidden=true;document.querySelector('[data-copy-tracking-value]').value=trackingUrl;
  const transferConfirmation=document.querySelector('[data-transfer-confirmation]');
  if(transferConfirmation){transferConfirmation.hidden=data.payment_method!=='transfer';transferConfirmation.querySelectorAll('[data-transfer-reference]').forEach(node=>node.textContent=json.data.reference);transferConfirmation.querySelectorAll('[data-transfer-proof-link]').forEach(link=>{const url=new URL(link.href);url.searchParams.set('text','Hola, envío el comprobante de transferencia de mi pedido '+json.data.reference+'.');link.href=url.toString();});}
  confirmed = true; cartStore.consume(data.items); form.reset();updateAddressRequired();updateTransferInstructions(); form.elements.request_id.value = crypto.randomUUID();
  try { localStorage.setItem('psr.public.request', form.elements.request_id.value); } catch {}
  sending = false; if(json.data.checkout_url){location.assign(json.data.checkout_url);return;}location.hash = 'confirmacion';
 } catch (e) { error.textContent = e instanceof TypeError || e instanceof SyntaxError ? 'No se pudo confirmar el envío. Conservamos tu carrito y tus datos; revisa tu conexión y reintenta la misma solicitud.' : (e.message || 'No se pudo enviar la solicitud. Reintenta sin cambiar la referencia.'); error.hidden = false; error.focus(); }
 finally { sending = false; form.querySelectorAll('input,textarea,select,button').forEach(control => { control.disabled = false; }); button.disabled = false; button.textContent = revisionContext?'Volver a enviar solicitud':'Enviar mi solicitud →'; form.removeAttribute('aria-busy');if(revisionContext&&cartStore.submissionPending())form.querySelectorAll('input,textarea').forEach(control=>control.disabled=true);updateProductQuantities();void cartStore.sync(); }
});
window.addEventListener('hashchange', navigate);
window.addEventListener('beforeunload', event => { if (sending||cartStore.hasPendingWrites?.()) { event.preventDefault(); event.returnValue = ''; } });
renderCart(); navigate();queueMicrotask(()=>void cartStore.start());
window.addEventListener('online',()=>void cartStore.sync());
window.addEventListener('focus',()=>void cartStore.sync());
let cartSyncTimer;
function resumeCartSync(){clearInterval(cartSyncTimer);cartSyncTimer=setInterval(()=>{if(document.visibilityState!=='hidden')void cartStore.sync();},10000);}
resumeCartSync();window.addEventListener('pageshow',event=>{if(event.persisted){resumeCartSync();void cartStore.sync();}});
window.addEventListener('pagehide',()=>clearInterval(cartSyncTimer),{once:true});

function updateCustomerSummary(){const node=document.querySelector('[data-existing-customer-summary]');if(node&&form)node.textContent='Datos de contacto: '+(form.elements.name.value||'por completar')+' · '+(form.elements.phone.value||'por completar');}
function updateTransferInstructions(){const node=document.querySelector('[data-transfer-selection]');if(node&&form)node.hidden=form.elements.payment_method.value!=='transfer';}
form?.elements.payment_method.addEventListener('change',updateTransferInstructions);updateTransferInstructions();
function updateAddressRequired(){if(form)form.elements.address.required=form.elements.delivery_method.value!=='pickup';}
form?.elements.delivery_method.addEventListener('change',()=>{updateAddressRequired();updateSummary();});updateAddressRequired();
if(revisionContext){
 form.addEventListener('input',()=>{cartStore.customerChanged();updateCustomerSummary();});form.addEventListener('change',()=>{cartStore.customerChanged();updateCustomerSummary();});
 form.addEventListener('invalid',()=>{location.hash='datos';},true);
 const action=async operation=>{try{await operation();}catch(error){notice(error.message);}};
 document.querySelector('[data-draft-keep]').addEventListener('click',()=>void action(()=>cartStore.resolve(true)));
 document.querySelector('[data-draft-remote]').addEventListener('click',()=>void action(()=>cartStore.resolve(false)));
 document.querySelector('[data-cancel-request-draft]').addEventListener('click',()=>{if(confirm('¿Descartar solo los cambios que todavía no enviaste? La solicitud y su historial se conservarán.'))void action(async()=>{await cartStore.cancel();location.assign(revisionContext.tracking);});});
}

document.querySelector('[data-copy-tracking]')?.addEventListener('click',async event=>{
 const button=event.currentTarget,status=document.querySelector('[data-copy-tracking-status]'),fallback=document.querySelector('[data-copy-tracking-fallback]'),value=document.querySelector('[data-copy-tracking-value]');
 if(!trackingUrl||button.disabled)return;button.disabled=true;
 try{await navigator.clipboard.writeText(trackingUrl);button.textContent='Enlace copiado';status.textContent='Enlace de seguimiento copiado. Guárdalo para consultar o actualizar tu pedido.';fallback.hidden=true;}
 catch{button.textContent='Copiar enlace de seguimiento';status.textContent='Tu solicitud ya se envió. No se pudo copiar automáticamente; selecciona y copia el enlace de abajo.';fallback.hidden=false;value.value=trackingUrl;value.focus();value.select();}
 finally{button.disabled=false;}
});


function scheduleBenefits(delay=350){
 clearTimeout(benefitTimer);const generation=++benefitGeneration;benefitQuote=null;benefitState='pending';renderRequestCard();
 benefitTimer=setTimeout(async()=>{
 const out=document.querySelector('[data-promotion-result]');if(!out)return;
 const items=[...cart].map(([presentation_id,line])=>({presentation_id:Number(presentation_id),quantity:Number(line.quantity)}));
 if(!items.length){benefitState='ready';benefitQuote={discount_cents:0,benefits:[]};renderRequestCard();out.textContent='Agrega artículos para consultar tus beneficios.';return;}
 const code=appliedPromotionCode;
 try{const response=await fetch('/promociones/estimar',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||''},body:JSON.stringify({items,code,...(revisionContext?.token?{request_token:revisionContext.token}:{})})});const data=await response.json();if(generation!==benefitGeneration)return;if(!response.ok)throw Error();benefitQuote=data;benefitState='ready';renderRequestCard();out.textContent=data.discount_cents>0?'Descuento incluido en el total.':'Sin promociones aplicadas.';showPromotionCodeStatus(data.code_feedback?.message||(code?'Código consultado. Revisa los descuentos del resumen.':'Sin código promocional aplicado.'),data.code_feedback?.status==='rejected');}
 catch{if(generation===benefitGeneration){benefitQuote=null;benefitState='error';renderRequestCard();out.textContent='No fue posible confirmar los beneficios. Tu carrito se conserva.';showPromotionCodeStatus('No se pudo validar el código. Pulsa Aplicar promoción para reintentar.');}}
 },delay);
}
function showPromotionCodeStatus(message='',invalid=false){
 const input=document.querySelector('[data-promotion-code]'),status=document.querySelector('[data-promotion-code-status]');
 if(!input||!status)return;
 const edited=input.value.trim()!==appliedPromotionCode;
 status.textContent=edited?'Tienes cambios sin aplicar. Presiona Enter o pulsa Aplicar promoción.':message||'Presiona Enter o pulsa Aplicar promoción para validar el código.';
 input.setAttribute('aria-invalid',String(!edited&&invalid));
}
function applyPromotionCode(){
 if(sending)return;
 const input=document.querySelector('[data-promotion-code]');if(!input)return;
 appliedPromotionCode=input.value.trim();input.value=appliedPromotionCode;
 showPromotionCodeStatus(cart.size?'Validando promoción…':'Agrega productos al carrito para validar tu código.');
 scheduleBenefits(0);
}
document.querySelector('[data-promotion-code]')?.addEventListener('input',()=>showPromotionCodeStatus());
document.querySelector('[data-promotion-code]')?.addEventListener('keydown',event=>{
 if(event.key!=='Enter'||event.isComposing||event.repeat)return;
 event.preventDefault();applyPromotionCode();
});
document.querySelector('[data-apply-promotion]')?.addEventListener('click',applyPromotionCode);
