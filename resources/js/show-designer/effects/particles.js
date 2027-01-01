// Stateless decorative geometry. Values are Canvas units, never physical trajectories.
export function seeded(seed,index=0,channel=0){let n=(Number(seed)^Math.imul(index+1,0x45d9f3b)^Math.imul(channel+3,0x27d4eb2d))>>>0;n=Math.imul(n^(n>>>16),0x45d9f3b);n=Math.imul(n^(n>>>16),0x45d9f3b);return ((n^(n>>>16))>>>0)/4294967296;}
const clamp=(n,a=0,b=1)=>Math.max(a,Math.min(b,n));
const palette=['#ffd36b','#ff4ab4','#59dfff','#a6ff80','#b79bff','#ffffff'];
function color(config,index){if(config.multicolor)return palette[Math.floor(seeded(config.seed,index,8)*palette.length)];const a=config.primary_color,b=config.secondary_color;return seeded(config.seed,index,9)<config.color_variation?b:a;}
function point(c,i,t){
 const r=seeded(c.seed,i),q=seeded(c.seed,i,1),s=seeded(c.seed,i,2),count=c.particle_count;
 let p=t,angle=(c.distribution==='uniform'?i/count:c.distribution==='spiral'?i*.381966:r)*Math.PI*2,x=.5,y=.36,alpha=1;
 const shape=c.shape,burst=!['rain','waterfall','fountain','sparkler','fan','comet'].includes(shape);
 if(burst){
  if(p<.16){if(i>10)return null;return {x:.5+(q-.5)*.007,y:.96-p/.16*.6+(i/10)*.02,alpha:1-i/12};}
  p=clamp((p-.16)/.84);const eased=c.transition==='linear'?p:c.transition==='soft'?Math.sin(p*Math.PI/2):1-Math.pow(1-p,2.2);
  let radius=.36*c.expansion*eased*(.65+q*.35);
  if(shape==='ring'||shape==='double-ring'){angle=i/count*Math.PI*2;radius=.35*c.expansion*eased*(shape==='double-ring'&&i%2?.65:1);}
  if(shape==='palm'){angle=Math.floor(i/7)/Math.max(1,Math.ceil(count/7))*Math.PI*2;radius*=.7+q*.3;}
  if(shape==='multiple'){const group=i%5,offset=seeded(c.seed,group,18)*.27;p=clamp((t-.16-offset)/(.84-offset));if(t<.16+offset)return null;x=.22+seeded(c.seed,group,20)*.56;y=.2+seeded(c.seed,group,21)*.35;radius=.19*c.expansion*(1-Math.pow(1-p,2));}
  if(shape==='chrysanthemum')angle+=Math.sin(p*2+i)*c.curvature*.12;
  x+=Math.cos(angle)*radius;y+=Math.sin(angle)*radius*.8;
  if(shape==='willow'||shape==='palm')y+=c.curvature*p*p*.27;
  if(shape==='cracker') {x+=Math.sin(p*70+i)*.018;y+=Math.cos(p*55+i)*.018;}
  if(shape==='strobe')alpha=Math.floor(p*24+i*.1)%2?1:.03;
 }else{
  p=(t+i/count*.7)%1;
  if(shape==='rain'||shape==='waterfall'){x=(shape==='waterfall'?.18+r*.64:r)+Math.sin(p*3+i)*c.curvature*.035;y=.1+p*.85;}
  else if(shape==='comet'){const a=(c.direction-90)*Math.PI/180;x=.5+Math.cos(a)*p*.65+(r-.5)*.015;y=.96+Math.sin(a)*p*.8;}
  else {angle=(shape==='fan'?(-155+r*130):(-115+r*50))*Math.PI/180+c.direction*Math.PI/180;const distance=(shape==='sparkler'?.24:.7)*c.expansion*Math.sin(p*Math.PI/2);x=.5+Math.cos(angle)*distance;y=.96+Math.sin(angle)*distance+c.curvature*Math.sin(p*Math.PI)*.1;}
 }
 const visibleIn=clamp(t/Math.max(.001,c.appear)),visibleOut=clamp((1-t)/Math.max(.001,c.disappear));
 alpha*=Math.pow(clamp(1-p),c.fade)*Math.min(visibleIn,visibleOut);
 if(c.flicker>0&&seeded(c.seed,i,Math.floor(t*35)+30)<c.flicker*.45)alpha*=.08;
 return {x:.5+(x-.5)*c.graphic_scale,y:.96+(y-.96)*c.graphic_scale,alpha:alpha*c.opacity};
}
export function particleFrame(config,time,width=512,height=512){
 if(!Number.isFinite(config.particle_count)||config.particle_count<8||config.particle_count>600||config.pixel_size<1||config.duration_ms<200||!Number.isFinite(time))throw Error('Configuración visual fuera de límites.');
 const c=config,total=c.duration_ms+c.interval_ms,scaled=time*c.playback_speed,cycle=Math.floor(scaled/total),elapsed=scaled-cycle*total;
 if(cycle>=c.repetitions||elapsed>=c.duration_ms||scaled<0)return [];
 const phase=elapsed/c.duration_ms,points=[],trails=Math.ceil(c.trail_length*8),pixel=c.pixel_size;
 for(let i=0;i<c.particle_count;i++)for(let j=trails;j>=0;j--){const t=phase-j*.009,pt=t>=0?point(c,i,t):null;if(!pt||pt.alpha<.005)continue;const size=c.particle_size*(1+(seeded(c.seed,i,6)-.5)*c.size_variation)*pixel*(1-j/(trails+1)*.6);points.push({x:Math.round(pt.x*width/pixel)*pixel,y:Math.round(pt.y*height/pixel)*pixel,size:Math.max(pixel,Math.round(size/pixel)*pixel),color:color(c,i),alpha:clamp(pt.alpha*(1-j/(trails+1))*(.5+c.brightness*.5))});}
 return points;
}
export function drawParticles(ctx,config,time,width,height){const alpha=ctx.globalAlpha;for(const p of particleFrame(config,time,width,height)){ctx.globalAlpha=alpha*p.alpha;ctx.fillStyle=p.color;ctx.fillRect(p.x,p.y,p.size,p.size);}ctx.globalAlpha=alpha;}
