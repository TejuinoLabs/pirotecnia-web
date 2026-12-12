import './public-navigation.js';
import './public-analytics.js';
// Cart storage is opt-in for administrators; personal data stays in memory.
const retention=document.querySelector('[data-keep-public-cart]');
const storageKey = 'psr.public.cart.'+(retention?.dataset.keepPublicCart||'disabled');
let saved = [];
try { localStorage.removeItem('psr.public.cart');if(retention){saved=JSON.parse(localStorage.getItem(storageKey)||'[]');retention.checked=Array.isArray(saved)&&saved.length>0;}} catch {}
const validPrice = value => value === null || /^\d{1,9}(?:\.\d{1,2})?$/.test(String(value));
const cart = new Map(Array.isArray(saved) ? saved.filter(e => Array.isArray(e) && Number.isInteger(e[0]) && e[0] > 0 && Number.isInteger(e[1]?.quantity) && e[1].quantity > 0 && e[1].quantity <= 999999 && typeof e[1].name === 'string' && validPrice(e[1].price)) : []);
const container = document.querySelector('[data-request-cart]');
const form = document.querySelector('[data-public-request]');
let sending = false, confirmed = false, currentStep = 'catalogo', feedbackTimer;
const money = cents => '$' + (cents / 100n).toLocaleString('es-MX') + '.' + String(cents % 100n).padStart(2, '0') + ' MXN';
const cents = price => { const [whole, fraction = ''] = String(price).split('.'); return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0').slice(0, 2)); };
function totals() {
 let known = 0n, pending = 0, quantity = 0;
 for (const line of cart.values()) { quantity += line.quantity; if (line.price === null) pending++; else known += cents(line.price) * BigInt(line.quantity); }
 return { known, pending, quantity };
}
function persist() { try { if(retention?.checked&&cart.size)localStorage.setItem(storageKey, JSON.stringify([...cart]));else localStorage.removeItem(storageKey); } catch {notice('No se pudo guardar el carrito en este navegador.');} }
retention?.addEventListener('change',()=>{persist();notice(retention.checked?'Carrito guardado para continuar después.':'Guardado desactivado. El carrito se mantiene solo mientras uses esta página.');});
function notice(message) {
 const node = document.querySelector('[data-cart-feedback]'); node.textContent = message; node.hidden = false;
 clearTimeout(feedbackTimer); feedbackTimer = setTimeout(() => { node.hidden = true; }, 3500);
}
function updateSummary() {
 if (!form) return;
 const { known, pending, quantity } = totals();
 document.querySelectorAll('[data-cart-count]').forEach(node => { node.textContent = quantity; });
 document.querySelector('[data-open-cart]').setAttribute('aria-label', `Ver carrito, ${quantity} artículos`);
 for (const node of document.querySelectorAll('[data-public-summary]')) {
  node.replaceChildren();
  for (const [label, value] of [['Productos', `${cart.size} presentaciones · ${quantity} artículos`], [pending ? 'Importe conocido' : 'Importe de referencia', money(known)]]) {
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
 line.quantity = quantity; persist(); updateSummary(); renderCheckout(); return true;
}
function renderCheckout() {
 const node = document.querySelector('[data-checkout-items]'); node.replaceChildren();
 for (const line of cart.values()) { const row = document.createElement('p'), name = document.createElement('span'), count = document.createElement('strong'); name.textContent = line.name; count.textContent = `× ${line.quantity}`; row.append(name, count); node.append(row); }
}
function renderCart() {
 if (!container) return;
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
  input.type = 'number'; input.min = '1'; input.max = '999999'; input.value = line.quantity; input.setAttribute('aria-label', 'Cantidad de ' + line.name); less.disabled = line.quantity === 1; more.disabled = line.quantity === 999999;
  const sync = value => { if (!changeQuantity(id, value)) { input.value = line.quantity; notice('Ingresa una cantidad entera entre 1 y 999999.'); return; } input.value = line.quantity; less.disabled = line.quantity === 1; more.disabled = line.quantity === 999999; };
  input.addEventListener('change', () => sync(input.value)); less.addEventListener('click', () => sync(line.quantity - 1)); more.addEventListener('click', () => sync(line.quantity + 1));
  remove.className = 'shop-remove'; remove.textContent = 'Quitar'; remove.setAttribute('aria-label', 'Quitar ' + line.name); remove.addEventListener('click', () => { cart.delete(id); persist(); renderCart(); notice('Producto retirado del carrito.'); document.querySelector('#cart-title').focus({ preventScroll: true }); });
  controls.append(less, input, more); row.append(info, controls, remove); container.append(row);
 }
 renderCheckout(); updateSummary();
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
const region=document.querySelector('[data-catalog-browser]'),drawer=region.querySelector('[data-filter-drawer]');
const allowed=new Set(JSON.parse(region.querySelector('[data-public-eligibility]').dataset.publicEligibility));let removed=false;for(const id of cart.keys()){if(!allowed.has(id)){cart.delete(id);removed=true;}}if(removed){persist();renderCart();notice('Se retiraron artículos que ya no admiten solicitudes desde el sitio.');}
region.querySelector('[data-catalog-search]').addEventListener('submit',event=>{event.preventDefault();const data=new URLSearchParams(new FormData(event.target));updateCatalog('/catalogo?'+data);});
region.querySelector('[data-open-filters]').addEventListener('click',()=>{drawer.showModal();document.body.classList.add('shop-drawer-open');});
region.querySelector('[data-close-filters]').addEventListener('click',()=>drawer.close());
drawer.addEventListener('close',()=>{document.body.classList.remove('shop-drawer-open');region.querySelector('[data-open-filters]')?.focus({preventScroll:true});});
drawer.addEventListener('click',event=>{if(event.target===drawer){const r=drawer.getBoundingClientRect();if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)drawer.close();}});
const filters=region.querySelector('[data-catalog-filters]'),maximum=filters.elements.max_price;
filters.addEventListener('input',()=>maximum.setCustomValidity(''));
filters.addEventListener('submit',async event=>{event.preventDefault();maximum.setCustomValidity('');const min=filters.elements.min_price.value,max=maximum.value;if(min!==''&&max!==''&&Number(max)<Number(min)){maximum.setCustomValidity('El precio máximo debe ser mayor o igual al mínimo.');maximum.reportValidity();return;}if(!filters.reportValidity())return;const data=new URLSearchParams(new FormData(filters));drawer.close();await updateCatalog('/catalogo?'+data);document.querySelector('[data-open-filters]')?.focus({preventScroll:true});});
for (const select of region.querySelectorAll('.public-presentation')) {
 select.addEventListener('change',()=>{const option=select.selectedOptions[0];if(option)select.closest('article').querySelector('[data-product-price]').textContent=option.dataset.price===''?'Precio por confirmar':money(cents(option.dataset.price));});
}
for (const button of document.querySelectorAll('[data-public-add]')) {
 const select = button.closest('article').querySelector('select'), price = button.closest('article').querySelector('[data-product-price]');
 select.addEventListener('change', () => { const option = select.selectedOptions[0]; price.textContent = option.dataset.price === '' ? 'Precio por confirmar' : money(cents(option.dataset.price)); });
 button.addEventListener('click', () => {
  const option = select.selectedOptions[0]; if (!option || sending) return;
  const id = Number(option.value), previous = cart.get(id); if (previous?.quantity >= 999999) { notice('Alcanzaste la cantidad máxima de esta presentación.'); return; }
  cart.set(id, { name: option.dataset.name, price: option.dataset.price === '' ? null : option.dataset.price, quantity: (previous?.quantity || 0) + 1 }); persist(); renderCart(); notice('Agregado al carrito. Puedes seguir eligiendo o revisar tu selección.');
 });
}
}
bindCatalog();
let catalogController;
let catalogQuery=location.pathname+location.search;
async function updateCatalog(target,push=true){const url=new URL(target,location.origin);if(url.origin!==location.origin||url.pathname!=='/catalogo')return;catalogController?.abort();const controller=new AbortController();catalogController=controller;const region=document.querySelector('[data-catalog-browser]');region.setAttribute('aria-busy','true');try{const r=await fetch(url.pathname+url.search,{signal:controller.signal,headers:{Accept:'text/html'}});if(!r.ok)throw Error();const html=new DOMParser().parseFromString(await r.text(),'text/html').querySelector('[data-catalog-browser]');if(!html)throw Error();document.querySelector('[data-filter-drawer]')?.close();document.body.classList.remove('shop-drawer-open');region.replaceChildren(...html.childNodes);catalogQuery=url.pathname+url.search;bindCatalog();region.querySelector('#catalog-title')?.focus({preventScroll:true});if(push)history.pushState(null,'',url.pathname+url.search+'#catalogo');}catch(e){if(e.name!=='AbortError')notice('No se pudieron actualizar los productos. Tu carrito sigue disponible.');}finally{if(controller===catalogController)region.removeAttribute('aria-busy');}}
document.addEventListener('click',async event=>{const link=event.target.closest('[data-catalog-browser] a');if(link&&!event.metaKey&&!event.ctrlKey&&!event.shiftKey){const url=new URL(link.href);if(url.pathname==='/catalogo'&&url.origin===location.origin){event.preventDefault();const pagination=Boolean(link.closest('.shop-pagination'));await updateCatalog(url.href);if(pagination)document.querySelector('#catalog-title')?.scrollIntoView({block:'start'});}}});
window.addEventListener('popstate',()=>{if(location.pathname+location.search!==catalogQuery)void updateCatalog(location.href,false);});
try { const previous = localStorage.getItem('psr.public.request'); if (previous && /^[0-9a-f-]{36}$/i.test(previous)) form.elements.request_id.value = previous; else localStorage.setItem('psr.public.request', form.elements.request_id.value); } catch {}
form?.addEventListener('submit', async event => {
 event.preventDefault(); if (sending) return;
 const error = form.querySelector('[data-request-error]'), button = form.querySelector('[type=submit]'); error.hidden = true;
 if (!cart.size) { location.hash = 'carrito'; notice('Agrega productos antes de enviar la solicitud.'); return; }
 const data = Object.fromEntries(new FormData(form)); data.items = [...cart].map(([id, line]) => ({ presentation_id: id, quantity: line.quantity })); data.delivery = form.elements.delivery.type === 'checkbox' && form.elements.delivery.checked; data.privacy_consent = form.elements.privacy_consent.checked;
 sending = true; form.querySelectorAll('input,textarea,button').forEach(control => { control.disabled = true; }); button.disabled = true; button.textContent = 'Enviando solicitud…'; form.setAttribute('aria-busy', 'true');
 try {
  const response = await fetch('/catalogo/solicitudes', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(data) });
  const json = await response.json();
  if (!response.ok) {
   const messages = { 403: 'No se puede enviar esta solicitud. Consulta a nuestro equipo.', 404: 'El catálogo cambió o dejó de estar disponible. Conservamos tu carrito para que puedas revisarlo.', 419: 'La sesión del formulario venció. Conserva tus datos y recarga el catálogo antes de reintentar.', 429: 'Se recibieron varias solicitudes. Espera un momento y vuelve a intentar.', 500: 'No se pudo confirmar la solicitud. Reintenta la misma operación.' };
   throw Error(response.status === 422 ? (Object.values(json.errors || {}).flat().join(' ') || json.message || 'Revisa los datos de tu solicitud.') : (messages[response.status] || 'No se pudo registrar la solicitud. Reintenta la misma operación.'));
  }
  document.querySelector('[data-request-reference]').textContent = 'Tu referencia: ' + json.data.reference;
  document.querySelector('[data-request-result]').textContent = json.data.message || 'Nuestro equipo revisará tu solicitud antes de confirmar la operación.';
  const tracking=document.querySelector('[data-tracking-link]');tracking.href=json.data.tracking_url;tracking.hidden=!json.data.tracking_url;
  confirmed = true; cart.clear(); if(retention)retention.checked=false; persist(); renderCart(); form.reset(); form.elements.request_id.value = crypto.randomUUID();
  try { localStorage.setItem('psr.public.request', form.elements.request_id.value); } catch {}
  sending = false; location.hash = 'confirmacion';
 } catch (e) { error.textContent = e instanceof TypeError || e instanceof SyntaxError ? 'No se pudo confirmar el envío. Conservamos tu carrito y tus datos; revisa tu conexión y reintenta la misma solicitud.' : (e.message || 'No se pudo enviar la solicitud. Reintenta sin cambiar la referencia.'); error.hidden = false; error.focus(); }
 finally { sending = false; form.querySelectorAll('input,textarea,button').forEach(control => { control.disabled = false; }); button.disabled = false; button.textContent = 'Enviar mi solicitud →'; form.removeAttribute('aria-busy'); }
});
window.addEventListener('hashchange', navigate);
window.addEventListener('beforeunload', event => { if (sending) { event.preventDefault(); event.returnValue = ''; } });
renderCart(); navigate();
