<section class="promo-audience-section"><div class="promo-section-heading"><p>Los clientes participan automáticamente cuando cumplen las condiciones.</p></div><div class="promo-segment-list">@forelse($segments as $segment)<details><summary>{{ $segment->name }}</summary><div data-rule-description data-rules="{{ $segment->conditions }}"></div></details>@empty<p class="promo-muted">Aún no hay segmentos guardados.</p>@endforelse</div>            <article class="promo-audience-card" aria-labelledby="promo-segment-title">
                <header class="promo-card-heading">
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
</section>