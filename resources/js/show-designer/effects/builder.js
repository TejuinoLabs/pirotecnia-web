import catalog from '../../../show-effects/constructor-presets.json';
import '../../../css/effect-builder.css';
import {transport} from '../transport.js';
import {ShowClock,EffectCache} from '../engine.js';
import {WorkspaceFullscreen} from '../workspace.js';
import {clone} from '../state.js';
import {editAudio,synthesize,waveform,encodeWav,SAMPLE_RATE} from './audio-dsp.js';
import {ShowAudio,mixResourceAudio} from './show-audio.js';
import {renderResourceFrame,MAX_RENDER_COST} from './resource-renderer.js';
import {pngArchive} from './zip.js';
const runtimes=new WeakMap(),labels={gif:'GIF',procedural:'Visual procedural',static:'Imagen',audio:'Audio importado',synth:'Audio sintetizado',composition:'Composición audiovisual'};
const baseForm=kind=>({kind,name:'',description:'',category:kind==='composition'?'composiciones':kind==='procedural'?'procedurales':'genericos',product_id:'',active:true,anchor_x:.5,anchor_y:1,default_scale:1});
const edits=duration=>({...catalog.audio_edit_defaults,trim_end_ms:duration});
export const visualDuration=c=>Math.round((c.duration_ms*c.repetitions+c.interval_ms*(c.repetitions-1))/c.playback_speed);
export function validatePreview(kind,config,layers=[]){
 if(kind==='procedural'&&(!Number.isInteger(config.particle_count)||config.particle_count<8||config.particle_count>600||!Number.isFinite(visualDuration(config))||visualDuration(config)>60000||config.duration_ms<200||config.playback_speed<.25||config.playback_speed>2||config.pixel_size<1||config.repetitions<1||config.repetitions>8))throw Error('Revisa partículas (8–600), duración, repeticiones y velocidad.');
 if(kind==='synth'&&(!Number.isFinite(config.duration_ms)||config.duration_ms<100||config.duration_ms>15000||config.pulses<1||config.pulses>80))throw Error('La síntesis admite 0.1–15 segundos y hasta 80 pulsos.');
 if(kind==='composition'&&(!layers.length||layers.length>12||layers.some(l=>!Number.isFinite(l.start_ms)||!Number.isFinite(l.duration_ms)||l.start_ms<0||l.duration_ms<20||l.start_ms+l.duration_ms>60000)))throw Error('Agrega hasta 12 capas con tiempos dentro de 60 segundos.');
}
window.effectBuilder=(user,embedded=false)=>({
 embedded,catalog,labels,form:baseForm('procedural'),config:clone(catalog.visual_defaults),audioEdits:edits(1400),layers:[],resources:[],ctx:{products:[],can_manage_effects:false},tab:'visual',q:'',filterKind:'',filterCategory:'',onlyFavorites:false,page:1,lastPage:1,
 baseId:null,baseVersion:1,savedEffect:null,savedSignature:'',pendingSave:null,fileName:'',previewRevision:0,canManage:false,busy:false,processing:false,message:'',error:false,playing:false,playhead:0,duration:3000,zoom:1,transparent:true,masterVolume:.25,masterMuted:false,fullscreenMode:'normal',favorites:[],productSearch:'',selectedLayer:'',layerResource:'',history:[],libraryOpen:true,inspectorOpen:true,
 exportOptions:{width:256,height:256,fps:12,duration_ms:2000,transparent:true,pixel_scale:1},exportFormat:'gif',exporting:false,exportProgress:0,exportStatus:null,exportsList:[],
 async init(){
  if(innerWidth<1050){this.libraryOpen=false;this.inspectorOpen=false;}this.api=transport(this.$root);const cache=new EffectCache(this.api),audio=new ShowAudio(cache,{onNotice:m=>this.notify(m)}),clock=new ShowClock({duration:3000,onFrame:time=>{this.playhead=time;this.playing=clock.playing;this.draw();audio.sync(this.previewItems(),time,clock.playing,clock.speed);}});
  const r={cache,audio,clock,preview:null,file:null,clientAudio:null,clientImage:null,timer:null,poll:null,selectionGesture:null,saveKey:`psr:effect-builder:${user}`,workspace:new WorkspaceFullscreen(this.$root,{onChange:mode=>{this.fullscreenMode=mode;this.$nextTick(()=>this.draw());},onNotice:m=>this.notify(m)})};runtimes.set(this.$root,r);
  r.resize=new ResizeObserver(()=>this.draw());r.resize.observe(this.$refs.preview);
  if(!embedded)await this.begin(new URLSearchParams(location.search).get('effect')?{id:Number(new URLSearchParams(location.search).get('effect'))}:null);
 },
 runtime(){return runtimes.get(this.$root);},
 notify(message,error=false){this.message=message;this.error=error;},
 async begin(effect=null){
  this.suspend();this.message='';this.error=false;this.ctx=await this.api('/context');this.canManage=!!this.ctx.can_manage_effects;await this.loadResources();
  if(effect?.id){await this.loadEffect(effect.id);return;}
  let draft;try{draft=JSON.parse(localStorage.getItem(this.runtime().saveKey)||'null');}catch{}
  if(draft?.form&&draft?.config&&['gif','procedural','static','audio','synth','composition'].includes(draft.form.kind)){
   Object.assign(this,{form:draft.form,config:draft.config,audioEdits:draft.audioEdits,layers:draft.layers||[],baseId:draft.baseId,baseVersion:draft.baseVersion,pendingSave:draft.pendingSave||null});
   if(this.baseId){this.savedEffect=await this.api('/effects/'+this.baseId);this.savedSignature='';}
   this.notify(this.pendingSave?'Captura recuperada. Se confirmará el mismo envío; vuelve a seleccionar el archivo si lo habías importado.':'Captura local recuperada.');await this.refreshPreview();
  }else this.newVisual('peony');
 },
 suspend(){const r=this.runtime();if(!r)return;r.clock.pause();r.audio.stop();clearTimeout(r.timer);clearTimeout(r.poll);},
 destroy(){const r=this.runtime();if(!r)return;this.suspend();r.clock.destroy();r.audio.destroy();r.cache.destroy();r.resize.disconnect();r.workspace.destroy();r.clientImage?.close?.();runtimes.delete(this.$root);},
 changed(){if(!this.canManage)return;this.persistDraft();clearTimeout(this.runtime().timer);this.runtime().timer=setTimeout(()=>void this.refreshPreview(),140);},
 persistDraft(){try{localStorage.setItem(this.runtime().saveKey,JSON.stringify({form:this.form,config:this.config,audioEdits:this.audioEdits,layers:this.layers,baseId:this.baseId,baseVersion:this.baseVersion,pendingSave:this.pendingSave}));}catch{this.notify('No se pudo conservar la captura local. Guarda antes de cerrar.',true);}},
 resetResource(kind){this.suspend();const r=this.runtime();r.file=null;r.clientAudio=null;r.clientImage?.close?.();r.clientImage=null;r.preview=null;this.previewRevision++;this.duration=0;r.clock.duration=1;r.clock.stop();this.fileName='';this.form=baseForm(kind);this.baseId=null;this.baseVersion=1;this.savedEffect=null;this.savedSignature='';this.pendingSave=null;this.layers=[];this.history=[];this.exportStatus=null;this.exportsList=[];this.selectedLayer='';this.message='';this.error=false;},
 newVisual(preset){if(this.busy)return;this.resetResource('procedural');this.config={...clone(catalog.visual_defaults),...catalog.visual_presets[preset].parameters};this.form.name=catalog.visual_presets[preset].label;this.form.anchor_x=this.config.anchor_x;this.form.anchor_y=this.config.anchor_y;this.tab='visual';this.exportFormat='gif';if(this.canManage)this.persistDraft();void this.refreshPreview();},
 newSound(preset){if(this.busy)return;this.resetResource('synth');this.config={...clone(catalog.sound_defaults),...catalog.sound_presets[preset].parameters};this.audioEdits=edits(this.config.duration_ms);this.form.name=catalog.sound_presets[preset].label;this.form.category={whistle:'chiflador',tone:'silbido',burst:'estallido',cracker:'cracker',crackle:'crepitacion',flash:'destello-sonoro',ambient:'ambiente',combined:'combinado'}[preset];this.tab='sound';this.exportFormat='wav';if(this.canManage)this.persistDraft();void this.refreshPreview();},
 newComposition(){this.resetResource('composition');this.form.name='Composición audiovisual';this.config={};this.tab='compositions';this.persistDraft();this.draw();},
 importKind(kind){this.resetResource(kind);this.form.name='';this.config=kind==='static'?{duration_ms:3000}:{};this.audioEdits=edits(1000);this.tab='library';this.exportFormat=kind==='audio'?'wav':'gif';this.persistDraft();this.draw();},
 async searchProducts(){try{this.ctx=await this.api('/context?'+new URLSearchParams({q:this.productSearch}));}catch(e){this.notify(e.message,true);}},
 async loadResources(page=1){try{const params=new URLSearchParams({q:this.q,kind:this.filterKind,category:this.filterCategory,favorites:this.onlyFavorites?'1':'0',inactive:'1',page});const data=await this.api('/effects?'+params);this.resources=data.data;this.page=data.current_page;this.lastPage=data.last_page;}catch(e){this.notify(e.message,true);}},
 async loadEffect(id){
  this.processing=true;try{const e=await this.api('/effects/'+id);this.resetResource(e.kind||'gif');this.baseId=e.id;this.baseVersion=e.version;this.savedEffect=e;this.exportFormat=['audio','synth'].includes(e.kind)?'wav':'gif';this.form={kind:e.kind||'gif',name:e.name,description:e.description||'',category:e.category,product_id:e.product_id||'',active:e.active,anchor_x:e.anchor_x,anchor_y:e.anchor_y,default_scale:e.default_scale};
   this.config=e.kind==='synth'?clone(e.definition.synthesis):e.kind==='procedural'||e.kind==='static'?clone(e.definition):{};this.audioEdits=e.definition?.edits?clone(e.definition.edits):edits(e.source_duration_ms);this.layers=clone(e.layers||[]);this.savedSignature=JSON.stringify(this.capture());this.history=await this.api('/effects/'+id+'/versions');this.exportOptions.duration_ms=Math.min(5000,e.duration_ms);await this.refreshPreview();this.exportsList=await this.api('/effects/'+id+'/exports');this.exportStatus=this.exportsList[0]||null;if(this.exportStatus&&!['ready','failed'].includes(this.exportStatus.status))void this.pollExport();
   if(e.superseded_by)this.notify('Estás viendo una versión anterior. Puedes duplicarla o abrir una versión más reciente.');
  }catch(e){this.notify(e.message,true);}finally{this.processing=false;}
 },
 async selectFile(event){
  const file=event.target.files?.[0];if(!file)return;const limit=this.form.kind==='audio'?20:5;if(file.size>limit*1024*1024){this.notify(`El archivo supera ${limit} MB.`,true);return;}
  this.suspend();const r=this.runtime();r.file=file;if(this.form.kind==='audio'){r.clientAudio=null;r.preview=null;this.draw();}this.fileName=file.name;if(!this.form.name.trim())this.form.name=file.name.replace(/\.[^.]+$/,'').replaceAll('_',' ');this.processing=true;
  if(this.form.kind==='gif'){this.processing=false;this.notify('Archivo seleccionado. Guarda para procesar sus fotogramas.');this.persistDraft();return;}
  try{
   if(this.form.kind==='audio'){const Offline=globalThis.OfflineAudioContext||globalThis.webkitOfflineAudioContext;if(!Offline)throw Error('Guarda el audio para preparar su previsualización en el servidor.');const context=new Offline(1,1,SAMPLE_RATE),decoded=await context.decodeAudioData(await file.arrayBuffer());if(decoded.duration>60)throw Error('El audio supera 60 segundos.');const samples=new Float32Array(decoded.length);for(let ch=0;ch<decoded.numberOfChannels;ch++){const source=decoded.getChannelData(ch);for(let i=0;i<samples.length;i++)samples[i]+=source[i]/decoded.numberOfChannels;}r.clientAudio={samples,sampleRate:decoded.sampleRate};this.audioEdits=edits(Math.round(decoded.duration*1000));}
   if(this.form.kind==='static'){const image=await createImageBitmap(file);if(image.width>1024||image.height>1024){image.close();throw Error('La imagen supera 1024 × 1024.');}r.preview=null;r.clientImage?.close?.();r.clientImage=image;}
   await this.refreshPreview();
  }catch(e){this.notify(e.message,true);}finally{this.processing=false;this.persistDraft();}
 },
 async refreshPreview(){
  const r=this.runtime();if(!r)return;const generation=(r.buildGeneration||0)+1;r.buildGeneration=generation;this.processing=true;
  try{
   validatePreview(this.form.kind,this.config,this.layers);
   const ids=this.form.kind==='composition'?this.layers.map(l=>l.resource_id):this.baseId?[this.baseId]:[];await r.cache.preload(ids);if(generation!==r.buildGeneration)return;
   const source=this.baseId?r.cache.get(this.baseId):null;
   let effect={id:-1,kind:this.form.kind,name:this.form.name,width:512,height:512,duration_ms:3000,anchor_x:this.form.anchor_x,anchor_y:this.form.anchor_y,definition:clone(this.config),layers:clone(this.layers),images:[],sound:null,bytes:0};
   if(this.form.kind==='procedural')effect.duration_ms=visualDuration(this.config);
   if(this.form.kind==='synth'){const raw=synthesize(this.config);if(this.audioEdits.trim_end_ms>this.config.duration_ms)this.audioEdits.trim_end_ms=this.config.duration_ms;effect.sound=editAudio(raw,this.audioEdits);effect.height=256;effect.definition={synthesis:clone(this.config),edits:clone(this.audioEdits)};effect.duration_ms=Math.round(effect.sound.samples.length/effect.sound.sampleRate*1000);}
   if(this.form.kind==='audio'){const raw=r.clientAudio||(!r.file?source?.rawSound:null);if(!raw)throw Error('Guarda el audio para convertirlo y editarlo en el servidor.');effect.sound=editAudio(raw,this.audioEdits);effect.height=256;effect.definition={edits:clone(this.audioEdits)};effect.duration_ms=Math.round(effect.sound.samples.length/effect.sound.sampleRate*1000);}
   if(this.form.kind==='static'){const image=r.clientImage||source?.images[0];if(!image)throw Error('Selecciona una imagen.');effect.images=[image];effect.width=image.width;effect.height=image.height;effect.duration_ms=this.config.duration_ms;}
   if(this.form.kind==='gif'){if(!source||r.file)throw Error('Guarda el GIF para procesar sus fotogramas y previsualizarlo.');effect={...source,id:-1};}
   if(this.form.kind==='composition'&&this.layers.filter(l=>l.active).reduce((n,l)=>n+(r.cache.get(l.resource_id)?.render_cost??1),0)>MAX_RENDER_COST)throw Error('Reduce las partículas y estelas de las capas antes de previsualizar.');
   if(this.form.kind==='composition')effect.duration_ms=Math.max(...this.layers.map(l=>l.start_ms+l.duration_ms));
   effect.bytes=0;if(effect.sound)effect.peaks=waveform(effect.sound);r.preview=effect;r.cache.entries.set(-1,effect);this.previewRevision++;this.duration=effect.duration_ms;r.clock.duration=effect.duration_ms;if(!r.clock.playing)r.clock.seek(Math.min(this.playhead||effect.duration_ms*.55,effect.duration_ms-1));this.draw();r.audio.refresh(this.previewItems(),this.playhead,r.clock.playing,r.clock.speed);this.processing=false;
  }catch(e){if(generation===r.buildGeneration){this.notify(e.message,true);this.processing=false;}}
 },
 audioImportPending(){this.processing;return this.form.kind==='audio'&&!!this.fileName&&!this.runtime()?.clientAudio;},
 previewReady(){this.previewRevision;return !!this.runtime()?.preview;},
 previewItems(){return this.runtime()?.preview?[{id:'builder-preview',effect_id:-1,start_ms:0,duration_ms:this.duration,visible:true,gain:1,muted:false}]:[];},
 draw(){const r=this.runtime();if(!r||!this.$refs.preview)return;const canvas=this.$refs.preview,box=canvas.getBoundingClientRect(),ratio=Math.min(devicePixelRatio||1,2);canvas.width=Math.max(1,Math.round(box.width*ratio));canvas.height=Math.max(1,Math.round(box.height*ratio));
  if(!r.preview){canvas.getContext('2d',{willReadFrequently:true}).clearRect(0,0,canvas.width,canvas.height);return;}
  renderResourceFrame(canvas,r.preview,r.cache,this.playhead,{transparent:this.transparent,zoom:this.zoom});
  if(r.preview.sound){const ctx=canvas.getContext('2d'),peaks=r.preview.peaks||[];ctx.strokeStyle='#ff58bb';ctx.lineWidth=Math.max(1,ratio);ctx.beginPath();for(let i=0;i<peaks.length;i++){const x=i/peaks.length*canvas.width,h=peaks[i]*canvas.height*.4;ctx.moveTo(x,canvas.height/2-h);ctx.lineTo(x,canvas.height/2+h);}ctx.stroke();ctx.fillStyle='#72e0fa';ctx.fillRect(this.playhead/this.duration*canvas.width,0,ratio*2,canvas.height);}
 },
 async togglePlay(){const r=this.runtime();if(r.clock.playing){r.clock.pause();return;}if(!r.preview||this.processing)return;try{if([...r.cache.entries.values()].some(e=>e.sound))await r.audio.enable();r.clock.play();}catch(e){this.notify(e.message,true);}},
 seek(value){const r=this.runtime();r.audio.stop();r.clock.seek(Number(value));},stop(){this.runtime().clock.stop();},
 async audioControls(){const r=this.runtime();r.audio.volume=Number(this.masterVolume);r.audio.muted=this.masterMuted;if(r.clock.playing&&!this.masterMuted)await r.audio.enable();r.audio.sync(this.previewItems(),this.playhead,r.clock.playing,r.clock.speed);},
 fullscreen(){if(this.embedded){this.$root.closest('dialog')?.classList.toggle('eb-dialog-expanded');this.$nextTick(()=>this.draw());}else void this.runtime().workspace.toggle();},
 capture(){const f=clone(this.form);f.product_id=f.product_id?Number(f.product_id):null;if(f.kind==='procedural'){f.anchor_x=this.config.anchor_x;f.anchor_y=this.config.anchor_y;}return {...f,base_version:this.baseVersion,config:clone(this.config),edits:clone(this.audioEdits),layers:clone(this.layers)};},
 isDirty(){return !this.savedEffect||JSON.stringify(this.capture())!==this.savedSignature||!!this.fileName;},
 async save(){
  if(this.busy||!this.canManage)return;this.busy=true;
  try{const r=this.runtime();if(!this.pendingSave){const body=this.capture();if(this.form.kind==='audio'&&r.file&&!r.clientAudio)delete body.edits;body.request_id=crypto.randomUUID();if(r.preview&&!(this.form.kind==='gif'&&r.file)){const thumbnail=document.createElement('canvas');thumbnail.width=320;thumbnail.height=180;const ctx=thumbnail.getContext('2d');ctx.imageSmoothingEnabled=false;ctx.drawImage(this.$refs.preview,0,0,320,180);body.thumbnail=thumbnail.toDataURL('image/png');}this.pendingSave={body,endpoint:this.baseId?'/effects/'+this.baseId+'/versions':'/effect-builder',hasFile:!!r.file};this.persistDraft();}
   const pending=this.pendingSave;if(pending.hasFile&&!r.file)throw Error('Vuelve a seleccionar el archivo del envío pendiente para confirmar el mismo guardado.');let body=pending.body;
   if(r.file){const form=new FormData();for(const [key,value]of Object.entries(body))if(value!==null)form.set(key,typeof value==='object'?JSON.stringify(value):typeof value==='boolean'?value?'1':'0':String(value));form.set('media',r.file);body=form;}
   const saved=await this.api(pending.endpoint,'POST',body);this.pendingSave=null;r.file=null;r.clientAudio=null;localStorage.removeItem(r.saveKey);await this.loadEffect(saved.id);await this.loadResources();this.notify('Recurso guardado como versión '+saved.version+'. Las versiones anteriores conservan sus referencias.');
   if(this.embedded){window.dispatchEvent(new CustomEvent('effect-builder-saved',{detail:saved}));this.$root.closest('dialog').close();}
  }catch(e){if(e.status&&e.status<500)this.pendingSave=null;this.notify(e.message+' Conservamos la captura.',true);this.persistDraft();}finally{this.busy=false;}
 },
 async duplicateResource(resource){if(!this.canManage||this.busy)return;this.busy=true;try{const copy=await this.api('/effects/'+resource.id+'/duplicate','POST',{request_id:crypto.randomUUID()});this.busy=false;await this.loadEffect(copy.id);await this.loadResources();this.notify('Copia independiente creada.');}catch(e){this.notify(e.message,true);}finally{this.busy=false;}},
 async archiveResource(resource){if(!this.canManage)return;try{await this.api('/effects/'+resource.id+'/active','PUT',{active:!resource.active});await this.loadResources();}catch(e){this.notify(e.message,true);}},
 async favorite(resource){try{await this.api('/effects/'+resource.id+'/favorite','PUT',{favorite:!resource.favorite});resource.favorite=!resource.favorite;if(this.onlyFavorites)await this.loadResources();}catch(e){this.notify(e.message,true);}},
 addLayer(){if(this.layers.length>=12||!this.layerResource)return;const resource=this.resources.find(e=>e.id===Number(this.layerResource));if(!resource)return;const layer={id:crypto.randomUUID(),resource_id:resource.id,start_ms:Math.round(this.playhead),duration_ms:resource.duration_ms,gain:1,muted:false,active:true,loop:false,x:.5,y:1,scale:1,rotation:0,opacity:1};if(layer.start_ms+layer.duration_ms>60000){this.notify('La capa supera 60 segundos.',true);return;}this.layers.push(layer);this.selectedLayer=layer.id;this.changed();},
 removeLayer(id){this.layers=this.layers.filter(l=>l.id!==id);this.selectedLayer='';if(this.layers.length)this.changed();else{this.runtime().preview=null;this.draw();this.persistDraft();}},
 layerIsVisual(layer){this.previewRevision;return !['audio','synth'].includes(this.runtime().cache.get(layer.resource_id)?.kind);},
 layerWave(layer){this.previewRevision;const e=this.runtime().cache.get(layer.resource_id);if(!e?.sound)return '';e.peaks??=waveform(e.sound);return e.peaks.map((v,i)=>`${i},${20-v*18}`).join(' ');},
 layerName(layer){this.previewRevision;return this.resources.find(e=>e.id===layer.resource_id)?.name||this.runtime().cache.get(layer.resource_id)?.name||'Recurso #'+layer.resource_id;},
 layerDown(event,layer){if(!this.canManage)return;this.selectedLayer=layer.id;this.runtime().selectionGesture={x:event.clientX,start:layer.start_ms,id:layer.id};event.currentTarget.setPointerCapture(event.pointerId);event.preventDefault();},
 layerMove(event){const g=this.runtime().selectionGesture;if(!g)return;const layer=this.layers.find(l=>l.id===g.id),width=this.$refs.layerRuler.getBoundingClientRect().width;layer.start_ms=Math.max(0,Math.min(60000-layer.duration_ms,Math.round((g.start+(event.clientX-g.x)/width*this.duration)/10)*10));this.draw();},
 layerUp(){if(!this.runtime().selectionGesture)return;this.runtime().selectionGesture=null;this.changed();},
 async exportResource(){
  if(this.exporting||!this.savedEffect||this.isDirty()){this.notify('Guarda el recurso antes de exportarlo.',true);return;}this.exporting=true;this.exportProgress=0;this.runtime().cancelExport=false;
  try{const r=this.runtime();if(r.pendingExport?.effectId===this.savedEffect.id){this.exportStatus=await this.api('/effects/'+r.pendingExport.effectId+'/exports','POST',r.pendingExport.form);r.pendingExport=null;this.pollExport();return;}const o=clone(this.exportOptions),count=Math.ceil(o.duration_ms*o.fps/1000);if(this.exportFormat!=='wav'&&(count>240||count*o.width*o.height>16000000))throw Error('Reduce duración, FPS o resolución: hasta 240 fotogramas y 16 millones de píxeles.');let blob;
   if(this.exportFormat==='wav'){const audio=mixResourceAudio(r.preview,r.cache,o.duration_ms);blob=new Blob([encodeWav(audio)],{type:'audio/wav'});}
   else{const canvas=document.createElement('canvas');canvas.width=o.width;canvas.height=o.height;const entries=[];for(let i=0;i<count;i++){if(r.cancelExport)throw Error('Exportación cancelada antes de enviarse.');renderResourceFrame(canvas,r.preview,r.cache,(i*1000/o.fps)%r.preview.duration_ms,{transparent:o.transparent,pixelScale:o.pixel_scale});const image=await new Promise(ok=>canvas.toBlob(ok,'image/png'));entries.push({name:`frame-${String(i).padStart(4,'0')}.png`,bytes:new Uint8Array(await image.arrayBuffer())});this.exportProgress=Math.round((i+1)/count*50);await new Promise(requestAnimationFrame);}blob=pngArchive(entries);}
   const form=new FormData();form.set('request_id',crypto.randomUUID());form.set('format',this.exportFormat);form.set('options',JSON.stringify(o));form.set('file',blob,this.exportFormat==='wav'?'effect.wav':'frames.zip');r.pendingExport={effectId:this.savedEffect.id,form};this.exportStatus=await this.api('/effects/'+this.savedEffect.id+'/exports','POST',form);r.pendingExport=null;this.pollExport();this.notify('Exportación recibida. Se procesará en segundo plano.');
  }catch(e){if(e.status&&e.status<500)this.runtime().pendingExport=null;this.notify(e.message,true);}finally{this.exporting=false;}
 },
 async pollExport(){const r=this.runtime();clearTimeout(r.poll);if(!this.exportStatus||['ready','failed'].includes(this.exportStatus.status))return;const id=this.exportStatus.id,effectId=this.savedEffect?.id;try{const status=await this.api('/exports/'+id);if(this.savedEffect?.id!==effectId||this.exportStatus?.id!==id)return;this.exportStatus=status;this.exportsList=[status,...this.exportsList.filter(e=>e.id!==id)].slice(0,10);if(status.status==='failed')this.notify('La exportación no pudo completarse. Reduce sus ajustes y vuelve a intentarlo.',true);if(!['ready','failed'].includes(status.status))r.poll=setTimeout(()=>this.pollExport(),1000);}catch(e){this.notify(e.message,true);}},
 time(ms){return (Number(ms)/1000).toFixed(2)+' s';},typeName(kind){return labels[kind]||kind;},
});
