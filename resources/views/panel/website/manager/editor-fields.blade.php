@php
$blocks=match($section){
'hero'=>['Tu mensaje'=>['payload.hero_title','payload.hero_subtitle']],
'general'=>['Presentación de la empresa'=>['payload.about_title','payload.about_body'],'Historia'=>['payload.history'],'Misión y visión'=>['payload.mission','payload.vision'],'Trayectoria y cobertura'=>['payload.founded','payload.coverage'],'Fotografía institucional'=>['payload.alt']],
'services'=>['Servicio'=>['title','body','payload.proposal_kind']],
'faqs'=>['Pregunta y respuesta'=>['title','body']],
'contact'=>['Canales públicos de contacto'=>['payload.contact_phone','payload.contact_email','payload.contact_address','payload.contact_hours']],
'departments'=>['Departamento'=>['title','payload.phone']],
'locations'=>['Establecimiento'=>['title','payload.address','payload.kind','payload.parking'],'Temporada opcional'=>['payload.start_date','payload.end_date']],
'directions'=>['Cómo llegar'=>['title','body','payload.location_name']],
'social'=>['Red social'=>['title','payload.url']],
'collaborators'=>['Colaborador'=>['title','body','payload.url']],
'claims'=>['Información pública verificada'=>['title','body']],
'legal'=>['Documento legal público'=>['title','payload.slug','body','payload.url']],
'seo'=>['Presentación en buscadores'=>['payload.seo_title','payload.seo_description']],
'hours'=>['Nombre del horario'=>['title']],
'gallery'=>['Fotografía o video'=>['title','body','payload.category']],
'events'=>['Reseña pública'=>['title','body','payload.category','payload.date']],
'testimonials'=>['Testimonio autorizado'=>['payload.author','title','body']],
'community'=>['Comunidad San Rafael'=>['title','body']],default=>[]};
$names=['title'=>match($section){'faqs'=>'Pregunta','services'=>'Nombre del servicio','social'=>'Plataforma','collaborators'=>'Nombre de la organización','hours'=>'Nombre para identificar este horario','testimonials'=>'Título del testimonio',default=>'Nombre o título público'},'body'=>match($section){'faqs'=>'Respuesta','services'=>'Descripción del servicio','directions'=>'Indicaciones para llegar','testimonials'=>'Testimonio','collaborators'=>'Descripción de la colaboración',default=>'Descripción pública'}];
$multiline=['body','payload.about_body','payload.history','payload.mission','payload.vision','payload.hero_subtitle','payload.contact_address','payload.contact_hours','payload.seo_description'];
@endphp
@foreach($blocks as $heading=>$keys)<section class="wm-panel"><h3>{{ $heading }}</h3><div class="wm-fields {{ count($keys)>1?'wm-fields--columns':'' }}">@foreach($keys as $name)@php
$key=str_replace('payload.','',$name);
$current=$value($name,str_starts_with($name,'payload.')?($editing?->payload[$key]??''):$editing?->$name);
$fieldType=in_array($name,$multiline)?'textarea':match($key){'date','start_date','end_date'=>'date','contact_email'=>'email','url'=>'url',default=>'text'};
$fieldMax=match($key){'about_body','history','contact_hours'=>6000,'body'=>15000,'title'=>255,'seo_title'=>100,'seo_description'=>300,default=>1000};
@endphp
@if(in_array($key,['proposal_kind','kind','parking']))<div class="wc-field"><label for="{{ $fieldId($name) }}">{{ $fields[$key] }}</label><select id="{{ $fieldId($name) }}" name="payload[{{ $key }}]"><option value="">Selecciona</option>@foreach(match($key){'proposal_kind'=>['personalizada'=>'Personalizada','predeterminada'=>'Predeterminada','ambas'=>'Ambas'],'kind'=>['matriz'=>'Matriz','temporal'=>'Temporal'],default=>['si'=>'Sí','no'=>'No']} as $option=>$label)<option value="{{ $option }}" @selected($current===$option)>{{ $label }}</option>@endforeach</select>@error($name)<p class="wc-field-error">{{ $message }}</p>@enderror</div>
@else
@include('panel.website.partials.field',['name'=>$name,'label'=>$names[$name]??$fields[$key],'current'=>$current,'type'=>$fieldType,'max'=>$fieldMax])
@endif
@endforeach</div>
@if(in_array($section,['claims','legal','testimonials']))<p class="wm-help">Solo información autorizada para el público. Las fuentes y el consentimiento se verifican antes de aprobar.</p>@endif
@if($section==='locations'&&filled($editing?->payload['address']??null))<a href="https://www.google.com/maps/search/?api=1&amp;query={{ rawurlencode($editing->payload['address']) }}" target="_blank" rel="noopener noreferrer">Consultar esta dirección en mapas ↗</a>@endif
@if($section==='legal')<p class="wm-help">Identificadores existentes: <code>privacy_policy</code> y <code>terms_of_service</code>. Los documentos requieren su propia revisión.</p>@endif
</section>@endforeach
@if($section==='general')<section class="wm-panel"><h3>Valores</h3><p>Agrega y ordena los valores de la empresa.</p><textarea name="payload[values]" id="website-values" x-ref="valuesSource" rows="5" maxlength="1000">{{ $value('payload.values',$editing?->payload['values']??'') }}</textarea><div class="wm-values" x-cloak><template x-for="(item,index) in values" :key="item.id"><div><label class="sr-only" :for="'wm-value-'+item.id">Valor</label><input :id="'wm-value-'+item.id" x-model="item.text" maxlength="100" @input="syncValues()"><button type="button" class="wm-icon-button" @click="moveValue(index,-1)" :disabled="index===0" aria-label="Subir valor">↑</button><button type="button" class="wm-icon-button" @click="moveValue(index,1)" :disabled="index===values.length-1" aria-label="Bajar valor">↓</button><button type="button" class="wm-icon-button" @click="values.splice(index,1); syncValues()" aria-label="Retirar valor">×</button></div></template><button type="button" class="wc-button" @click="values.push({id:crypto.randomUUID(),text:''}); dirty=true">Agregar valor</button></div></section>@endif
@if($section==='hours')@include('panel.website.manager.hours-editor')@endif
@if(!empty($suggestions['payload'])&&in_array($section,['general','contact'],true))<details class="wm-panel"><summary>Reutilizar información corporativa verificada</summary><p class="wm-help">Origen: información proporcionada por el propietario, disponible en la configuración corporativa. Revisa cada valor antes de incorporarlo al borrador.</p>@foreach($suggestions['payload'] as $key=>$text)@if($key!=='values')<article class="wm-source"><strong>{{ $fields[$key]??$key }}</strong><p>{{ \Illuminate\Support\Str::limit($text,250) }}</p><button type="button" class="wm-text-button" @click="useSuggestion(@js('payload['.$key.']'),@js($text))">Usar en este borrador</button></article>@endif @endforeach</details>@endif
