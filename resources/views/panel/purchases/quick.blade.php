@extends('templates.adminlte')
@section('main-content')
    <section class="catalog-page purchase-quick" x-data="purchaseQuickCapture()" x-cloak>
        <script type="application/json" data-capture-config>{!! json_encode($captureConfig, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
        <x-panel.page-header title="Captura rápida de compras"
            context="Al registrar la compra se confirma la revisión física y se ingresa el inventario en la ubicación destino."><x-slot:breadcrumb>INVENTARIO / COMPRAS</x-slot:breadcrumb><x-slot:actions><a class="pc-button"
                    href="{{ route('purchases.index') }}">Volver a compras</a><button type="button" class="pc-button"
                    @click="newDraft()" :disabled="locked">Nueva captura</button></x-slot:actions></x-panel.page-header>
        <p role="alert" x-show="error" x-text="error"></p>
        <p role="status" x-show="notice" x-text="notice"></p>
        <section class="admin-section" x-show="recovery">
            <h2>Hay una captura en este navegador</h2>
            <p>Se conserva por organización y usuario. Recupera también las operaciones que quedaron sin respuesta.</p>
            <button type="button" class="pc-button" @click="recoverLocal()">Recuperar copia local</button><button
                type="button" class="pc-button" @click="recovery=null">Continuar sin recuperarla</button>
        </section>
        <details class="admin-section" :open="conflict">
            <summary>Borradores de mi cuenta <span x-text="'('+recent.length+')'"></span></summary>
            <ul><template x-for="draft in recent" :key="draft.id">
                    <li><button type="button" class="pc-button" :disabled="locked" @click="openDraft(draft.id)"
                            x-text="(draft.payload.supplier_name||'Proveedor pendiente')+' · '+draft.updated_at"></button>
                    </li>
                </template></ul>
            <p x-show="!recent.length">No hay borradores anteriores.</p><button type="button" class="pc-button"
                x-show="moreDrafts" @click="olderDrafts()">Ver borradores anteriores</button>
        </details>
        <section class="admin-section" x-show="conflict">
            <h2>Hay otra versión guardada</h2>
            <p>Tu captura permanece intacta. Consulta el servidor antes de decidir.</p><button type="button"
                class="pc-button" @click="compareServer()">Consultar versión guardada</button><template x-if="remote">
                <div>
                    <h3>Versión del servidor</h3>
                    <p x-text="remote.payload.supplier_name||'Proveedor pendiente'"></p>
                    <ul><template x-for="line in remote.payload.items" :key="line.key">
                            <li
                                x-text="line.name+' · '+line.presentation+' · '+(line.quantity??'Sin cantidad')+' · '+(line.unit_cost??'Sin costo')">
                            </li>
                        </template></ul><button type="button" class="pc-button" @click="useRemote()">Usar la versión del
                        servidor</button><button type="button" class="pc-button" @click="keepCopy()">Conservar mi captura y
                        revisarla</button>
                </div>
            </template>
        </section>
        <nav class="quick-tabs" aria-label="Método de captura"><button type="button" :aria-pressed="mode === 'manual'"
                @click="mode='manual'">Capturar renglones</button><button type="button" disabled aria-pressed="false"
                class="cursor-not-allowed opacity-50">Pegar datos</button><button type="button" disabled aria-pressed="false"
                class="cursor-not-allowed opacity-50">Escanear documento</button></nav>
        <template x-if="productCreate">
            <section class="admin-section" aria-labelledby="quick-product-title">
                <h2 id="quick-product-title">Crear producto sin salir de la captura</h2>
                <p>Se creará el producto con su presentación. Las cantidades y costos del renglón se conservan.</p>
                <p role="alert" x-show="productError" x-text="productError"></p>
                <p role="status" x-show="productPending&&!busy">La respuesta quedó pendiente. Reintenta para recuperar el
                    mismo producto.</p>
                <form @submit.prevent="createProduct()">
                    <fieldset :disabled="busy || !!productPending">
                        <div class="quick-general">
                            <label>Nombre del producto *<input x-ref="productName" class="admin-input"
                                    x-model="productCreate.name" required maxlength="255"></label>
                            <label>Tipo de producto *<select class="admin-input" x-model="productCreate.product_role_id"
                                    required>
                                    <option value="">Seleccionar tipo</option><template
                                        x-for="role in config.product_roles" :key="role.id">
                                        <option :value="role.id" x-text="role.name"></option>
                                    </template>
                                </select></label>
                            <label>Presentación *<input class="admin-input" x-model="productCreate.presentation" required
                                    maxlength="255" placeholder="Por ejemplo: Paquete de 10"></label>
                            <label>Unidad de inventario *<input class="admin-input" x-model="productCreate.unit" required
                                    maxlength="100" placeholder="Por ejemplo: paquete"></label>
                            <label>SKU (opcional)<input class="admin-input" x-model="productCreate.sku" maxlength="255"
                                    placeholder="Se genera si lo dejas vacío"></label>

                        </div </fieldset>
                        <button type="submit" class="pc-button pc-primary" :disabled="busy"
                            x-text="busy?'Creando…':productPending?'Reintentar misma alta':'Crear y seleccionar producto'"></button>
                        <button type="button" class="pc-button" @click="closeProductCreate()"
                            :disabled="busy || !!productPending">Cancelar</button>
                </form>
            </section>
        </template>
        <fieldset :disabled="locked">
            <section class="admin-section quick-general"><label>Fecha del documento *<input class="admin-input"
                        type="date" x-model="payload.purchase_date" @input="changed()"></label><label>Proveedor<input
                        class="admin-input" role="combobox" aria-controls="quick-suppliers" aria-autocomplete="list"
                        :aria-expanded="supplierOptions.length > 0" x-model="payload.supplier_name"
                        @input="changed();supplierSearch.schedule(payload.supplier_name)"
                        @keydown.escape="supplierOptions=[]" list="quick-suppliers" maxlength="255" autocomplete="off"
                        placeholder="Sin identificar"><datalist id="quick-suppliers"><template
                            x-for="name in supplierOptions" :key="name">
                            <option :value="name"></option>
                        </template></datalist></label><label>Ubicación destino *<select class="admin-input"
                        x-model="payload.warehouse_location_id" @change="changed()">
                        <option value="">Sin destino asignado</option><template x-for="place in config.locations"
                            :key="place.id">
                            <option :value="place.id" x-text="place.name"></option>
                        </template>
                    </select></label></section>
            <section class="admin-section" x-show="mode==='paste'">
                <h2>Pegar desde Excel, CSV o texto</h2>
                <p>Incluye encabezados: Descripción, Presentación, Cantidad, Costo unitario, Importe. Se admiten
                    tabulaciones, comas o punto y coma. Los campos vacíos conservan su estado pendiente.</p><label>Contenido
                    para revisar
                    <textarea class="admin-input" rows="5" x-model="paste"
                        placeholder="Descripción&#9;Presentación&#9;Cantidad&#9;Costo unitario&#9;Importe"></textarea>
                </label><button type="button" class="pc-button" @click="preparePaste()">Previsualizar
                    datos</button><button type="button" class="pc-button" @click="matchPreview()"
                    :disabled="!preview.length">Buscar coincidencias no pirotécnicas</button>
            </section>
            <section class="admin-section" x-show="mode==='scan'">
                <h2>Documento original</h2>
                <p>Fotografía o adjunta un documento. El original se conserva en almacenamiento privado,
                    asociado al borrador y después a la compra.</p><label>Fotografía o documento (máximo 10 MB)<input
                        class="admin-input" type="file" accept="image/jpeg,image/png,image/webp,application/pdf"
                        @change="attach($event.target.files[0])" :disabled="hasDocument"></label><label>Usar cámara<input
                        class="admin-input" type="file" accept="image/*" capture="environment"
                        @change="attach($event.target.files[0])" :disabled="hasDocument"></label>
                <p x-show="!config.vision">El proveedor de visión existente no está habilitado para compras. Puedes
                    adjuntar el original y usar captura manual o pegado.</p>
                <p x-show="config.vision">Al extraer se enviará el archivo al servicio de visión ya configurado por la
                    organización. La respuesta será una propuesta para revisar; no autoriza ninguna compra.</p><button
                    type="button" class="pc-button" @click="extract()"
                    :disabled="!hasDocument || !config.vision">Extraer
                    y revisar información</button>
            </section>
            <section class="admin-section quick-review" x-show="preview.length||mode==='scan'&&hasDocument">
                <div><template x-if="hasDocument">
                        <div><a class="pc-button"
                                :href="'/inventory/operations/purchase-capture/drafts/' + id + '/document'"
                                target="_blank" rel="noopener noreferrer">Abrir original privado</a><template
                                x-if="fileMime?.startsWith('image/')"><img class="quick-original"
                                    :src="'/inventory/operations/purchase-capture/drafts/' + id + '/document'"
                                    alt="Documento original de la compra para comparar con la extracción"></template><template
                                x-if="fileMime==='application/pdf'"><iframe class="quick-original"
                                    :src="'/inventory/operations/purchase-capture/drafts/' + id + '/document'"
                                    title="Documento PDF original"></iframe></template></div>
                    </template></div>
                <div>
                    <h2>Revisión antes de incorporar</h2>
                    <p>Selecciona una presentación inequívoca y confirma cada renglón. Los conceptos no se fusionan ni se
                        guardan como compra automáticamente.</p>
                    <ul><template x-for="warning in warnings">
                            <li x-text="warning"></li>
                        </template></ul><template x-for="line in preview" :key="line.key">
                        <article class="quick-preview-line"><strong
                                x-text="line.source_description||line.name"></strong><span class="quick-match"
                                x-text="line.status==='identified'?'Identificado':line.status==='review'?'Requiere revisión':'Sin coincidencia'"></span><label>Buscar
                                en catálogo<input class="admin-input" x-model="line.name"
                                    @input.debounce.250ms="previewQuery(line)"></label><label>Presentación
                                seleccionada<select class="admin-input" x-model="line.presentation_id"
                                    @change="selectPreview(line)">
                                    <option value="">Seleccionar coincidencia</option><template
                                        x-for="candidate in (line.candidates||[])" :key="candidate.id">
                                        <option :value="candidate.id"
                                            x-text="candidate.name+' · '+candidate.presentation+' · '+candidate.sku">
                                        </option>
                                    </template>
                                </select></label><button type="button" class="pc-button"
                                x-show="config.can_create_product&&!line.presentation_id"
                                @click="openProductCreate(line,true)">Crear producto</button>
                            <div class="quick-preview-values"><label>Cantidad<input class="admin-input"
                                        inputmode="decimal" x-model="line.quantity"></label><label>Costo unitario<input
                                        class="admin-input" inputmode="decimal"
                                        x-model="line.unit_cost"></label><label>Importe<input class="admin-input"
                                        inputmode="decimal" x-model="line.amount"></label></div><label
                                class="quick-check"><input type="checkbox" x-model="line.reviewed">Comparé el original,
                                la cantidad, la presentación y los importes.</label>
                        </article>
                    </template><button type="button" class="pc-button" @click="applyPreview()"
                        :disabled="!preview.length">Incorporar renglones revisados a la captura</button>
                </div>
            </section>
            <section class="admin-section" x-show="mode==='manual'">
                <div class="quick-heading">
                    <h2>Conceptos</h2><button type="button" class="pc-button" @click="addLine()">Agregar
                        concepto</button>
                </div>
                <div class="quick-table-scroll">
                    <table class="quick-table">
                        <thead>
                            <tr>
                                <th>Producto o material</th>
                                <th>Presentación</th>
                                <th>Cantidad</th>
                                <th>Costo unitario MXN</th>
                                <th>Importe MXN</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody><template x-for="line in payload.items" :key="line.key">
                                <tr data-capture-row :data-line-key="line.key">
                                    <td data-label="Producto">
                                        <div class="quick-combobox"
                                            @focusout="if(!$el.contains($event.relatedTarget))line.open=false"><label
                                                class="sr-only" :for="'lookup-' + line.key">Producto o
                                                material</label><input class="admin-input" :id="'lookup-' + line.key"
                                                role="combobox" aria-autocomplete="list" :aria-expanded="!!line.open"
                                                :aria-controls="'matches-' + line.key"
                                                :aria-activedescendant="line.open && (line.active ?? -1) >= 0 ? 'match-' + line.key + '-' + line
                                                    .active : null"
                                                x-model="line.name" @input="productSearch(line)"
                                                @keydown="productKey($event,line)" autocomplete="off"
                                                placeholder="Nombre, alias, SKU o código" maxlength="150">
                                            <div class="quick-matches" role="listbox" :id="'matches-' + line.key"
                                                x-show="line.open"><template
                                                    x-for="(candidate,index) in (line.matches||[])"
                                                    :key="candidate.id"><button type="button" role="option"
                                                        tabindex="-1" :id="'match-' + line.key + '-' + index"
                                                        :aria-selected="line.active === index" @pointerdown.prevent
                                                        @click="selectProduct($event,line,candidate)"><strong
                                                            x-text="candidate.name+' · '+candidate.presentation"></strong><small
                                                            x-text="candidate.sku+' · '+candidate.unit"></small><small
                                                            x-text="candidate.equivalence"></small></button></template><span
                                                    x-show="!line.matches?.length">Sin coincidencias no pirotécnicas</span>
                                            </div>
                                        </div><small x-show="line.source_description"
                                            x-text="'Original: '+line.source_description"></small><small role="status"
                                            x-show="line.searching">Buscando…</small><button type="button"
                                            class="pc-button"
                                            x-show="config.can_create_product&&!line.presentation_id&&line.name?.trim()"
                                            @click="openProductCreate(line)">Crear producto</button><small
                                            x-show="!config.can_create_product&&!line.presentation_id&&line.name?.trim()">Solicita
                                            el alta a una persona con permisos de catálogo y clasificación.</small>
                                    </td>
                                    <td data-label="Presentación"><span
                                            x-text="line.presentation||'Pendiente'"></span><small
                                            x-text="line.equivalence"></small></td>
                                    <td data-label="Cantidad"><input data-field="quantity" class="admin-input"
                                            inputmode="decimal" :aria-label="'Cantidad de ' + (line.name || 'concepto')"
                                            x-model="line.quantity" @input="changed()" @focus="$el.select()"
                                            @keydown.enter.prevent="focusField($event,'unit_cost')"
                                            placeholder="Sin dato"></td>
                                    <td data-label="Costo unitario"><input data-field="unit_cost"
                                            :placeholder="derivedUnitCost(line) || 'Sin dato'" class="admin-input"
                                            inputmode="decimal" :aria-label="'Costo de ' + (line.name || 'concepto')"
                                            x-model="line.unit_cost" @input="changed()" @focus="$el.select()"
                                            @keydown.enter="finishLine($event,line)"><small
                                            x-show="derivedUnitCost(line)!==null"
                                            x-text="'Costo calculado desde el importe: $'+derivedUnitCost(line)"></small>
                                    </td>
                                    <td data-label="Importe"><input class="admin-input" inputmode="decimal"
                                            :aria-label="'Importe de ' + (line.name || 'concepto')" x-model="line.amount"
                                            @input="changed()" @focus="$el.select()"
                                            @keydown.enter="finishLine($event,line)" :placeholder="lineAmount(line)"></td>
                                    <td data-label="Acciones"><button type="button" class="pc-button"
                                            @click="removeLine(line.key)"
                                            :aria-label="'Quitar ' + (line.name || 'concepto')">Quitar</button></td>
                                </tr>
                            </template></tbody>
                    </table>
                </div>
            </section>
            <details class="admin-section">
                <summary>Información adicional</summary><label>Fecha esperada de recepción<input class="admin-input"
                        type="date" x-model="payload.expected_date" @input="changed()"></label><label>Observaciones
                    <textarea class="admin-input" x-model="payload.notes" @input="changed()" maxlength="2000" rows="3"></textarea>
                </label>
            </details>
            <section class="admin-section">
                <h2>Resumen financiero</h2>
                <dl class="quick-summary">
                    <div>
                        <dt>Subtotal conocido</dt>
                        <dd x-text="money(summary.known)"></dd>
                    </div>
                    <div>
                        <dt>Conceptos con importe pendiente</dt>
                        <dd x-text="summary.pending"></dd>
                    </div>
                    <div>
                        <dt>Impuestos MXN</dt>
                        <dd><label><span class="sr-only">Impuestos, cero explícito permitido</span><input
                                    class="admin-input" inputmode="decimal" x-model="payload.tax" @input="changed()"
                                    placeholder="Sin dato"></label></dd>
                    </div>
                    <div>
                        <dt>Total <span x-show="summary.total===null">incompleto</span></dt>
                        <dd x-text="summary.total===null?'Faltan datos':money(summary.total)"></dd>
                    </div>
                </dl><label class="quick-check"><input type="checkbox" x-model="reviewConfirmed">Revisé datos,
                    presentaciones, cantidades e importes. Al registrar la compra confirmo la revisión física y su entrada en la ubicación destino. El pago se registra por separado.</label>
            </section>
        </fieldset>
        <footer class="quick-save-bar"><span role="status"
                x-text="busy?'Procesando…':saving?'Guardando borrador…':saveState"></span><button type="button"
                class="pc-button" @click="saveDraft()" :disabled="saving || busy || conflict || confirmPending"
                x-text="pending?'Reintentar guardado pendiente':'Guardar borrador'"></button><button type="button"
                class="pc-button pc-primary" @click="confirmPurchase()"
                :disabled="saving || busy || conflict || !!productCreate || !reviewConfirmed"
                x-text="confirmPending?'Recuperar mismo registro':'Registrar compra e ingresar inventario'"></button></footer>
    </section>
@endsection
