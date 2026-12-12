@extends('templates.adminlte')
@push('styles')
    @vite(['resources/css/website-admin.css'])
@endpush
@section('main-content')
@php
    $singleton = in_array($section, \App\Services\Website\PublicWebsiteService::SINGLETONS, true);
    $recover = old('section') === $section && (string) old('id', '') === (string) ($editing?->id ?? '');
    $formErrors = $recover ? $errors : new \Illuminate\Support\ViewErrorBag;
    $value = fn ($key, $default = null) => $recover ? old($key, $default) : $default;
    $fieldId = function ($key) use ($section, $fields, $singleton, $editing) {
        if (in_array($key,['action','revision','id','restore_version'],true)) return 'website-actions';
        if (in_array($key,['section','return_section','return_edit'],true)) return 'website-section';
        if ($key==='payload' || (str_starts_with($key,'payload.') && !array_key_exists(substr($key,8),$fields))) return 'website-editor';
        if (in_array($key,['title','body'],true) && $singleton) return 'website-editor';
        if ($key==='media' && !in_array($section,['hero','gallery','events','seo','services','collaborators','directions'],true)) return 'website-editor';
        if ($key==='remove_media') return 'website-editor';
        if ($key==='rights_confirmed' && !($editing?->media_path || in_array($section,['events','testimonials','legal','claims','collaborators','social','community'],true))) return 'website-editor';
        return 'website-'.str_replace(['payload.','_'],['','-'],$key);
    };
    $approved = $editing && app(\App\Services\Website\WebsiteContentService::class)->isApproved($editing);
    $protected = in_array($section, ['events','testimonials','legal','claims','collaborators','social','community'], true) || $editing?->media_path;
    $labels = ['draft'=>'Borrador', 'review'=>'En revisión', 'approved'=>'Aprobado', 'published'=>'Publicado','scheduled'=>'Programado', 'archived'=>'Archivado'];
    $groups = ['Contenido'=>['general','hero','services','gallery','events','testimonials','collaborators','directions','community','faqs'], 'Configuración'=>['contact','departments','hours','locations','social','claims','legal','seo']];
