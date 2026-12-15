        <section class="admin-section">
            <h2>Configura una prueba</h2>
            <p>Prueba la configuración guardada, incluso antes de publicarla. No registra usos ni ventas. Los importes son
                estimados.</p>
            @if($promotions->isEmpty())<div class="promo-empty"><h3>Primero crea una promoción</h3><p>Podrás probarla aquí antes de publicarla.</p><a class="pc-button pc-primary" href="?view=nueva">Nueva promoción</a></div>@else
            <p class="promo-notice" data-selected-customer>Prueba para un visitante sin identidad verificada.</p><form data-promotion-simulator action="/panel/promociones/simular">@csrf<div class="promo-grid">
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
                </div><button class="pc-button pc-primary">Evaluar beneficio y condiciones</button>
                <div data-simulation-result role="status" aria-live="polite" class="promo-simulation-result"><span class="promo-eyebrow">RESULTADO</span><p>Configura una prueba para conocer el beneficio y los requisitos.</p></div>
            </form>
            @endif
        </section>
