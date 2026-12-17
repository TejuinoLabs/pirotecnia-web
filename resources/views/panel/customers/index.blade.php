@extends('templates.adminlte')
@section('main-content')
<div class="catalog-page customer-workspace">
    <x-panel.page-header title="Clientes y mayoreo" context="Administra sus datos y las tarifas disponibles en el catálogo.">
        <x-slot:actions><a class="pc-button" href="{{ route('customers.admin.index') }}">Nuevo cliente</a></x-slot:actions>
    </x-panel.page-header>
    @if(session('status'))<p role="status" class="customer-notice">{{ session('status') }}</p>@endif
    @if($errors->any())<div role="alert" class="customer-notice customer-notice--error"><strong>Revisa los datos antes de guardar.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

    <section class="customer-card" aria-labelledby="customer-form-title">
        <header class="customer-card__heading">
            <h2 id="customer-form-title">{{ $selected ? 'Editar cliente' : 'Registrar cliente' }}</h2>
            <p>Completa sus datos de contacto y asigna la tarifa que le corresponde.</p>
        </header>
        <form method="POST" action="{{ $selected ? route('customers.admin.update', $selected->id) : route('customers.admin.store') }}" class="customer-form" x-data="{ catalogEnabled: @js((bool) old('catalog_enabled', $enabled)) }">
            @csrf
            @if($selected) @method('PUT') @endif
            <input type="hidden" name="request_id" value="{{ old('request_id', (string) \Illuminate\Support\Str::uuid()) }}">
            <input type="hidden" name="expected_version" value="{{ old('expected_version', $version) }}">
            <div class="customer-form__layout">
                <fieldset class="customer-form__section">
                    <legend>Datos del cliente</legend>
                    <div class="customer-fields">
                        <div class="customer-field customer-field--wide">
                            <label for="customer-name">Nombre <span aria-hidden="true">*</span></label>
                            <input id="customer-name" class="admin-input" name="name" required maxlength="255" autocomplete="name" placeholder="Nombre completo o razón social" value="{{ old('name', $selected->name ?? '') }}" @error('name') aria-invalid="true" aria-describedby="customer-name-error" @enderror>
                            @error('name')<p id="customer-name-error" class="customer-field__error">{{ $message }}</p>@enderror
                        </div>
                        <div class="customer-field">
                            <label for="customer-phone">Teléfono <span aria-hidden="true">*</span></label>
                            <input id="customer-phone" class="admin-input" name="phone" type="tel" required maxlength="100" autocomplete="tel" placeholder="10 dígitos" value="{{ old('phone', $selected->phone ?? '') }}" @error('phone') aria-invalid="true" aria-describedby="customer-phone-error" @enderror>
                            @error('phone')<p id="customer-phone-error" class="customer-field__error">{{ $message }}</p>@enderror
                        </div>
                        <div class="customer-field">
                            <label for="customer-email">Correo de la cuenta</label>
                            <input id="customer-email" class="admin-input" name="email" type="email" maxlength="255" autocomplete="email" placeholder="cliente@correo.com" value="{{ old('email', $selected->email ?? '') }}" :required="catalogEnabled" aria-describedby="customer-email-help{{ $errors->has('email') ? ' customer-email-error' : '' }}" @error('email') aria-invalid="true" @enderror>
                            <p id="customer-email-help" class="customer-field__help">Necesario para habilitar su tarifa en el catálogo.</p>
                            @error('email')<p id="customer-email-error" class="customer-field__error">{{ $message }}</p>@enderror
                        </div>
                        <div class="customer-field customer-field--wide">
                            <label for="customer-address">Dirección <span class="customer-optional">Opcional</span></label>
                            <input id="customer-address" class="admin-input" name="address" maxlength="255" autocomplete="street-address" placeholder="Calle, número y colonia" value="{{ old('address', $selected->address ?? '') }}" @error('address') aria-invalid="true" aria-describedby="customer-address-error" @enderror>
                            @error('address')<p id="customer-address-error" class="customer-field__error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <input type="hidden" name="active" value="0">
                    <label class="customer-check" for="customer-active">
                        <input id="customer-active" name="active" type="checkbox" value="1" @checked(old('active', $selected->active ?? true))>
                        <span><strong>Cliente activo</strong><small>Disponible para las operaciones del negocio.</small></span>
                    </label>
                </fieldset>
                <fieldset class="customer-form__section customer-form__access">
                    <legend>Tarifa y acceso al catálogo</legend>
                    <div class="customer-field">
                        <label for="customer-type">Tipo de cliente <span aria-hidden="true">*</span></label>
                        <select id="customer-type" class="admin-input" name="client_type_id" required aria-describedby="customer-type-help{{ $errors->has('client_type_id') ? ' customer-type-error' : '' }}" @error('client_type_id') aria-invalid="true" @enderror>
                            <option value="">Selecciona un tipo</option>
                            @foreach($types as $type)<option value="{{ $type->id }}" @selected((string) old('client_type_id', $selected->client_type_id ?? '') === (string) $type->id)>{{ $type->name }}</option>@endforeach
                        </select>
                        <p id="customer-type-help" class="customer-field__help">Para mayoreo, elige el tipo con la tarifa correspondiente.</p>
                        @error('client_type_id')<p id="customer-type-error" class="customer-field__error">{{ $message }}</p>@enderror
                    </div>
                    <div class="customer-catalog-access">
                        <input type="hidden" name="catalog_enabled" value="0">
                        <label class="customer-check" for="customer-catalog-enabled">
                            <input id="customer-catalog-enabled" name="catalog_enabled" type="checkbox" value="1" x-model="catalogEnabled" @checked(old('catalog_enabled', $enabled)) aria-describedby="customer-catalog-help">
                            <span><strong>Habilitar su tarifa en el catálogo</strong><small>El cliente verá los precios de su tipo al iniciar sesión.</small></span>
                        </label>
                        <p id="customer-catalog-help" class="customer-access-help">Debe usar el correo registrado y verificarlo. Desmarca esta opción para retirar el acceso a su tarifa.</p>
                    </div>
                </fieldset>
            </div>
            <footer class="customer-form__footer">
                <p><span aria-hidden="true">*</span> Campos obligatorios</p>
                <div class="customer-form__actions">
                    @if($selected)<a class="pc-button" href="{{ route('customers.admin.index') }}">Cancelar edición</a>@endif
                    <button type="submit" class="pc-button pc-primary">{{ $selected ? 'Guardar cambios' : 'Guardar cliente' }}</button>
                </div>
            </footer>
        </form>
    </section>

    <section class="customer-card" aria-labelledby="customer-list-title">
        <header class="customer-card__heading customer-list-heading"><div><h2 id="customer-list-title">Clientes registrados</h2><p>{{ $clients->total() }} {{ $clients->total() === 1 ? 'cliente' : 'clientes' }}</p></div></header>
        <form method="GET" class="customer-search" role="search" aria-label="Buscar clientes">
            <label for="customer-search">Buscar cliente<input id="customer-search" class="admin-input" type="search" name="q" maxlength="100" placeholder="Nombre, teléfono o correo" value="{{ request('q') }}"></label>
            <button type="submit" class="pc-button">Buscar</button>
            @if(request()->filled('q'))<a class="pc-button" href="{{ route('customers.admin.index') }}">Limpiar</a>@endif
        </form>
        <div class="customer-table-scroll" role="region" aria-label="Clientes registrados, tabla desplazable" tabindex="0"><table class="customer-table" data-mobile-cards="off"><caption class="sr-only">Datos de contacto, tipo de cliente y acceso a tarifas</caption><thead><tr><th scope="col">Cliente</th><th scope="col">Contacto</th><th scope="col">Tipo</th><th scope="col">Su tarifa en catálogo</th><th scope="col">Acciones</th></tr></thead><tbody>
        @forelse($clients as $client)
            @php($validGrant = $client->email_hash && $client->active && (int) $client->approved_type === (int) $client->client_type_id && hash_equals($client->email_hash, app(\App\Services\PublicCatalog\CustomerCatalogAccess::class)->emailHash($client->email ?? '')))
            <tr><th scope="row">{{ $client->name }}@if(!$client->active)<small>Inactivo</small>@endif</th><td>{{ $client->email ?: 'Sin correo' }}<small>{{ $client->phone }}</small></td><td>{{ $client->type_name }}</td><td><span class="customer-status {{ $validGrant ? 'customer-status--enabled' : '' }}">{{ $validGrant ? 'Habilitada' : ($client->email_hash ? 'Revisar habilitación' : 'Sin habilitar') }}</span></td><td><a class="pc-button" href="{{ route('customers.admin.index', ['edit' => $client->id]) }}">Editar<span class="sr-only"> {{ $client->name }}</span></a></td></tr>
        @empty<tr><td colspan="5" class="customer-empty">No hay clientes que coincidan con la búsqueda.</td></tr>@endforelse
        </tbody></table></div>
        <div class="customer-pagination">{{ $clients->links() }}</div>
    </section>
</div>
@endsection
