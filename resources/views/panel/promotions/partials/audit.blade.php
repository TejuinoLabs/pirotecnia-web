<section class="admin-section"><h2>Auditoría</h2><form method="get" class="promo-toolbar"><input type="hidden" name="view" value="auditoria"><label class="promo-field"><span>Promoción</span><select name="edit" class="admin-input">@foreach($promotions as $p)<option value="{{ $p->id }}" @selected(($selected->id ?? null)===$p->id)>{{ $p->name }}</option>@endforeach</select></label><button class="pc-button">Consultar versiones</button></form>        @if ($versions->count())
            <details class="admin-section">
                <summary>Auditoría de configuración</summary>
                @foreach ($versions as $version)
                    <p>Versión {{ $version->version }} · {{ $version->created_at }} · Usuario {{ $version->actor_id }}
                    </p>
                @endforeach
            </details>
        @endif
@if(!$versions->count())<p class="promo-empty">Selecciona una promoción para consultar sus versiones guardadas.</p>@endif</section>