@endphp
<div class="website-workspace" x-data="websiteEditor({{ \Illuminate\Support\Js::from(['section'=>$section, 'recover'=>$recover, 'hasErrors'=>$formErrors->any(), 'approved'=>$approved, 'hasRecord'=>(bool)$editing]) }})" @input="changed($event)" @change="changed($event)">
    <header class="wc-header">
        <div><a href="{{ route('settings.index') }}">Configuración</a><h1>Sitio web público</h1><p>Información institucional y medios autorizados del mismo sistema.</p></div>
        <a href="{{ url('/') }}" target="_blank" rel="noopener" class="wc-button">Ver sitio <span class="sr-only">en otra pestaña</span> ↗</a>
    </header>
    <div class="admin-header-actions"><a class="wc-button" href="{{ route('website.platform',['tab'=>'availability']) }}">Disponibilidad y portal</a><a class="wc-button" href="{{ route('website.platform',['tab'=>'analytics']) }}">Estadísticas</a><form method="post" action="{{ route('website.platform.seed') }}">@csrf<button class="wc-button" type="submit">Preparar datos corporativos verificados</button></form></div>
    @if(session('status'))<p role="status" class="wc-success">{{ session('status') }}</p>@endif
    <div class="wc-layout">
        <aside id="website-section" class="wc-sidebar" tabindex="-1">
            <details class="wc-navigation" open data-section-navigation>
                <summary>Secciones <span>{{ $sections[$section] }}</span></summary>
                <nav aria-label="Secciones del sitio">
                    @foreach($groups as $group=>$keys)
                        <h2>{{ $group }}</h2>
                        @foreach($keys as $key)
                            <a href="{{ route('settings.website.index', ['section'=>$key]) }}" @if($key===$section) aria-current="page" @endif data-editor-navigation>
                                {{ $sections[$key] }}
                                @if($key===$section)
                                    @if($formErrors->any())<span class="wc-error-dot" aria-label="Esta sección tiene errores">!</span>@endif
                                    <span x-cloak x-show="dirty" class="wc-dirty-dot" aria-label="Cambios pendientes">●</span>
                                @endif
                            </a>
                        @endforeach
                    @endforeach
                </nav>
            </details>
        </aside>
        <div class="wc-content">
            @if($formErrors->any())
                <section class="wc-error-summary" role="alert" tabindex="-1" data-error-summary>
                    <h2>Revisa {{ $sections[$section] }}</h2>
                    <p>No se publicaron cambios. Corrige los campos señalados:</p>
                    <ul>@foreach($formErrors->messages() as $field=>$messages)@foreach($messages as $message)<li><a href="#{{ $fieldId($field) }}" data-error-link>{{ $message }}</a></li>@endforeach @endforeach</ul>
                </section>
            @endif
            @unless($singleton)
                <details class="wc-records" @if(!$editing) open @endif>
                    <summary>Registros de {{ $sections[$section] }} <span>{{ $records->total() }}</span></summary>
                    <div class="wc-record-header"><a class="wc-button" href="{{ route('settings.website.index', ['section'=>$section]) }}" data-editor-navigation>Nuevo registro</a></div>
                    @if($records->isEmpty())<p class="wc-empty">Todavía no hay registros. Puedes guardar un borrador incompleto.</p>@else
                        <div class="wc-table-scroll" tabindex="0" role="region" aria-label="Registros de {{ $sections[$section] }}"><table data-mobile-cards="off"><thead><tr><th scope="col">Título</th><th scope="col">Edición</th><th scope="col">Sitio público</th><th scope="col"><span class="sr-only">Acciones</span></th></tr></thead><tbody>@foreach($records as $record)<tr><td>{{ $record->title ?: 'Sin título' }}</td><td>{{ $labels[$record->status] ?? $record->status }}</td><td>{{ $record->published_version_id ? 'Publicado' : 'Sin publicar' }}</td><td><a href="{{ route('settings.website.index', ['section'=>$section,'edit'=>$record->id]) }}" data-editor-navigation>Editar<span class="sr-only"> {{ $record->title }}</span></a></td></tr>@endforeach</tbody></table></div>
                        {{ $records->links() }}
                    @endif
                </details>
            @endunless
            <section class="wc-panel">
                <header class="wc-section-header"><div><h2>{{ $sections[$section] }}</h2><p>Revisión {{ $editing?->revision ?? 0 }} · {{ $labels[$editing?->status ?? 'draft'] }}</p></div><span x-cloak x-show="dirty" role="status" class="wc-pending">Cambios sin guardar</span></header>
                @if($editing?->published_version_id)<p class="wc-public-state">En el sitio: revisión {{ $editing->publishedVersion->number }}. Guardar un borrador no cambia esta publicación.</p>@else<p class="wc-public-state">Sin publicar. Guardar y revisar no hace público el contenido.</p>@endif
                <form id="website-editor" tabindex="-1" aria-label="Formulario de {{ $sections[$section] }}" method="post" enctype="multipart/form-data" action="{{ route('settings.website.store') }}" @submit="prepareSubmission($event)" novalidate>
                    @csrf
                    <input type="hidden" name="section" value="{{ $section }}"><input type="hidden" name="revision" value="{{ $value('revision', $editing?->revision ?? 0) }}">
                    <input type="hidden" name="return_section" x-ref="returnSection"><input type="hidden" name="return_edit" x-ref="returnEdit">
                    @if($editing)<input type="hidden" name="id" value="{{ $editing->id }}">@endif
                    @unless($singleton)
                        @include('panel.website.partials.field', ['name'=>'title','label'=>$section==='faqs'?'Pregunta':'Título público','current'=>$value('title',$editing?->title),'type'=>'text','max'=>255])
                        @unless($section==='social')@include('panel.website.partials.field', ['name'=>'body','label'=>$section==='faqs'?'Respuesta':'Contenido público','current'=>$value('body',$editing?->body),'type'=>'textarea','max'=>15000])@endunless
                    @endunless
                    @foreach($fields as $key=>$label)
                        @include('panel.website.partials.field', ['name'=>'payload.'.$key,'label'=>$label,'current'=>$value('payload.'.$key,$editing?->payload[$key] ?? ''),'type'=>in_array($key,['about_body','history','mission','vision','values','contact_hours','contact_address','hero_subtitle','seo_description'])?'textarea':(in_array($key,['publish_at','publish_until'])?'datetime-local':(in_array($key,['date','start_date','end_date'])?'date':($key==='contact_email'?'email':($key==='url'?'url':'text')))),'max'=>in_array($key,['about_body','history','contact_hours'])?6000:($key==='seo_title'?100:($key==='seo_description'?300:1000))])
                    @endforeach
                    @if($section==='legal')<p class="wc-help">Identificadores: <code>privacy_policy</code> para privacidad; <code>terms_of_service</code> para términos. El documento requiere revisión y evidencia propias.</p>@endif
                    @if($section==='events')<p class="wc-help">Escribe una reseña autorizada para el público. La agenda, nombres de clientes, domicilios y logística privados no se importan.</p>@endif
                    @if(in_array($section,['hero','gallery','events','seo','services','collaborators','directions']))
                        <div class="wc-field"><label for="website-media">{{ $section==='seo'?'Imagen para compartir':'Fotografía o video' }}</label><input id="website-media" type="file" name="media" accept="image/jpeg,image/png,image/webp,image/avif{{ $section!=='seo'?',video/mp4,video/webm':'' }}" aria-describedby="website-media-help{{ $formErrors->has('media')?' website-media-error':'' }}" @if($formErrors->has('media')) aria-invalid="true" @endif><p id="website-media-help" class="wc-help">Hasta 20 MB y 24 megapíxeles. Las imágenes se optimizan a WebP. Los archivos nuevos requieren confirmar sus derechos.</p>@foreach($formErrors->get('media') as $message)<p id="website-media-error" class="wc-field-error">{{ $message }}</p>@endforeach
                        @if($editing?->media_path)
                            @if(str_starts_with($editing->media_mime,'image/'))<img src="{{ route('settings.website.media',$editing) }}" alt="{{ $editing->payload['alt'] ?? 'Medio guardado del borrador' }}" class="wc-media-preview">@else<video src="{{ route('settings.website.media',$editing) }}" class="wc-media-preview" controls preload="none" aria-label="Video guardado del borrador"></video>@endif
                            <label class="wc-check"><input type="checkbox" name="remove_media" value="1" @checked($value('remove_media'))>Retirar el medio del borrador</label>
                        @endif</div>
                    @endif
                    <details class="wc-evidence" @if($protected || $formErrors->has('publication_evidence') || $formErrors->has('rights_confirmed')) open @endif>
                        <summary>Fuentes y derechos <span x-show="needsRights" x-cloak> · Requieren confirmación</span></summary>
                        <p class="wc-help">La identidad y las fechas del editor y aprobador se registran automáticamente. Solo agrega referencias que respalden el contenido, consentimiento o derechos; no escribas de nuevo quién autoriza ni cuándo.</p>
                        @include('panel.website.partials.field', ['name'=>'publication_evidence','label'=>'Fuente, consentimiento y derechos','current'=>$value('publication_evidence',$editing?->publication_evidence),'type'=>'textarea','max'=>2000])
                        <label class="wc-check" for="website-rights-confirmed" x-show="needsRights && (!approved || dirty)" x-cloak><input id="website-rights-confirmed" name="rights_confirmed" type="checkbox" value="1" aria-describedby="website-rights-help{{ $formErrors->has('rights_confirmed')?' website-rights-confirmed-error':'' }}" @if($formErrors->has('rights_confirmed')) aria-invalid="true" @endif>{{ $section==='claims' ? 'Verifiqué la vigencia y documentación del permiso, certificado o reconocimiento para aprobar esta revisión.' : 'Confirmo el consentimiento y los derechos para aprobar esta revisión.' }}</label>
                        <p id="website-rights-help" class="wc-help" x-show="needsRights && (!approved || dirty)" x-cloak>Es obligatorio para medios, eventos, testimonios y documentos legales. Una revisión anterior no autoriza contenido nuevo.</p>
                        <p class="wc-help" x-show="needsRights && approved && !dirty" x-cloak>Los derechos ya se confirmaron para esta revisión aprobada. Si editas el contenido, se solicitarán nuevamente.</p>
                        @foreach($formErrors->get('rights_confirmed') as $message)<p id="website-rights-confirmed-error" class="wc-field-error">{{ $message }}</p>@endforeach
                    </details>
                    <input type="hidden" name="action" value="draft" x-ref="navigationAction" disabled>
                </form>
                @if($editing)
                    <details class="wc-metadata"><summary>Datos de la revisión</summary><dl><dt>Modificado por</dt><dd>{{ $editing->editor?->name ?? 'Registro anterior' }} · {{ $editing->updated_at }}</dd><dt>Aprobación</dt><dd>{{ $approved ? ($editing->approver?->name.' · '.$editing->approved_at) : 'Pendiente para esta revisión' }}</dd><dt>Publicación vigente</dt><dd>{{ $editing->published_at ?? 'Sin publicar' }}</dd></dl></details>
                @endif
            </section>
            @if($history)
                <section class="wc-panel" id="website-history"><h2>Historial de revisiones</h2><p class="wc-help">Recuperar crea un borrador y exige una nueva aprobación. La publicación actual se conserva.</p>
                    @foreach($history as $version)
                        <details class="wc-version"><summary>Revisión {{ $version->number }} · {{ ['draft'=>'Borrador','preview'=>'Vista previa','review'=>'En revisión','approve'=>'Aprobación','publish'=>'Publicación','unpublish'=>'Retiro','restore'=>'Recuperación','legacy_import'=>'Registro anterior al versionado'][$version->action] }} · {{ $version->actor?->name ?? 'Autor histórico no disponible' }} · {{ $version->action==='legacy_import' ? ($version->snapshot['updated_at'] ?? $version->created_at) : $version->created_at }}</summary>
                            <p><a class="wc-button" href="{{ route('settings.website.preview',['content'=>$editing->id,'version'=>$version->id]) }}">Consultar revisión completa</a></p><p>{{ $version->snapshot['title'] ?? $sections[$section] }}</p><p class="wc-help">{{ \Illuminate\Support\Str::limit((string)($version->snapshot['body']??''),300) }}</p>
                            <form method="post" action="{{ route('settings.website.store') }}" @submit="if (dirty && !confirm('Se reemplazará el borrador sin guardar. ¿Recuperar esta revisión?')) { $event.preventDefault(); } else { submitting = true; }">
                                @csrf<input type="hidden" name="section" value="{{ $section }}"><input type="hidden" name="id" value="{{ $editing->id }}"><input type="hidden" name="revision" value="{{ $editing->revision }}"><input type="hidden" name="action" value="restore"><input type="hidden" name="restore_version" value="{{ $version->id }}"><button class="wc-button">Recuperar como borrador</button>
                            </form>
                        </details>
                    @endforeach
                    {{ $history->links() }}
                    @if($legacyHistory->isNotEmpty())<details class="wc-version"><summary>Registro de auditoría</summary>@foreach($legacyHistory as $change)<details class="wc-version"><summary>{{ $change->created_at }} · {{ $change->action }} · Usuario #{{ $change->actor_id }}</summary><pre class="wc-audit-values">{{ json_encode(['antes'=>json_decode($change->old_values ?? '[]',true),'después'=>json_decode($change->new_values ?? '[]',true)],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}</pre></details>@endforeach {{ $legacyHistory->links() }}</details>@endif
                </section>
            @endif
        </div>
    </div>
    <div id="website-actions" class="wc-actions" tabindex="-1" x-ref="actions">
        <div class="wc-action-context"><span x-text="submitting ? 'Procesando…' : (dirty ? 'Cambios sin guardar' : '{{ $approved?'Revisión aprobada: puedes publicar':'Aprueba esta revisión antes de publicar' }}')" role="status"></span><a href="#website-history" @if(!$history) hidden @endif>Historial</a></div>
        <div class="wc-action-buttons">
            <button type="submit" form="website-editor" name="action" value="draft" class="wc-button" :disabled="submitting">Guardar borrador</button>
            <button type="submit" form="website-editor" name="action" value="preview" class="wc-button" :disabled="submitting" aria-label="Guardar si hay cambios y abrir vista previa"><span x-text="dirty || !hasRecord ? 'Guardar y ver' : 'Vista previa'">Vista previa</span></button>
            <button type="submit" form="website-editor" name="action" value="approve" class="wc-button" x-show="!approved || dirty" x-cloak :disabled="submitting || (approved && !dirty)">Aprobar revisión</button>
            <button type="submit" form="website-editor" name="action" value="publish" class="wc-button wc-button-primary" x-show="approved && !dirty" x-cloak :disabled="submitting || dirty || {{ $approved?'false':'true' }}" title="Primero aprueba la revisión guardada">Publicar cambios</button>
            <details class="wc-more"><summary class="wc-button">Más acciones</summary><div><button type="submit" form="website-editor" name="action" value="review" :disabled="submitting">Enviar a revisión</button>@if($editing?->published_version_id)<button type="submit" form="website-editor" name="action" value="unpublish" @click="if (!confirm((dirty ? 'Los cambios sin guardar no se conservarán. ' : '') + '¿Retirar este contenido del sitio? Se conserva el borrador guardado y el historial.')) $event.preventDefault()" :disabled="submitting">Despublicar</button>@endif</div></details>
        </div>
        @foreach(['action','revision','id','restore_version','return_section','return_edit'] as $key)@foreach($formErrors->get($key) as $message)<p class="wc-field-error">{{ $message }}</p>@endforeach @endforeach
    </div>
    <dialog class="wc-leave-dialog" x-ref="leaveDialog" @cancel="leaving = null">
        <h2>Conserva tus cambios</h2><p>Guarda un borrador antes de ir a otra sección. Los archivos seleccionados también se guardarán.</p><div class="wc-dialog-actions"><button class="wc-button wc-button-primary" @click="saveAndLeave()">Guardar borrador y continuar</button><button class="wc-button" @click="$refs.leaveDialog.close(); leaving=null">Seguir editando</button><button class="wc-button" @click="discardAndLeave()">Descartar cambios y salir</button></div>
    </dialog>
</div>
@endsection
