@extends('templates.adminlte')
@section('main-content')
    <div class="mx-auto mt-16 max-w-6xl space-y-6 px-4 py-8 text-on-primary">
        <header class="space-y-2"><a class="text-secondary underline" href="{{ route('settings.index') }}">Configuración</a>
            <p>Integraciones</p>
            <h1 class="text-3xl font-bold">Mercado Pago</h1>
            <p>Ambiente: <strong>{{ $environment === 'test' ? 'Pruebas' : 'Producción' }}</strong> · pirotécnica</p>
        </header>
        @if (session('integration_status'))
            <p role="status" class="rounded-xl bg-primary-700 p-4">{{ session('integration_status') }}</p>
        @endif
        @if (session('integration_error'))
            <p role="alert" class="rounded-xl border border-red-400 p-4">{{ session('integration_error') }}</p>
        @endif
        @if ($errors->any())
            <div role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif
        <section class="space-y-4 rounded-xl bg-primary-800 p-6">
            <h2 class="text-xl font-bold">Cuenta del proveedor</h2>
            <p>{{ $active ? 'Cuenta activa: ' . $active->external_user_id : 'Sin cuenta activa para la integración nueva.' }}
            </p>
            @if ($manualConfigured)
                <p>Configuración manual existente. Los cobros históricos conservan su acceso.</p>
                @if (in_array('payments.accounts.link', $permissions, true))
                    <form method="POST" action="{{ route('integrations.mercadopago.manual') }}">@csrf<button
                            class="rounded-lg border px-4 py-3">Identificar configuración manual</button></form>
                @endif
            @endif
            @if (in_array('payments.accounts.link', $permissions, true))
                <form method="POST" action="{{ route('integrations.mercadopago.connect') }}">@csrf<button
                        class="rounded-lg bg-secondary px-4 py-3 font-bold text-on-secondary">Vincular o reconectar cuenta
                        con OAuth</button></form>
            @endif
            @foreach ($accounts as $account)
                <article class="space-y-3 rounded-xl border border-primary-600 p-4">
                    <h3 class="font-bold">Cuenta {{ $account->external_user_id }}</h3>
                    <p>{{ $account->auth_type === 'manual' ? 'Configuración manual' : 'OAuth' }} ·
                        {{ ['legacy' => 'Solo integración manual anterior', 'connected' => 'Conectada', 'pending' => 'Por confirmar', 'disconnected' => 'Desvinculada localmente', 'refresh_unknown' => 'Reconexión requerida', 'reconnect_required' => 'Reconexión requerida'][$account->status] ?? 'Revisar conexión' }}
                        · {{ $account->environment }}</p>
                    @if ($account->last_error)
                        <p role="status">Requiere reconexión: {{ $account->last_error }}</p>
                    @endif
                    <p>Última sincronización: {{ $account->last_synced_at ?? 'Sin sincronizar' }}</p>
                    @if ($account->auth_type === 'oauth' && in_array('payments.accounts.switch', $permissions, true))
                        <form method="POST" action="{{ route('integrations.mercadopago.activate', $account->id) }}"
                            class="space-y-2">@csrf<input type="hidden" name="expected_active_id"
                                value="{{ $activeId }}"><label class="flex min-h-12 items-center gap-3"><input
                                    type="checkbox" name="confirm" value="1" required>Confirmo usar la cuenta
                                {{ $account->external_user_id }} para nuevos cobros elegibles</label><button
                                class="rounded-lg border px-4 py-3">Activar esta cuenta</button></form>
                    @endif
                    @if ($account->auth_type === 'oauth' && in_array('payments.terminals.manage', $permissions, true))
                        <form method="POST" action="{{ route('integrations.mercadopago.synchronize', $account->id) }}">
                            @csrf<button class="rounded-lg border px-4 py-3">Sincronizar terminales</button></form>
                    @endif
                    @if ($account->auth_type === 'oauth' && in_array('payments.accounts.disconnect', $permissions, true))
                        <form method="POST" action="{{ route('integrations.mercadopago.disconnect', $account->id) }}"
                            class="space-y-2">@csrf<label class="flex min-h-12 items-center gap-3"><input type="checkbox"
                                    name="confirm" value="1" required>Detener nuevos cobros OAuth/Point con esta
                                cuenta, conservando su historial</label><button
                                class="rounded-lg border px-4 py-3">Desvincular localmente</button></form>
                    @endif
                    @if (in_array('payments.reconcile', $permissions, true))
                        <form method="POST" action="{{ route('integrations.mercadopago.reconcile', $account->id) }}">
                            @csrf<button class="rounded-lg border px-4 py-3">Consultar conciliación</button></form>
                    @endif
                </article>
            @endforeach
        </section>
        <section class="space-y-4 rounded-xl bg-primary-800 p-6">
            <h2 class="text-xl font-bold">Terminales Point</h2>
            @forelse($terminals as $terminal)
                <article class="space-y-3 rounded-xl border border-primary-600 p-4">
                    <h3 class="font-bold">{{ $terminal->model }}</h3>
                    <p class="break-all">{{ $terminal->external_id }}</p>
                    <p>Sucursal MP: {{ $terminal->store_id ?? 'Sin sucursal' }} · Caja MP:
                        {{ $terminal->pos_id ?? 'Sin caja' }} · {{ $terminal->operating_mode }} ·
                        {{ $terminal->available ? 'Disponible en la cuenta' : 'No encontrada en la última sincronización' }}
                    </p>
                    @if (in_array('payments.terminals.assign', $permissions, true))
                        <form method="POST" action="{{ route('integrations.mercadopago.assign', $terminal->id) }}"
                            class="flex flex-wrap items-center gap-4">@csrf @method('PUT')<label>Caja del sistema<select
                                    name="register_id" class="block rounded-lg bg-primary-900 p-3">
                                    <option value="">Sin asignar</option>
                                    @foreach ($registers as $register)
                                        <option value="{{ $register->id }}" @selected($terminal->register_id == $register->id)>
                                            {{ $register->name }}</option>
                                    @endforeach
                                </select>
                            </label><input type="hidden" name="active" value="0"><label
                                class="flex min-h-12 items-center gap-3"><input type="checkbox" name="active"
                                    value="1" @checked($terminal->active)>Terminal activa</label><button
                                class="rounded-lg border px-4 py-3">Guardar asignación</button></form>
                    @endif
                    @if (in_array('payments.terminals.manage', $permissions, true))
                        <form method="POST" action="{{ route('integrations.mercadopago.pdv', $terminal->id) }}"
                            class="space-y-2">@csrf<label class="flex min-h-12 items-center gap-3"><input type="checkbox"
                                    name="confirm" value="1" required>Confirmo configurar esta terminal en modo
                                PDV</label><button class="rounded-lg border px-4 py-3">Configurar PDV</button></form>
                    @endif
            </article>@empty<p>Sin terminales sincronizadas.</p>
            @endforelse
        </section>
        <section class="space-y-4 rounded-xl bg-primary-800 p-6">
            <h2 class="text-xl font-bold">Últimas 50 operaciones</h2>
            @forelse($transactions as $transaction)
                <article class="rounded-lg border border-primary-600 p-4 space-y-2">
                    <p>{{ $transaction->payment_channel === 'point' ? 'Point' : 'Mercado Pago OAuth' }} ·
                        ${{ \App\Services\Commercial\Fixed::money($transaction->amount_cents) }} MXN</p>
                    <p>Estado:
                        {{ \App\Services\Payments\PosPaymentService::LABELS[$transaction->status] ?? 'Revisión requerida' }}
                        · Caja: {{ $transaction->register_id ?? 'Sin caja' }} · Venta:
                        {{ $transaction->sale_id ?? 'Pendiente' }}</p>
                    <p class="break-all">{{ $transaction->uuid }}</p>
                    @if ($transaction->reconciliation_reason)
                        <p>Requiere revisión de conciliación.</p>
                    @endif
            </article>@empty<p>Sin operaciones registradas con las cuentas de esta integración.</p>
            @endforelse
        </section>
    </div>
@endsection
