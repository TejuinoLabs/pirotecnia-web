// Only mounted on an authenticated, no-store preview. Messages never persist or publish content.
if(window.parent!==window){window.addEventListener('message',event=>{
 if(event.source!==window.parent||event.origin!==location.origin||event.data?.type!=='psr-website-local-preview')return;
 const {section,values,media}=event.data;if(!['hero','general'].includes(section)||!values||typeof values!=='object')return;
 const fields=section==='hero'?{hero_title:'.home-hero__message',hero_subtitle:'.web-hero__intro'}:{about_title:'#about-heading',about_body:'[data-wm-about-body]',history:'[data-wm-history]',mission:'[data-wm-mission]',vision:'[data-wm-vision]',coverage:'[data-wm-coverage]',founded:'[data-wm-founded]'};
 for(const [name,selector]of Object.entries(fields)){const node=document.querySelector(selector);if(node&&typeof values[name]==='string')node.textContent=values[name];}
 if(section==='general'){const ul=document.querySelector('[data-wm-values]');if(ul&&typeof values.values==='string')ul.replaceChildren(...values.values.split('\n').filter(Boolean).map(text=>{const li=document.createElement('li');li.textContent=text;return li;}));}
 if(section==='hero'&&media?.url&&typeof media.mime==='string'){
  let url;try{url=new URL(media.url);}catch{return;}
  if(!((url.protocol==='blob:'&&url.origin===location.origin)||(url.origin===location.origin&&url.pathname.startsWith('/settings/website/library/'))))return;
  let figure=document.querySelector('.web-hero__media');if(!figure){figure=document.createElement('figure');figure.className='web-hero__media';document.querySelector('.web-hero__visual')?.remove();document.querySelector('.web-hero__grid')?.append(figure);}
  const node=document.createElement(media.mime.startsWith('video/')?'video':'img');node.src=url.href;if(node.tagName==='VIDEO'){node.controls=true;node.preload='none';}else{node.alt=values.alt||'Vista previa local';node.width=1200;node.height=800;}figure.replaceChildren(node);
 }
});}
