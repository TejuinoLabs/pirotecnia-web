// One navigation tree on every public page; usable without JavaScript as well.
const header=document.querySelector('[data-public-header]');
if(header){
 const toggle=header.querySelector('[data-public-nav-toggle]'),nav=header.querySelector('[data-public-nav]');
 const mobile=window.matchMedia('(max-width: 1130px)');
 let expanded=false;
 function render(){
  toggle.hidden=!mobile.matches;
  nav.hidden=mobile.matches&&!expanded;
  toggle.setAttribute('aria-expanded',String(mobile.matches&&expanded));
 }
 function close(restore=false){expanded=false;render();if(restore&&mobile.matches)toggle.focus();}
 header.dataset.enhanced='true';render();
 toggle.addEventListener('click',()=>{expanded=!expanded;render();});
 header.addEventListener('click',event=>{if(event.target.closest('a')&&mobile.matches)close();});
 document.addEventListener('keydown',event=>{if(event.key==='Escape'&&mobile.matches&&expanded){event.preventDefault();close(true);}});
 document.addEventListener('pointerdown',event=>{if(mobile.matches&&expanded&&!header.contains(event.target))close();});
 mobile.addEventListener('change',()=>{const focused=nav.contains(document.activeElement);expanded=false;render();if(mobile.matches&&focused)toggle.focus();else if(!mobile.matches&&document.activeElement===toggle)nav.querySelector('a')?.focus();});
}
