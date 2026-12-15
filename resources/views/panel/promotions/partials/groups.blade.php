<section class="promo-audience-section">            <article class="promo-audience-card" aria-labelledby="promo-group-title">
                <header class="promo-card-heading">
                    <div>
                        <h3 id="promo-group-title">Organizar clientes en grupos</h3>
                        <p>Agrega o retira clientes de forma manual, por ejemplo, «Clientes frecuentes».</p>
                    </div>
                </header>
                <form method="get" class="promo-customer-search"><input type="hidden" name="view" value="grupos">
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
                                    <option value="{{ $client->id }}" @selected(old('client_id') == $client->id)>{{ $client->name }}</option>
                                @endforeach
                            </select>
                            @if ($clients->isEmpty())
                                <small>No se encontraron clientes. Prueba otro nombre.</small>
                            @endif
                        </label>
                        <label class="promo-field"><span>Nombre del grupo</span><input class="admin-input"
                                name="group_key" value="{{ old('group_key') }}" placeholder="Ej. Clientes frecuentes" maxlength="100" required></label>
                        <label class="promo-field"><span>Acción</span><select class="admin-input" name="action">
                                <option value="add">Agregar al grupo</option>
                                <option value="remove" @selected(old('action')==='remove')>Retirar del grupo</option>
                            </select></label>
                    </div>
                    <div class="promo-form-actions"><button class="pc-button" type="submit">Actualizar grupo</button>
                    </div>
                </form>
            </article>
</section>