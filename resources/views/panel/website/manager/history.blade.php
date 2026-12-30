            @if($history)
                <details class="wm-panel" id="website-history"><summary>Historial de revisiones y auditoría</summary><p class="wc-help">Recuperar crea un borrador y exige una nueva aprobación. La publicación actual se conserva.</p>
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
                </details>
            @endif
