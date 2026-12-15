@extends('templates.adminlte')
@section('main-content')
    @php($configuration = array_replace($configuration, old('configuration', [])))
    <div class="catalog-page promotion-workspace">
        <x-panel.page-header title="Promociones y recomendaciones"
            context="Beneficios para mercancía y servicios no regulados."><x-slot:actions><a class="pc-button"
                    href="/panel/promociones">Nueva promoción</a><a class="pc-button" href="/panel/website">Sitio y
                    clientes</a></x-slot:actions></x-panel.page-header>
        @if (session('status'))
            <p role="status" class="admin-section">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="admin-section" role="alert"><strong>Revisa los campos indicados:</strong>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if (!app(\App\Services\Promotions\CustomerIdentityResolver::class)->indexed())
            <p class="admin-section">El historial está pendiente de actualizar. Los beneficios personales permanecerán
                pendientes de verificación. El historial se actualiza mediante la cola del sistema después de revisar las
                clasificaciones.</p>
        @endif
        <section class="admin-section">
            <h2>Resultados confirmados</h2>
            <p>{{ $totals->uses }} usos · Ahorro de clientes: ${{ number_format($totals->discounts / 100, 2) }}</p>
            <p>Margen estimado con costos registrados: ${{ number_format($totals->margin / 100, 2) }}. No equivale a
                utilidad
                contable.</p>
            @foreach ($audiences as $audience)
                <p>{{ $audience->account_status === 'registered' ? 'Clientes registrados' : ($audience->account_status === 'guest' ? 'Invitados verificados' : 'Sin identidad verificada') }}
                    ·
                    {{ $audience->first_purchase === null ? 'Historial sin confirmar' : ($audience->first_purchase ? 'Primera compra elegible' : 'Clientes recurrentes') }}:
                    {{ $audience->uses }} usos.</p>
            @endforeach
            <p>
                Los carritos y las solicitudes solo muestran estimaciones. Los usos cancelados se conservan y no restituyen
                beneficios de un solo uso.</p>
        </section>
        <section class="admin-section">
            <h2>Promociones</h2><x-panel.data-table label="Promociones">
                <thead>
                    <tr>
                        <th>Nombre</th>
                        <th>Estado</th>
                        <th>Versión</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($promotions as $promotion)
                        <tr>
                            <th>{{ $promotion->name }}</th>
                            <td>{{ $config->state($promotion) }}</td>
                            <td>{{ $promotion->version }}</td>
                            <td><a class="pc-button" href="?edit={{ $promotion->id }}">Editar</a> <a class="pc-button"
                                    href="?edit={{ $promotion->id }}&duplicate=1">Duplicar como borrador</a></td>
                    </tr>@empty<tr>
                            <td colspan="4">Todavía no hay promociones.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-panel.data-table>{{ $promotions->links() }}
        </section>
        <form method="post" action="/panel/promociones/guardar" class="admin-section promotion-editor">@csrf<input
                type="hidden" name="form_context" value="promotion">
            <input type="hidden" name="id" value="{{ $selected->id ?? '' }}"><input type="hidden" name="version"
                value="{{ $selected->version ?? 0 }}">
            <input type="hidden" name="display_units" value="1">
            <h2>{{ $selected->id ?? null ? 'Editar promoción' : 'Crear promoción' }}</h2>
            <div class="promo-grid"><label>Nombre interno<input class="admin-input" name="name" maxlength="180"
                        value="{{ old('form_context') === 'promotion' ? old('name') : $selected->name ?? '' }}"
                        required></label><label>Título para el cliente<input class="admin-input" name="configuration[title]"
                        maxlength="180" value="{{ old('configuration.title', $configuration['title']) }}"
                        required></label><label>Descripción pública
                    <textarea class="admin-input" name="configuration[description]" maxlength="1000">{{ old('configuration.description', $configuration['description'] ?? '') }}</textarea>
                </label><label>Notas internas
                    <textarea class="admin-input" name="configuration[internal_description]" maxlength="3000">{{ $configuration['internal_description'] ?? '' }}</textarea>
                </label>
                <label>Tipo de descuento<select class="admin-input" name="configuration[discount_type]">
                        <option value="percent" @selected($configuration['discount_type'] === 'percent')>Porcentaje (%)</option>
                        <option value="fixed" @selected($configuration['discount_type'] === 'fixed')>Importe fijo (MXN)</option>
                    </select></label><label>Valor del descuento<input class="admin-input" type="number"
                        name="discount_display" min="0.01" step="0.01" max="9999999.99"
                        value="{{ old('discount_display', number_format($configuration['discount_value'] / 100, 2, '.', '')) }}"
                        required></label>
                <label>Subtotal elegible mínimo (MXN)<input class="admin-input" type="number" name="minimum_display"
                        min="0" step="0.01"
                        value="{{ old('minimum_display', number_format($configuration['minimum_subtotal_cents'] / 100, 2, '.', '')) }}"
                        required></label><label>Descuento máximo (MXN, opcional)<input class="admin-input" type="number"
                        name="maximum_display" min="0.01" step="0.01"
                        value="{{ old('maximum_display', isset($configuration['maximum_discount_cents']) ? number_format($configuration['maximum_discount_cents'] / 100, 2, '.', '') : '') }}"></label>
                <label>Margen mínimo (%) · 0% no valida rentabilidad<input class="admin-input" type="number"
                        name="margin_display" min="0" max="100" step="0.01"
                        value="{{ old('margin_display', number_format($configuration['minimum_margin_bps'] / 100, 2, '.', '')) }}"
                        required></label>
                <label>Quién puede participar<select class="admin-input" name="configuration[account_requirement]">
                        @foreach (['any' => 'Invitados y registrados', 'guest' => 'Invitados verificados', 'registered' => 'Registrados verificados'] as $value => $label)
                            <option value="{{ $value }}" @selected($configuration['account_requirement'] === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Publicación<select class="admin-input" name="publication_state">
                        @foreach (['draft' => 'Borrador', 'active' => 'Publicar según fechas', 'paused' => 'Pausada'] as $value => $label)
                            <option value="{{ $value }}" @selected(($selected->publication_state ?? 'draft') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label><label>Prioridad (mayor primero)<input class="admin-input" type="number" name="priority"
                        min="0" max="9999" value="{{ $selected->priority ?? 0 }}" required></label>
                <label>Inicio (hora de México)<input class="admin-input" type="datetime-local" name="starts_at"
                        value="{{ $selected?->starts_at ? \Illuminate\Support\Carbon::parse($selected->starts_at, config('app.timezone'))->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i') : '' }}"></label><label>Fin
                    (hora de México)<input class="admin-input" type="datetime-local" name="ends_at"
                        value="{{ $selected?->ends_at ? \Illuminate\Support\Carbon::parse($selected->ends_at, config('app.timezone'))->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i') : '' }}"></label>
            </div>
            <fieldset>
                <legend>Canales</legend>
                @foreach (['online' => 'En línea', 'pos' => 'Punto de venta'] as $value => $label)
                    <label><input type="checkbox" name="configuration[channels][]" value="{{ $value }}"
                            @checked(in_array($value, $configuration['channels']))> {{ $label }}</label>
                @endforeach
            </fieldset>

            <fieldset>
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
            <details>
                <summary>Aplicación, límites y publicación</summary>
                <div class="promo-grid">
                    <label>Combinación<select class="admin-input" name="configuration[stacking]">
                            <option value="exclusive" @selected($configuration['stacking'] === 'exclusive')>Exclusiva</option>
                            <option value="stack" @selected($configuration['stacking'] === 'stack')>Acumulable</option>
                        </select></label>
                    <label>Aplicación<select class="admin-input" name="configuration[automatic]">
                            <option value="1" @selected($configuration['automatic'])>Automática</option>
                            <option value="0" @selected(!$configuration['automatic'])>Mediante código</option>
                        </select></label><label>Código opcional<input class="admin-input" name="configuration[code]"
                            maxlength="40" pattern="[A-Z0-9_-]{3,40}"
                            value="{{ $configuration['code'] ?? '' }}"></label>
                    <label>Con descuentos manuales<select class="admin-input" name="configuration[with_manual_discount]">
                            <option value="0" @selected(!$configuration['with_manual_discount'])>No combinar</option>
                            <option value="1" @selected($configuration['with_manual_discount'])>Permitir combinación</option>
                        </select></label>
                    <label>Usos globales máximos<input class="admin-input" type="number" min="1"
                            name="configuration[global_limit]"
                            value="{{ $configuration['global_limit'] ?? '' }}"></label><label>Usos por identidad
                        verificada<input class="admin-input" type="number" min="1"
                            name="configuration[customer_limit]"
                            value="{{ $configuration['customer_limit'] ?? '' }}"></label>
                    <label>Imagen publicada del sitio (ruta /sitio/medios/ID)<input class="admin-input"
                            name="configuration[image]" value="{{ $configuration['image'] ?? '' }}"></label>
                </div>
                <fieldset>
                    <legend>Días (ninguno = todos)</legend>
                    @foreach ([1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'] as $value => $label)
                        <label><input type="checkbox" name="configuration[weekdays][]" value="{{ $value }}"
                                @checked(in_array($value, $configuration['weekdays'] ?? []))> {{ $label }}</label>
                    @endforeach
                </fieldset>
                <div class="promo-grid"><label>Horario de inicio (opcional)<input class="admin-input" type="time"
                            name="configuration[hours][]"
                            value="{{ $configuration['hours'][0] ?? '' }}"></label><label>Horario final (opcional)<input
                            class="admin-input" type="time" name="configuration[hours][]"
                            value="{{ $configuration['hours'][1] ?? '' }}"></label></div>
                <fieldset>
                    <legend>Ubicaciones públicas</legend>
                    @foreach (['section' => 'Sección de promociones', 'banner' => 'Banner', 'product' => 'Catálogo', 'account' => 'Mi cuenta', 'cart' => 'Resumen del carrito'] as $value => $label)
                        <label><input type="checkbox" name="configuration[placements][]" value="{{ $value }}"
                                @checked(in_array($value, $configuration['placements'] ?? []))> {{ $label }}</label>
                    @endforeach
                </fieldset>
            </details>
            @if (count($overlaps))
                <p role="status">Coincide en productos, canales y fechas con: {{ implode(', ', $overlaps) }}. Se aplican
                    prioridad y política de combinación.</p>
            @endif
            <button class="pc-button pc-primary" type="submit">Guardar promoción</button><a class="pc-button"
                href="/promociones" target="_blank" rel="noopener">Vista pública de promociones</a>
        </form>
        <section class="admin-section promo-audience-section" aria-labelledby="promo-audience-title">
            <header class="promo-section-heading">
                <div>
                    <h2 id="promo-audience-title">Segmentos y grupos</h2>
                    <p>Define quién puede participar o reúne clientes en un grupo.</p>
                </div>
            </header>
            <article class="promo-audience-card" aria-labelledby="promo-segment-title">
                <header class="promo-card-heading"><span class="promo-step" aria-hidden="true">1</span>
                    <div>
                        <h3 id="promo-segment-title">Crear un segmento dinámico</h3>
                        <p>Los clientes entran y salen automáticamente según las condiciones que definas.</p>
                    </div>
                </header>
                <form method="post" action="/panel/promociones/segmentos" class="promo-segment-form">@csrf<input
                        type="hidden" name="form_context" value="segment">
                    <label class="promo-field promo-segment-name"><span>Nombre del segmento</span><input
                            class="admin-input" name="name"
                            value="{{ old('form_context') === 'segment' ? old('name') : '' }}"
                            placeholder="Ej. Clientes con su primera compra en línea" required maxlength="180"></label>
                    <div data-rule-builder data-required="1"
                        data-initial="{{ old('form_context') === 'segment' ? old('conditions', '') : '' }}"></div><input
                        type="hidden" name="conditions">
                    <div class="promo-form-actions"><button class="pc-button pc-primary" type="submit">Crear
                            segmento</button>
                        <p>Podrás seleccionarlo al configurar una promoción.</p>
                    </div>
                </form>
            </article>
            <article class="promo-audience-card" aria-labelledby="promo-group-title">
                <header class="promo-card-heading"><span class="promo-step" aria-hidden="true">2</span>
                    <div>
                        <h3 id="promo-group-title">Organizar clientes en grupos</h3>
                        <p>Agrega o retira clientes de forma manual, por ejemplo, «Clientes frecuentes».</p>
                    </div>
                </header>
                <form method="get" class="promo-customer-search">
                    <label class="promo-field"><span>Buscar cliente</span><input class="admin-input" name="customer_q"
                            value="{{ request('customer_q') }}" placeholder="Escribe su nombre"
                            autocomplete="off"></label>
                    <button class="pc-button" type="submit">Buscar cliente</button>
                </form>
                <form method="post" action="/panel/promociones/grupos" class="promo-membership-form">@csrf<input
                        type="hidden" name="form_context" value="group">
                    <div class="promo-grid">
                        <label class="promo-field"><span>Cliente</span><select class="admin-input" name="client_id"
                                required>
                                <option value="">Selecciona un cliente</option>
                                @foreach ($clients as $client)
                                    <option value="{{ $client->id }}">{{ $client->name }}</option>
                                @endforeach
                            </select>
                            @if ($clients->isEmpty())
                                <small>No se encontraron clientes. Prueba otro nombre.</small>
                            @endif
                        </label>
                        <label class="promo-field"><span>Nombre del grupo</span><input class="admin-input"
                                name="group_key" placeholder="Ej. Clientes frecuentes" maxlength="100" required></label>
                        <label class="promo-field"><span>Acción</span><select class="admin-input" name="action">
                                <option value="add">Agregar al grupo</option>
                                <option value="remove">Retirar del grupo</option>
                            </select></label>
                    </div>
                    <div class="promo-form-actions"><button class="pc-button" type="submit">Actualizar grupo</button>
                    </div>
                </form>
            </article>
        </section>
        <section class="admin-section">
            <h2>Simulador autorizado</h2>
            <p>Prueba la configuración guardada, incluso antes de publicarla. No registra usos ni ventas. Los importes son
                estimados.</p>
            <form data-promotion-simulator action="/panel/promociones/simular">@csrf<div class="promo-grid">
                    <label>Promoción<select class="admin-input" name="promotion_id" required>
                            @foreach ($promotions as $p)
                                <option value="{{ $p->id }}">{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </label><label>Cliente de prueba<select class="admin-input" name="client_id">
                            <option value="">Sin identidad verificada</option>
                            @foreach ($clients as $client)
                                <option value="{{ $client->id }}">{{ $client->name }}</option>
                            @endforeach
                        </select>
                    </label><label>Artículo<select class="admin-input" name="product_id" required>
                            @foreach ($eligible as $p)
                                <option value="{{ $p->id }}">{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </label><label>Cantidad<input class="admin-input" name="quantity" type="number" min="1"
                            max="999999" value="1" required></label><label>Canal<select class="admin-input"
                            name="channel">
                            <option value="online">En línea</option>
                            <option value="pos">Punto de venta</option>
                        </select></label><label>Código<input class="admin-input" name="code" maxlength="40"></label>
                </div><button class="pc-button">Evaluar beneficio y condiciones</button>
                <div data-simulation-result role="status" aria-live="polite"></div>
            </form>
        </section>
        <details class="admin-section">
            <summary>Evaluaciones y límites · últimos 30 días</summary>
            <p>Son evaluaciones estimadas y simulaciones; una persona puede aparecer en varias consultas. No representan
                ventas ni clientes únicos. Las condiciones fallidas y los límites agotados se distinguen del canje
                confirmado.</p><x-panel.data-table label="Diagnóstico de elegibilidad">
                <thead>
                    <tr>
                        <th>Promoción</th>
                        <th>Origen</th>
                        <th>Resultado</th>
                        <th>Motivo</th>
                        <th>Evaluaciones</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($diagnostics as $diagnostic)
                        <tr>
                            <th>{{ $diagnostic->name }}</th>
                            <td>{{ $diagnostic->stage === 'simulation' ? 'Simulador autorizado' : 'Carrito público' }}</td>
                            <td>{{ $diagnostic->passed ? 'Elegible (estimado)' : 'No elegible' }}</td>
                            <td>{{ $diagnostic->reason }}</td>
                            <td>{{ $diagnostic->evaluations }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-panel.data-table>
        </details>
        <details class="admin-section">
            <summary>Historial de usos y resultados</summary><x-panel.data-table label="Usos de promociones">
                <thead>
                    <tr>
                        <th>Promoción</th>
                        <th>Venta</th>
                        <th>Estado</th>
                        <th>Canal</th>
                        <th>Ahorro</th>
                        <th>Fecha</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($redemptions as $use)
                        <tr>
                            <th>{{ $use->name }} · v{{ $use->version }}</th>
                            <td>{{ $use->sale_id }}</td>
                            <td>{{ $use->status === 'confirmed' ? 'Confirmado' : 'Cancelado' }}</td>
                            <td>{{ $use->channel === 'online' ? 'En línea' : 'POS' }}</td>
                            <td>${{ number_format($use->discount_cents / 100, 2) }}</td>
                            <td>{{ $use->created_at }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-panel.data-table>{{ $redemptions->links() }}
        </details>
        @if ($versions->count())
            <details class="admin-section">
                <summary>Auditoría de configuración</summary>
                @foreach ($versions as $version)
                    <p>Versión {{ $version->version }} · {{ $version->created_at }} · Usuario {{ $version->actor_id }}
                    </p>
                @endforeach
            </details>
        @endif
    </div>
    @push('styles')
        @vite('resources/css/promotions.css')
    @endpush
    <script type="application/json" id="promotion-field-errors">@json($errors->getMessages())</script>
    @section('extra-script')
        @vite('resources/js/promotion-builder.js')
    @endsection
@endsection
