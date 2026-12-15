<noscript>
    <style>
        .promotion-editor [data-editor-panel] {
            display: block !important
        }

        .promo-stepper,
        .promo-editor-footer [data-editor-next],
        .promo-editor-footer [data-editor-prev] {
            display: none !important
        }
    </style>
</noscript>
<form method="post" action="/panel/promociones/guardar" class="admin-section promotion-editor" data-promotion-editor
    data-editing="{{ $selected->id ?? null ? 'true' : 'false' }}">@csrf
    <input type="hidden" name="form_context" value="promotion"><input type="hidden" name="id"
        value="{{ $selected->id ?? '' }}"><input type="hidden" name="version"
        value="{{ $selected->version ?? 0 }}"><input type="hidden" name="display_units" value="1">
    <nav class="promo-stepper" aria-label="Secciones de la promoción">
        @foreach (['Información general', 'Participantes', 'Beneficio', 'Vigencia y publicación', 'Resumen'] as $i => $step)
            <button type="button"
                data-editor-step="{{ $i }}"><span>{{ $i + 1 }}</span>{{ $step }}</button>
        @endforeach
    </nav>
    <section data-editor-panel="0">
        <h2>Información general</h2>
        <p class="promo-muted">Identifica la promoción y prepara lo que verá el cliente.</p>
        <div class="promo-grid"><label>Nombre interno<input class="admin-input" name="name" maxlength="180"
                    value="{{ old('form_context') === 'promotion' ? old('name') : $selected->name ?? '' }}"
                    required></label><label>Título para el cliente<input class="admin-input" name="configuration[title]"
                    maxlength="180" value="{{ old('configuration.title', $configuration['title']) }}"
                    required></label><label>Descripción pública
                <textarea class="admin-input" name="configuration[description]" maxlength="1000">{{ old('configuration.description', $configuration['description'] ?? '') }}</textarea>
            </label><label>Imagen de la promoción<input class="admin-input" placeholder="/sitio/medios/123"
                    name="configuration[image]" value="{{ $configuration['image'] ?? '' }}"></label></div>
        <p class="promo-muted">Usa una imagen ya publicada en el sitio. <a href="/panel/website?section=gallery"
                target="_blank" rel="noopener">Abrir medios del sitio ↗</a></p>
        <details>
            <summary>Notas internas</summary><label>Notas internas
                <textarea class="admin-input" name="configuration[internal_description]" maxlength="3000">{{ $configuration['internal_description'] ?? '' }}</textarea>
            </label>
        </details>
    </section>
    <section data-editor-panel="1">
        <h2>Participantes</h2>
        <div class="promo-grid"><label>Quién puede participar<select class="admin-input"
                    name="configuration[account_requirement]">
                    @foreach (['any' => 'Invitados y registrados', 'guest' => 'Invitados verificados', 'registered' => 'Registrados verificados'] as $value => $label)
                        <option value="{{ $value }}" @selected($configuration['account_requirement'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label></div>
        <fieldset class="promo-choices">
            <legend>Segmentos (deben cumplirse todos los seleccionados)</legend>
            @foreach ($segments as $segment)
                <label><input type="checkbox" name="configuration[segment_ids][]" value="{{ $segment->id }}"
                        @checked(in_array($segment->id, $configuration['segment_ids'] ?? []))> {{ $segment->name }}</label>
            @endforeach
        </fieldset>
        <h3>Condiciones dinámicas</h3>
        <p>Puedes combinar grupos de «Todas» y «Cualquiera». Sin condiciones, la oferta es pública.</p>
        <div data-rule-builder
            data-initial="{{ old('form_context') === 'promotion' ? old('conditions', '') : (isset($configuration['conditions']) ? json_encode($configuration['conditions']) : '') }}">
        </div><input type="hidden" name="conditions">
    </section>
    <section data-editor-panel="2">
        <h2>Beneficio</h2>
        <div class="promo-grid"><label>Tipo de descuento<select class="admin-input" name="configuration[discount_type]">
                    <option value="percent" @selected($configuration['discount_type'] === 'percent')>Porcentaje (%)</option>
                    <option value="fixed" @selected($configuration['discount_type'] === 'fixed')>Importe fijo (MXN)</option>
                </select></label><label>Valor del descuento<input class="admin-input" type="number"
                    name="discount_display" min="0.01" step="0.01" max="9999999.99"
                    value="{{ old('discount_display', number_format($configuration['discount_value'] / 100, 2, '.', '')) }}"
                    required></label><label>Subtotal elegible mínimo (MXN)<input class="admin-input" type="number"
                    name="minimum_display" min="0" step="0.01"
                    value="{{ old('minimum_display', number_format($configuration['minimum_subtotal_cents'] / 100, 2, '.', '')) }}"
                    required></label><label>Descuento máximo (MXN, opcional)<input class="admin-input" type="number"
                    name="maximum_display" min="0.01" step="0.01"
                    value="{{ old('maximum_display', isset($configuration['maximum_discount_cents']) ? number_format($configuration['maximum_discount_cents'] / 100, 2, '.', '') : '') }}"></label>
        </div>
        <div class="promo-grid promo-application-settings"><label>¿Cómo se activa el descuento?<select
                    class="admin-input" name="configuration[automatic]" data-promotion-application>
                    <option value="1" @selected($configuration['automatic'])>Automáticamente, sin código</option>
                    <option value="0" @selected(!$configuration['automatic'])>Solo mediante código</option>
                </select></label>
            <label><span
                    data-promotion-code-label>{{ $configuration['automatic'] ? 'Código (opcional)' : 'Código obligatorio' }}</span><input
                    class="admin-input" name="configuration[code]" maxlength="40" pattern="[A-Z0-9_\-]{3,40}"
                    value="{{ $configuration['code'] ?? '' }}" @required(!$configuration['automatic'])
                    aria-describedby="promo-code-help"><small id="promo-code-help">De 3 a 40 caracteres: letras
                    mayúsculas, números, guion o guion bajo. Ejemplo: BIENVENIDA10.</small></label>
        </div>
        <p class="promo-muted" data-promotion-application-help aria-live="polite"></p>
        @if ($selected->id ?? null)
            @php($savedAutomatic = json_decode($selected->configuration, true)['automatic'] ?? true)
            <p class="promo-notice" data-saved-application="{{ $savedAutomatic ? '1' : '0' }}">Configuración guardada
                (versión {{ $selected->version }}):
                <strong>{{ $savedAutomatic ? 'Automática, sin código' : 'Solo mediante código' }}</strong>. Los cambios
                se aplican al guardar.
            </p>
        @endif

        <details>
            <summary>Opciones avanzadas y límites</summary>
            <div class="promo-grid"><label>Margen mínimo (%) · 0% no valida rentabilidad<input class="admin-input"
                        type="number" name="margin_display" min="0" max="100" step="0.01"
                        value="{{ old('margin_display', number_format($configuration['minimum_margin_bps'] / 100, 2, '.', '')) }}"
                        required></label><label>Combinación<select class="admin-input" name="configuration[stacking]">
                        <option value="exclusive" @selected($configuration['stacking'] === 'exclusive')>Exclusiva</option>
                        <option value="stack" @selected($configuration['stacking'] === 'stack')>Acumulable</option>
                    </select></label><label>Con descuentos manuales<select class="admin-input"
                        name="configuration[with_manual_discount]">
                        <option value="0" @selected(!$configuration['with_manual_discount'])>No combinar</option>
                        <option value="1" @selected($configuration['with_manual_discount'])>Permitir combinación</option>
                    </select></label><label>Usos globales máximos<input class="admin-input" type="number"
                        min="1" name="configuration[global_limit]"
                        value="{{ $configuration['global_limit'] ?? '' }}"></label><label>Usos por identidad
                    verificada<input class="admin-input" type="number" min="1"
                        name="configuration[customer_limit]"
                        value="{{ $configuration['customer_limit'] ?? '' }}"></label><label>Prioridad (mayor
                    primero)<input class="admin-input" type="number" name="priority" min="0" max="9999"
                        value="{{ old('priority', $selected->priority ?? 0) }}" required></label></div>
        </details>
    </section>
    <section data-editor-panel="3">
        <h2>Vigencia y publicación</h2>
        <div class="promo-grid"><label>Inicio (hora de México)<input class="admin-input" type="datetime-local"
                    name="starts_at"
                    value="{{ old('starts_at', $selected?->starts_at ? \Illuminate\Support\Carbon::parse($selected->starts_at, config('app.timezone'))->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i') : '') }}"></label><label>Fin
                (hora de México)<input class="admin-input" type="datetime-local" name="ends_at"
                    value="{{ old('ends_at', $selected?->ends_at ? \Illuminate\Support\Carbon::parse($selected->ends_at, config('app.timezone'))->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i') : '') }}"></label><label>Publicación<select
                    class="admin-input" name="publication_state">
                    @foreach (['draft' => 'Borrador', 'active' => 'Publicar según fechas', 'paused' => 'Pausada'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('publication_state', $selected->publication_state ?? 'draft') === $value)>{{ $label }}
                        </option>
                    @endforeach
                </select>
            </label></div>
        <fieldset class="promo-choices">
            <legend>Canales</legend>
            @foreach (['online' => 'En línea', 'pos' => 'Punto de venta'] as $value => $label)
                <label><input type="checkbox" name="configuration[channels][]" value="{{ $value }}"
                        @checked(in_array($value, $configuration['channels']))> {{ $label }}</label>
            @endforeach
        </fieldset>
        <fieldset class="promo-choices">
            <legend>Días (ninguno = todos)</legend>
            @foreach ([1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'] as $value => $label)
                <label><input type="checkbox" name="configuration[weekdays][]" value="{{ $value }}"
                        @checked(in_array($value, $configuration['weekdays'] ?? []))> {{ $label }}</label>
            @endforeach
        </fieldset>
        <details>
            <summary>Horario específico</summary>
            <div class="promo-grid"><label>Horario de inicio (opcional)<input class="admin-input" type="time"
                        name="configuration[hours][]" value="{{ $configuration['hours'][0] ?? '' }}"></label></div>
            <label>Horario final (opcional)<input class="admin-input" type="time" name="configuration[hours][]"
                    value="{{ $configuration['hours'][1] ?? '' }}"></label>
        </details>
        <fieldset class="promo-choices">
            <legend>Ubicaciones públicas</legend>
            @foreach (['section' => 'Sección de promociones', 'banner' => 'Banner', 'product' => 'Catálogo', 'account' => 'Mi cuenta', 'cart' => 'Resumen del carrito'] as $value => $label)
                <label><input type="checkbox" name="configuration[placements][]" value="{{ $value }}"
                        @checked(in_array($value, $configuration['placements'] ?? []))> {{ $label }}</label>
            @endforeach
        </fieldset>
    </section>
    <section data-editor-panel="4">
        <h2>Revisa tu promoción</h2>
        <p class="promo-muted">Confirma los datos antes de guardar. La publicación respetará el estado y la vigencia
            elegidos.</p>
        <div class="promo-review-grid">
            <dl data-promotion-summary></dl>
            <article class="promo-public-preview" aria-label="Vista previa de publicación"><span
                    class="promo-eyebrow">VISTA PREVIA</span><img data-preview-image hidden
                    alt="Imagen de la promoción">
                <h3 data-preview-title></h3>
                <p data-preview-description></p><strong data-preview-discount></strong><small>Representación visual. Los
                    beneficios se evalúan con las reglas guardadas.</small>
            </article>
        </div>
    </section>
    @if (count($overlaps))
        <details class="promo-overlap">
            <summary>Coincidencias con otras promociones</summary>
            <p>{{ implode(', ', $overlaps) }}. Se aplican la prioridad y la combinación configuradas.</p>
        </details>
    @endif
    <footer class="promo-editor-footer">
        <p data-step-label aria-live="polite"></p>
        <div><a class="pc-button" href="?view=promociones">Volver al listado</a><button class="pc-button"
                type="button" data-editor-prev>Anterior</button><button class="pc-button pc-primary" type="button"
                data-editor-next>Siguiente</button><button class="pc-button pc-primary" type="submit"
                data-editor-save>Guardar promoción</button></div>
    </footer>
</form>
