const node=document.querySelector('[data-public-analytics]');
if(node){
 let enabled=false;
 const id=node.dataset.measurement;
 const safe={page_location:node.dataset.location,page_referrer:'',page_title:node.dataset.pageTitle};
 const start=()=>{if(enabled||!/^G-[A-Z0-9]{6,20}$/.test(id))return;enabled=true;window['ga-disable-'+id]=false;window.dataLayer=window.dataLayer||[];window.gtag=function(){window.dataLayer.push(arguments);};
 window.gtag('consent','default',{analytics_storage:'granted',ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied'});
 window.gtag('js',new Date());window.gtag('config',id,{send_page_view:false,allow_google_signals:false,allow_ad_personalization_signals:false,...safe});window.gtag('event','page_view',safe);
 const script=document.createElement('script');script.async=true;script.src='https://www.googletagmanager.com/gtag/js?id='+encodeURIComponent(id);document.head.append(script);
 document.addEventListener('psr:organizer-analytics',event=>{const allowed=['organizer_started','event_type_selected','experience_mode_selected','package_viewed','video_played','stage_completed','request_submitted','request_error'];const stages=['celebration','experience','preferences','contact','review'];if(enabled&&allowed.includes(event.detail?.name)){const data={...safe};if(stages.includes(event.detail.stage))data.stage=event.detail.stage;window.gtag('event',event.detail.name,data);}});
 document.addEventListener('psr:professional-request-received',()=>{if(enabled)window.gtag('event','event_request_submitted',safe);});
 document.addEventListener('click',event=>{const link=event.target.closest('a');if(!link||!enabled)return;const url=new URL(link.href,location.origin);let name;if(url.hostname==='wa.me')name='contact_whatsapp';else if(url.origin===location.origin&&url.pathname==='/eventos/solicitar')name='request_start';else if(url.origin===location.origin&&url.pathname==='/catalogo')name='catalog_open';if(name)window.gtag('event',name,safe);});
 };
 if(node.dataset.consent==='accepted')start();
 node.querySelectorAll('[data-analytics-choice]').forEach(button=>button.addEventListener('click',async()=>{button.disabled=true;try{const response=await fetch('/preferencias-analitica',{method:'POST',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify({choice:button.dataset.analyticsChoice})});if(!response.ok)throw Error();if(button.dataset.analyticsChoice==='accepted'){start();node.querySelector('aside')?.remove();}else{enabled=false;window['ga-disable-'+id]=true;window.gtag?.('consent','update',{analytics_storage:'denied'});node.querySelector('aside')?.remove();}button.textContent='Preferencia guardada';}catch{button.textContent='No se guardó. Reintentar';button.disabled=false;}}));
}
