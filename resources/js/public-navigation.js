// One navigation tree on every public page; usable without JavaScript as well.
const header=document.querySelector('[data-public-header]');
if(header){
 const toggle=header.querySelector('[data-public-nav-toggle]'),nav=header.querySelector('[data-public-nav]');
 const mobile=window.matchMedia('(max-width: 1130px)');
 const account=header.querySelector('[data-public-account]');
 let expanded=false;
 const resize=new ResizeObserver(()=>document.documentElement.style.setProperty('--public-header-height',header.getBoundingClientRect().height+'px'));resize.observe(header);
 function render(){
  toggle.hidden=!mobile.matches;
  nav.hidden=mobile.matches&&!expanded;
  toggle.setAttribute('aria-expanded',String(mobile.matches&&expanded));
 }
 function close(restore=false){if(account)account.open=false;expanded=false;render();if(restore&&mobile.matches)toggle.focus();}
 header.dataset.enhanced='true';render();
 toggle.addEventListener('click',()=>{expanded=!expanded;render();});
 header.addEventListener('click',event=>{if(event.target.closest('a')&&mobile.matches)close();});
 document.addEventListener('keydown',event=>{if(event.key==='Escape'&&account?.open){event.preventDefault();account.open=false;account.querySelector('summary').focus();return;}if(event.key==='Escape'&&mobile.matches&&expanded){event.preventDefault();close(true);}});
 document.addEventListener('pointerdown',event=>{if(account?.open&&!account.contains(event.target))account.open=false;if(mobile.matches&&expanded&&!header.contains(event.target))close();});
 mobile.addEventListener('change',()=>{const focused=nav.contains(document.activeElement);expanded=false;render();if(mobile.matches&&focused)toggle.focus();else if(!mobile.matches&&document.activeElement===toggle)nav.querySelector('a')?.focus();});
}

// Route state belongs to the server. Only the Home observes document sections.
const home = document.querySelector('[data-home-page]');
if (home && header) {
 const links = [...header.querySelectorAll('[data-home-section]')];
 const sections = [...home.querySelectorAll(':scope > section[id], :scope > nav[id]')];
 let frame = 0, destination = null, releaseTimer;
 const reduced = matchMedia('(prefers-reduced-motion: reduce)');
 function active(id) { links.forEach(link => { if(link.dataset.homeSection===id)link.setAttribute('aria-current','location');else link.removeAttribute('aria-current'); }); }
 function update() {
  frame=0;if(destination)return;
  const line=header.getBoundingClientRect().bottom+Math.min(100,innerHeight*.16);
  const current=sections.find(section=>{const box=section.getBoundingClientRect();return box.top<=line&&box.bottom>line;});
  active(current?.id||'');
 }
 const schedule=()=>{if(!frame)frame=requestAnimationFrame(update);};
 function release(){destination=null;clearTimeout(releaseTimer);schedule();}
 function go(hash, push=true) {
  const target=document.getElementById(hash.slice(1));if(!target)return false;
  destination=target.id;active(destination);clearTimeout(releaseTimer);
  if(push)history.pushState(null,'',hash);
  target.scrollIntoView({behavior:reduced.matches?'instant':'smooth',block:'start'});
  const heading=target.querySelector('h1,h2');if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});}
  releaseTimer=setTimeout(release,reduced.matches?50:1200);return true;
 }
 document.addEventListener('click',event=>{
  const link=event.target.closest('a[href]');if(!link||event.defaultPrevented||event.button!==0||event.metaKey||event.ctrlKey||event.shiftKey||event.altKey)return;
  const url=new URL(link.href,location.href);if(url.origin!==location.origin||url.pathname!=='/'||!url.hash)return;
  if(document.getElementById(url.hash.slice(1))){event.preventDefault();go(url.hash);}
 });
 const observer=new IntersectionObserver(schedule,{threshold:[0,.2,.5,1]});sections.forEach(section=>observer.observe(section));
 addEventListener('scroll',schedule,{passive:true});addEventListener('resize',schedule);addEventListener('scrollend',release);
 for(const event of ['wheel','touchstart'])addEventListener(event,release,{passive:true});
 addEventListener('keydown',event=>{if(['PageDown','PageUp','Home','End','ArrowDown','ArrowUp'].includes(event.key))release();});
 addEventListener('popstate',()=>{if(location.hash)go(location.hash,false);else{release();scrollTo({top:0,behavior:'instant'});}});
 addEventListener('load',()=>{if(location.hash)go(location.hash,false);else schedule();});schedule();
}
