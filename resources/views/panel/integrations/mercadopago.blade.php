@extends('templates.adminlte')
@section('main-content')
    @php
        $masked = fn ($value) => '•••• ' . substr((string) $value, -4);
        $accountRows = $accounts->keyBy('id');
        $registerRows = $registers->keyBy('id');
        $accountStates = ['legacy' => 'Configuración anterior', 'connected' => 'Conectada', 'pending' => 'Por confirmar', 'disconnected' => 'Desvinculada', 'refresh_unknown' => 'Requiere reconexión', 'reconnect_required' => 'Requiere reconexión'];
    @endphp
    <div class="mp-workspace" x-data="paymentIntegrationUi(@js(auth()->id()), @js($environment))">
        <header class="mp-topbar">
            <div><a class="mp-breadcrumb" href="{{ route('settings.index') }}">Configuración</a>
                <div class="mp-brand"><span class="mp-brand-mark" aria-hidden="true">MP</span><div><p class="mp-muted">Integraciones</p><h1>Mercado Pago</h1></div></div>
            </div>
            @if (in_array('payments.accounts.link', $permissions, true))
                <form method="POST" action="{{ route('integrations.mercadopago.connect') }}">@csrf
                    <button class="mp-primary">Vincular cuenta</button>
                </form>
            @endif
        </header>
        @if (session('integration_status'))<p role="status" class="mp-notice">{{ session('integration_status') }}</p>@endif
        @if (session('integration_error'))
            <div role="alert" class="mp-notice">
                <strong>{{ session('integration_error') }}</strong>
                @if (session('integration_diagnostic'))
                    @php
                        $diagnostic = session('integration_diagnostic');
                    @endphp
                    <dl class="mp-error-details">
                        <dt>Etapa</dt><dd>{{ $diagnostic['operation'] ?? 'Administración de terminales' }}</dd>
                        @if (isset($diagnostic['http_status']))<dt>Respuesta HTTP</dt><dd>{{ $diagnostic['http_status'] }}</dd>@endif
                        @if (!empty($diagnostic['provider_code']))<dt>Código de Mercado Pago</dt><dd>{{ $diagnostic['provider_code'] }}</dd>@endif
                        <dt>Detalle del proveedor</dt><dd>{{ ($diagnostic['provider_message'] ?? '') ?: 'El proveedor no incluyó una explicación adicional.' }}</dd>
                        @foreach ($diagnostic['causes'] ?? [] as $cause)<dt>Causa adicional</dt><dd>{{ $cause }}</dd>@endforeach
                        @if (!empty($diagnostic['request_id']))<dt>Referencia para soporte</dt><dd>{{ $diagnostic['request_id'] }}</dd>@endif
                    </dl>
                    @if (!empty($diagnostic['setup_accepted']))<p>La solicitud de cambio recibió respuesta, pero no se confirmó el modo PDV en la verificación posterior.</p>@endif
                    <p><small>Este diagnóstico no confirma que la terminal esté lista para cobrar.</small></p>
                @endif
            </div>
        @endif
        @if ($errors->any())<div role="alert" class="mp-notice">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        <p role="status" x-text="notice" :hidden="!notice"></p>
        <dl class="mp-overview" aria-label="Resumen de la integración">
            <div><dt>Conexión</dt><dd>{{ $active ? 'Cuenta conectada' : 'Sin cuenta activa' }}</dd></div>
            <div><dt>Ambiente</dt><dd>{{ $environment === 'test' ? 'Pruebas' : 'Producción' }}</dd></div>
            <div><dt>Cuenta activa</dt><dd>@if ($active)<span x-text="alias('account', {{ $active->id }}, @js('Cuenta '.$masked($active->external_user_id)))">Cuenta {{ $masked($active->external_user_id) }}</span>@else Sin seleccionar @endif</dd></div>
            <div><dt>Terminales registradas</dt><dd>{{ $terminals->count() }} <small>· {{ $terminals->whereNotNull('register_id')->count() }} con caja asignada</small></dd></div>
        </dl>
        @if (!$active)<p class="mp-notice">No hay una cuenta activa para nuevos cobros. Revisa las cuentas vinculadas.</p>@endif

        <section class="mp-section" aria-labelledby="mp-accounts-title">
            <div class="mp-section-head"><div><h2 id="mp-accounts-title">Cuentas vinculadas</h2><p class="mp-muted">Identifica cada cuenta y administra sus acciones desde el menú.</p></div><span class="mp-badge">{{ $accounts->count() }} cuentas</span></div>
            <div class="mp-account-grid">
                @forelse ($accounts as $account)
                    @php
                        $isActive = $active && (int) $active->id === (int) $account->id;
                    @endphp
                    <article class="mp-card {{ $isActive ? 'mp-card--active' : '' }}">
                        <div class="mp-card-head"><div>
                            <h3 x-text="alias('account', {{ $account->id }}, @js('Cuenta '.$masked($account->external_user_id)))">Cuenta {{ $masked($account->external_user_id) }}</h3>
                            <p class="mp-muted">{{ $accountStates[$account->status] ?? 'Revisar conexión' }}</p>
                        </div>
                        <details class="mp-menu" @click.outside="$el.open=false" @keydown.escape.stop="$el.open=false;$el.querySelector('summary').focus()"><summary aria-label="Acciones de la cuenta {{ $masked($account->external_user_id) }}">Acciones</summary><div class="mp-menu-body">
                            @if (!$isActive && $account->auth_type === 'oauth' && in_array('payments.accounts.switch', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.activate', $account->id) }}" @submit="confirmAction($event, 'Cambiar cuenta activa', 'Los nuevos cobros elegibles usarán esta cuenta. Las operaciones anteriores conservarán su cuenta original.', 'Activar cuenta')">@csrf
                                    <input type="hidden" name="expected_active_id" value="{{ $activeId }}"><input type="hidden" name="confirm" value="1"><button disabled :disabled="false">Activar cuenta</button>
                                </form>
                            @endif
                            @if ($account->auth_type === 'oauth' && in_array('payments.accounts.link', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.connect') }}">@csrf<button>Reconectar con OAuth</button></form>
                            @endif
                            @if ($account->auth_type === 'oauth' && in_array('payments.terminals.manage', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.synchronize', $account->id) }}">@csrf<button>Sincronizar terminales</button></form>
                            @endif
                            @if (in_array('payments.reconcile', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.reconcile', $account->id) }}">@csrf<button>Consultar conciliación</button></form>
                            @endif
                            @if ($account->auth_type === 'oauth' && in_array('payments.accounts.disconnect', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.disconnect', $account->id) }}" @submit="confirmAction($event, 'Desvincular cuenta localmente', 'Se detendrán los nuevos cobros con esta cuenta. Se conservarán el historial y la conciliación. Esta acción no revoca el permiso en Mercado Pago.', 'Desvincular cuenta')">@csrf
                                    <input type="hidden" name="confirm" value="1"><button class="mp-danger" disabled :disabled="false">Desvincular localmente</button>
                                </form>
                            @endif
                            @if (in_array('payments.accounts.disconnect', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.remove-account', $account->id) }}" @submit="confirmAction($event, 'Quitar cuenta del sistema', 'Esta cuenta y sus terminales dejarán de mostrarse en el panel. Sus cajas quedarán libres. Se conservarán los cobros y la conciliación. No se eliminará la cuenta en Mercado Pago.', 'Quitar cuenta')">@csrf @method('DELETE')
                                    <input type="hidden" name="confirm" value="1"><button class="mp-danger" disabled :disabled="false">Quitar cuenta del sistema</button>
                                </form>
                            @endif
                        </div></details></div>
                        <div class="mp-meta"><span>{{ $account->auth_type === 'manual' ? 'Configuración manual' : 'OAuth' }}</span><span>{{ $terminals->where('account_id', $account->id)->count() }} terminales</span></div>
                        @if ($isActive)<span class="mp-badge mp-badge--active">Activa para nuevos cobros</span>@endif
                        @if ($account->last_error)<p class="mp-notice">La conexión requiere atención. Revisa los detalles de la cuenta.</p>@endif
                        <p><small>Sincronización: @if ($account->last_synced_at)<time datetime="{{ \Carbon\Carbon::parse($account->last_synced_at)->toIso8601String() }}">{{ \Carbon\Carbon::parse($account->last_synced_at)->locale('es')->diffForHumans() }}</time>@else Sin sincronizar @endif</small></p>
                        <details class="mp-details"><summary>Nombre y detalles</summary><div class="mp-stack">
                            <label>Nombre en este navegador<input maxlength="80" :value="alias('account', {{ $account->id }}, '')" @change="saveAlias('account', {{ $account->id }}, $event.target.value)" placeholder="Ej. Cuenta principal"></label>
                            <dl><dt>Identificador</dt><dd>{{ $account->external_user_id }}</dd><dt>Ambiente</dt><dd>{{ $account->environment === 'test' ? 'Pruebas' : 'Producción' }}</dd>
                                @if ($account->last_error)<dt>Detalle de conexión</dt><dd>{{ $account->last_error }}</dd>@endif
                            </dl>
                        </div></details>
                    </article>
                @empty <p class="mp-empty">Aún no hay cuentas vinculadas.</p> @endforelse
            </div>
            <p><small>Los nombres personalizados se guardan únicamente en este navegador y usuario.</small></p>
        </section>

        @if ($manualConfigured)
            <details class="mp-section"><summary><h2>Configuración manual anterior</h2></summary>
                <p>El acceso a los cobros históricos se conserva. Puedes identificar la configuración existente para revisarla.</p>
                @if (in_array('payments.accounts.link', $permissions, true))
                    <form method="POST" action="{{ route('integrations.mercadopago.manual') }}">@csrf<button>Revisar configuración anterior</button></form>
                @endif
            </details>
        @endif

        <section class="mp-section" aria-labelledby="mp-terminals-title">
            <div class="mp-section-head"><div><h2 id="mp-terminals-title">Terminales Point</h2><p class="mp-muted">Configuración registrada; no indica conectividad en tiempo real.</p></div>
                <label>Cuenta<select x-model="accountFilter"><option value="">Todas las cuentas</option>@foreach ($accounts as $account)<option value="{{ $account->id }}" x-text="alias('account', {{ $account->id }}, @js('Cuenta '.$masked($account->external_user_id)))">Cuenta {{ $masked($account->external_user_id) }}</option>@endforeach</select></label>
            </div>
            <div class="mp-terminal-grid">
                @forelse ($terminals as $terminal)
                    @php
                        $owner = $accountRows->get($terminal->account_id);
                        $registerName = $registerRows->get($terminal->register_id)?->name;
                        $terminalName = $registerName ? 'Terminal · '.$registerName : 'Terminal '.$loop->iteration;
                        $terminalState = match (true) {
                            !$owner || $owner->status !== 'connected' => 'Cuenta sin conexión',
                            !$terminal->active => 'Deshabilitada localmente',
                            (bool) $terminal->configuring => 'Configuración en curso',
                            !$terminal->available => 'No disponible en la última sincronización',
                            !$terminal->register_id => 'Sin caja asignada',
                            $terminal->operating_mode === 'STANDALONE' => 'Modo independiente',
                            $terminal->operating_mode !== 'PDV' => 'Revisar modo de operación',
                            default => 'Configurada en PDV',
                        };
                    @endphp
                    <article class="mp-card" :hidden="accountFilter !== '' && accountFilter !== @js((string) $terminal->account_id)">
                        <div class="mp-card-head"><div><h3 x-text="alias('terminal', {{ $terminal->id }}, @js($terminalName))">{{ $terminalName }}</h3><p class="mp-muted">{{ $masked($terminal->external_id) }}</p></div>
                            <div class="mp-card-tools"><span class="mp-badge {{ $terminalState === 'Configurada en PDV' ? '' : 'mp-badge--attention' }}">{{ $terminalState }}</span>
                                @if (in_array('payments.terminals.manage', $permissions, true) && in_array('payments.terminals.assign', $permissions, true))
                                    <details class="mp-menu" @click.outside="$el.open=false" @keydown.escape.stop="$el.open=false;$el.querySelector('summary').focus()"><summary aria-label="Acciones de la terminal {{ $masked($terminal->external_id) }}">Acciones</summary><div class="mp-menu-body">
                                        <form method="POST" action="{{ route('integrations.mercadopago.remove-terminal', $terminal->id) }}" @submit="confirmAction($event, 'Quitar terminal del sistema', 'La terminal dejará de mostrarse y su caja quedará libre. Se conservará el historial de cobros. Esta acción no elimina el dispositivo en Mercado Pago.', 'Quitar terminal')">@csrf @method('DELETE')
                                            <input type="hidden" name="confirm" value="1"><button class="mp-danger" disabled :disabled="false">Quitar terminal</button>
                                        </form>
                                    </div></details>
                                @endif
                            </div>
                        </div>
                        <div class="mp-meta"><span x-text="alias('account', {{ $terminal->account_id }}, @js('Cuenta '.$masked($owner?->external_user_id)))">Cuenta {{ $masked($owner?->external_user_id) }}</span><span>Caja: {{ $registerName ?? 'Sin asignar' }}</span></div>
                        @if (in_array('payments.terminals.assign', $permissions, true))
                            <form method="POST" action="{{ route('integrations.mercadopago.assign', $terminal->id) }}" class="mp-assignment">@csrf @method('PUT')
                                <label>Caja del sistema<select name="register_id"><option value="">Sin asignar</option>@foreach ($registers as $register)<option value="{{ $register->id }}" @selected($terminal->register_id == $register->id)>{{ $register->name }}</option>@endforeach</select></label>
                                <button>Guardar asignación</button><input type="hidden" name="active" value="0"><label class="mp-toggle"><input type="checkbox" name="active" value="1" @checked($terminal->active)>Habilitada en el sistema</label>
                            </form>
                        @endif
                        <details class="mp-details"><summary>Nombre y detalles técnicos</summary>
                            <label>Nombre en este navegador<input maxlength="80" :value="alias('terminal', {{ $terminal->id }}, '')" @change="saveAlias('terminal', {{ $terminal->id }}, $event.target.value)" placeholder="Ej. Mostrador principal"></label>
                            <dl><dt>Modelo</dt><dd>{{ $terminal->model }}</dd><dt>Identificador</dt><dd>{{ $terminal->external_id }}</dd><dt>Sucursal MP</dt><dd>{{ $terminal->store_id ?? 'Sin sucursal' }}</dd><dt>Caja MP</dt><dd>{{ $terminal->pos_id ?? 'Sin caja' }}</dd><dt>Modo registrado</dt><dd>{{ $terminal->operating_mode }}</dd></dl>
                            @if ($terminal->operating_mode !== 'PDV' && in_array('payments.terminals.manage', $permissions, true))
                                <form method="POST" action="{{ route('integrations.mercadopago.pdv', $terminal->id) }}" @submit="confirmAction($event, 'Cambiar modo de la terminal', 'Se solicitará a Mercado Pago el modo PDV para recibir órdenes desde el sistema. El resultado deberá confirmarse mediante la sincronización.', 'Solicitar modo PDV')">@csrf<input type="hidden" name="confirm" value="1"><button disabled :disabled="false">Configurar modo PDV</button></form>
                            @endif
                        </details>
                    </article>
                @empty <p class="mp-empty">Sin terminales sincronizadas. La sincronización está en el menú de cada cuenta.</p> @endforelse
            </div>
        </section>
        <details class="mp-section"><summary><h2>Operaciones recientes <small>· últimas 50</small></h2></summary>
            <div class="mp-table-scroll"><table class="mp-operations"><thead><tr><th scope="col">Método e importe</th><th scope="col">Estado</th><th scope="col">Venta y caja</th></tr></thead><tbody>
                @forelse ($transactions as $transaction)<tr><td>{{ $transaction->payment_channel === 'point' ? 'Terminal Point' : 'Mercado Pago OAuth' }}<br><strong>${{ \App\Services\Commercial\Fixed::money($transaction->amount_cents) }} MXN</strong></td><td>{{ \App\Services\Payments\PosPaymentService::LABELS[$transaction->status] ?? 'Revisión requerida' }}@if ($transaction->reconciliation_reason)<p>Requiere conciliación</p>@endif<details><summary>Referencia</summary>{{ $transaction->uuid }}</details></td><td>Venta {{ $transaction->sale_id ?? 'pendiente' }}<br>{{ $registerRows->get($transaction->register_id)?->name ?? 'Sin caja' }}</td></tr>
                @empty <tr><td colspan="3">Sin operaciones registradas.</td></tr> @endforelse
            </tbody></table></div>
        </details>
        @if (($archivedTerminals ?? collect())->isNotEmpty())
            <details class="mp-section"><summary><h2>Terminales retiradas</h2></summary>
                <p>Recuperar una terminal no la habilita ni le asigna una caja automáticamente.</p>
                @foreach ($archivedTerminals as $archived)
                    <article class="mp-card"><h3>Terminal {{ $masked($archived->external_id) }}</h3>
                        @if (in_array('payments.terminals.manage', $permissions, true) && in_array('payments.terminals.assign', $permissions, true))
                            <form method="POST" action="{{ route('integrations.mercadopago.restore-terminal', $archived->id) }}" @submit="confirmAction($event, 'Recuperar terminal', 'Volverá a mostrarse en el panel, sin caja asignada y deshabilitada. Sus cobros anteriores se conservarán.', 'Recuperar terminal')">@csrf
                                <input type="hidden" name="confirm" value="1"><button disabled :disabled="false">Recuperar terminal</button>
                            </form>
                        @endif
                    </article>
                @endforeach
            </details>
        @endif
        @if (($archivedAccounts ?? collect())->isNotEmpty())
            <details class="mp-section"><summary><h2>Cuentas retiradas · historial</h2></summary>
                <p>Se conservan únicamente para consultar sus operaciones. Para volver a usar una cuenta OAuth, vincúlala de nuevo.</p>
                @foreach ($archivedAccounts as $archived)
                    <article class="mp-card"><h3>Cuenta {{ $masked($archived->external_user_id) }}</h3><p>Retirada del panel de configuración.</p>
                        @if (in_array('payments.reconcile', $permissions, true))
                            <form method="POST" action="{{ route('integrations.mercadopago.reconcile', $archived->id) }}">@csrf<button>Consultar conciliación histórica</button></form>
                        @endif
                    </article>
                @endforeach
            </details>
        @endif
        <dialog x-ref="confirmation" class="mp-confirmation" aria-labelledby="mp-confirm-title" aria-describedby="mp-confirm-description" @cancel.prevent="cancelConfirmation()">
            <h2 id="mp-confirm-title" x-text="confirmation.title"></h2><p id="mp-confirm-description" x-text="confirmation.description"></p>
            <div class="mp-dialog-actions"><button type="button" autofocus @click="cancelConfirmation()">Cancelar</button><button type="button" class="mp-primary" @click="submitConfirmation()" x-text="confirmation.action"></button></div>
        </dialog>
    </div>
@endsection
