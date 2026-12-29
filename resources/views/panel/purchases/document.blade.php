@extends('templates.adminlte')
@section('main-content')
    <div class="catalog-page purchase-workspace" data-purchase-workspace
        data-mode="{{ request('import') === 'pdf' && $recordAction === 'create' ? 'import' : $recordAction }}"
        data-record="{{ $recordId }}" data-base="{{ url('/inventory/operations') }}" data-csrf="{{ csrf_token() }}"
        x-data="purchaseWorkspace()">
        <script type="application/json" data-purchase-config>{!! json_encode(['permissions'=>$permissions,'catalogs'=>$catalogs,'today'=>now('America/Mexico_City')->toDateString()], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!}</script>
        <x-panel.page-header context="Al registrar una compra se confirma la revisión física y se ingresa el inventario en la ubicación destino."><x-slot:title><span x-text="pageTitle"></span></x-slot:title><x-slot:breadcrumb>INVENTARIO / <a
                    href="{{ route('purchases.index') }}" @click.prevent="leave('/panel/purchases')">COMPRAS</a></x-slot:breadcrumb><x-slot:actions><a class="pc-button" href="{{ route('purchases.index') }}"
                    @click.prevent="leave('/panel/purchases')">Volver al listado</a><a class="pc-button"
                    :hidden="!editableExisting" :href="'/panel/purchases/' + recordId + '/edit'">Editar documento</a><button
                    type="button" class="pc-button" :hidden="!receivable" @click="openReceipt()">Registrar recepción
                    física</button></x-slot:actions></x-panel.page-header>
        <a class="pc-button" href="{{ route('purchases.quick-capture') }}" :hidden="mode !== 'create'">Captura rápida ·
            productos</a>
        <p role="status" x-text="busy?'Procesando…':status"></p>
        <p role="alert" x-text="error"></p>
        <p :hidden="!pending" role="status">Hay una operación sin respuesta confirmada. Reintenta la misma operación
            antes de salir.</p>
        <button type="button" class="pc-button" :hidden="!error || !!pending || !recordId" :disabled="busy"
            @click="run(async()=>setRecord(await api('purchases/'+recordId)))">Reintentar consulta del documento</button>
        <p class="admin-notice" :hidden="!purchase && !document"><x-panel.status-indicator
                x-text="purchase?(states[purchase.status]||purchase.status):'Documento en revisión'" /> <span
                x-text="purchase?(isCurrent(purchase)?'Compra operativa':'Registro histórico · importes sin verificar'):'La extracción no registra una recepción.'"></span>
        </p>
        <p :hidden="!purchase?.has_capture_document"><a class="pc-button"
                :href="'/inventory/operations/purchase-capture/purchases/' + recordId + '/document'" target="_blank"
                rel="noopener noreferrer">Consultar original de captura rápida</a></p>
        <p class="admin-notice" :hidden="!purchase || isCurrent(purchase)">Registro histórico de solo lectura. Se conservan
            sus conceptos y valores originales; los ceros almacenados no acreditan importes documentales conocidos.</p>
        <p class="admin-notice" :hidden="!financialMismatch">El subtotal almacenado no coincide con los conceptos
            disponibles. No se recalcula ni corrige automáticamente.</p>
        <template x-if="mode==='import'">
            <div>
                <x-panel.form-wizard :steps="['Documento', 'Revisión de información', 'Inconsistencias', 'Confirmación de compra']" />
                <section :hidden="step !== 0" class="admin-section">
                    <h2>1. Seleccionar documento</h2>
                    <p>Presupuesto o nota de venta con texto seleccionable, máximo 5 MB. Otros formatos, escaneos o
                        documentos protegidos requieren revisión externa; no se inventan datos.</p><label
                        class="pc-filter"><span>Archivo PDF</span><input type="file" accept="application/pdf,.pdf"
                            @change="chooseFile($event.target.files[0])" :disabled="busy || !!pending"></label><span
                        x-text="file?.name||'Sin documento seleccionado'"></span>
                </section>
                <p class="admin-notice" x-show="document?.document_type"
                    x-text="'Documento de origen: '+(document?.document_type||'')+(document?.document_number?' #'+document.document_number:'')">
                </p>
                <section :hidden="!document || step !== 2" class="admin-section">
                    <h2>3. Validar inconsistencias</h2>
                    <p>El PDF se leyó correctamente. Indica el proveedor y vincula cada concepto con su producto del
                        catálogo. Si no existe, puedes crearlo desde el buscador.</p>
                    <ul><template x-for="issue in documentIssueRows" :key="issue.key">
                            <li class="text-warning"><span x-text="issue.message"></span> <button type="button"
                                    class="pc-button" @click="resolveDocumentIssue(issue)" :disabled="locked"
                                    :aria-label="'Revisar: ' + issue.message">Revisar</button></li>
                        </template></ul>
                    <p :hidden="documentIssues.length > 0">Los datos obligatorios y las asociaciones de catálogo están
                        completos.</p>
                    <p>Varios conceptos pueden vincularse al mismo producto si comparten existencias. Se conservan por
                        separado sus descripciones, cantidades y costos; el inventario se ingresa al registrar la compra.</p>
                    <ul><template x-for="group in sharedDocumentProducts" :key="group.productId">
                            <li
                                x-text="group.name+': comparte existencias entre los conceptos '+group.concepts.map(c=>c.index+1).join(', ')+'.'">
                            </li>
                        </template></ul>
                    <ul><template x-for="warning in (document?.warnings||[])">
                            <li x-text="warning"></li>
                        </template></ul>
                    <p>Impuestos del documento: <strong>No desglosados</strong>. El servicio existente registra cero
                        impuestos adicionales, conservando el total extraído; no es un IVA identificado en el PDF.</p><label
                        class="admin-check"><input type="checkbox" x-model="taxReviewed">Confirmo que revisé los importes y
                        el tratamiento administrativo de impuestos sin desglose.</label>
                </section>
                <p class="admin-notice" :hidden="!document?.purchase_id">Este mismo PDF ya está relacionado con una compra.
                    No se registrará otra.<a class="pc-button" :href="'/panel/purchases/' + document?.purchase_id">Abrir
                        compra existente</a></p>
            </div>
        </template>
        <form @submit.prevent="mode==='import'?nextStep():saveDocument()" novalidate>
            <fieldset :disabled="locked" :hidden="mode === 'import' && (!document || ![1, 3].includes(step))">
                <section class="admin-section">
                    <h2>Información general del documento</h2>
                    <div class="admin-form-grid">
                        <label class="pc-filter"><span>Fecha del documento *</span><input type="date"
                                x-model="form.purchase_date" :readonly="readOnly || mode === 'import'" required></label>
                        <label class="pc-filter"><span
                                x-text="mode==='import'?'Proveedor *':'Proveedor (opcional)'"></span><input
                                x-ref="supplierInput" x-model="form.supplier_name" maxlength="255" :readonly="readOnly"
                                placeholder="Sin identificar"></label>
                        <label class="pc-filter"><span>Fecha esperada (opcional)</span><input type="date"
                                x-model="form.expected_date" :readonly="readOnly || mode === 'import'"></label>
                        <label class="pc-filter" :hidden="readOnly || hasReceipts || mode === 'create' || mode === 'import'"><span>Estado administrativo al
                                guardar</span><select x-model="form.status">
                                <option value="draft">Borrador</option>
                                <option value="ordered">Pendiente de recepción</option>
                            </select></label>
                        <label class="pc-filter"><span>Ubicación destino *</span><select
                                x-model="form.warehouse_location_id" :disabled="readOnly || hasReceipts">
                                <option value="">Sin destino asignado</option><template x-for="l in locations"
                                    :key="l.id">
                                    <option :value="l.id" x-text="l.name"></option>
                                </template>
                            </select></label>
                    </div>
                </section>
                <section class="admin-section">
                    <div class="admin-section-heading">
                        <h2>Conceptos</h2><button type="button" class="pc-button" :hidden="itemsLocked || mode === 'import'"
                            @click="addLine()">Agregar concepto</button>
                    </div>
                    <p :hidden="!hasReceipts" class="admin-notice">La compra tiene recepciones: conceptos, cantidades,
                        costos, destino y estado se conservan. Las cantidades recibidas son evidencia independiente.</p>
                    <x-panel.data-table label="Conceptos del documento">
                        <thead>
                            <tr>
                                @foreach (['Producto o material', 'Cantidad', 'Costo unitario MXN', 'Importe MXN', 'Recibido', 'Acciones'] as $label)
                                    <th scope="col">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody><template x-for="(line,index) in form.items" :key="line.key">
                                <tr :data-purchase-line="index">
                                    <td data-label="Producto"><template x-if="mode==='import'">
                                            <div :inert="readOnly || locked" x-init="mountProduct($el, line, index)" class="purchase-match">
                                            </div>
                                        </template><template x-if="mode!=='import'&&itemsLocked"><span
                                                x-text="line.product_name||productName(line.product_id)"></span></template><template
                                            x-if="mode!=='import'&&!itemsLocked"><label class="sr-only"
                                                :for="'product-' + line.key">Producto del concepto</label></template><select
                                            x-show="mode!=='import'&&!itemsLocked" :id="'product-' + line.key"
                                            x-model="line.product_id" class="admin-input">
                                            <option value="">Selecciona producto</option><template
                                                x-for="p in products" :key="p.id">
                                                <option :value="p.id" x-text="p.name"></option>
                                            </template>
                                        </select><small
                                            x-text="mode==='import'?line.description:(line.source_description|| (line.source?'Origen histórico: '+line.source:''))"></small>
                                    </td>
                                    <td data-label="Cantidad"><input class="admin-input admin-number" type="number"
                                            min="0.001" step="0.001" x-model="line.quantity"
                                            :readonly="itemsLocked || mode === 'import'"
                                            :aria-label="'Cantidad concepto ' + (index + 1)" placeholder="Sin dato"></td>
                                    <td data-label="Costo unitario"><input class="admin-input admin-number"
                                            type="number" min="0" step="0.01" x-model="line.unit_cost"
                                            :readonly="itemsLocked || mode === 'import'"
                                            :aria-label="'Costo unitario concepto ' + (index + 1)" placeholder="Sin dato">
                                    </td>
                                    <td data-label="Importe" x-text="lineAmount(line)"></td>
                                    <td data-label="Recibido" x-text="line.received_quantity??'Sin constancia'"></td>
                                    <td data-label="Acciones"><button type="button" class="pc-button"
                                            :hidden="itemsLocked || mode === 'import'" @click="removeLine(index)"
                                            :aria-label="'Quitar concepto ' + (index + 1)">Quitar</button><span
                                            :hidden="!itemsLocked && mode !== 'import'">—</span></td>
                                </tr>
                            </template></tbody>
                    </x-panel.data-table>
                    <x-panel.empty-state x-show="!form.items.length" message="No hay conceptos capturados." />
                </section>
                <section class="admin-section purchase-financial">
                    <h2>Resumen financiero y observaciones</h2>
                    <p :hidden="!purchase || isCurrent(purchase)">Importes históricos almacenados, sin validar contra el
                        documento original.</p>
                    <dl class="admin-financial-summary">
                        <div>
                            <dt>Subtotal</dt>
                            <dd x-text="displaySubtotal"></dd>
                        </div>
                        <div>
                            <dt>Impuestos</dt>
                            <dd x-show="readOnly||mode==='import'"
                                x-text="mode==='import'?'No desglosados':money(form.tax)"></dd><label
                                x-show="!readOnly&&mode!=='import'" class="pc-filter"><span class="sr-only">Impuestos en
                                    MXN, cero explícito permitido</span><input type="number" class="admin-input"
                                    x-model="form.tax" min="0" step="0.01" placeholder="Sin dato"></label>
                        </div>
                        <div>
                            <dt>Total MXN</dt>
                            <dd x-text="displayTotal"></dd>
                        </div>
                    </dl>
                    <label class="pc-filter"><span>Observaciones</span>
                        <textarea x-model="form.notes" :readonly="readOnly" :maxlength="mode === 'import' ? 1500 : 2000" rows="3"></textarea>
                    </label>
                    <details :hidden="!purchase">
                        <summary>Constancias y datos del documento</summary>
                        <p
                            x-text="'Referencia: '+(purchase?.reference||'Sin dato')+' · Método de pago heredado: '+(purchase?.payment_method||'Sin dato')">
                        </p>
                        <p
                            x-text="'Descuento heredado: '+(purchase?.discount_rate??'Sin dato')+' · IVA heredado: '+(purchase?.iva_rate??'Sin dato')">
                        </p>
                        <p x-text="'Recepciones físicas registradas: '+receipts.length"></p><template
                            x-for="r in receipts" :key="r.id">
                            <p
                                x-text="'#'+r.id+' · '+r.received_at+' · ubicación #'+r.warehouse_location_id+' · operador #'+r.received_by">
                            </p>
                        </template>
                    </details>
                </section>
            </fieldset>
            <footer class="admin-save-bar" :hidden="readOnly && mode !== 'import'"><span
                    x-text="pending?'Conservamos la misma operación para recuperar el resultado.':dirty?'Cambios sin guardar':'Sin cambios pendientes'"></span>
                <div class="iw-row-controls"><button type="button" class="pc-button"
                        :hidden="mode !== 'import' || step === 0" @click="wizardGo(step-1)"
                        :disabled="busy || !!pending">Atrás</button><button type="submit" class="pc-button pc-primary"
                        :disabled="busy || (mode === 'import' && !!document?.purchase_id)"
                        x-text="pending?'Reintentar misma operación':mode==='import'?['Leer documento','Validar información','Continuar a confirmación','Registrar compra e ingresar inventario'][step]:(mode==='create'?'Registrar compra e ingresar inventario':'Guardar documento')"></button>
                </div>
            </footer>
        </form>
        <dialog x-ref="receiptDialog" aria-labelledby="receipt-heading" @cancel.prevent="closeReceipt()"
            class="admin-dialog">
            <h2 id="receipt-heading">Confirmar recepción física</h2>
            <p>Esta acción registra movimientos de inventario. Captura las cantidades que verificaste físicamente; los
                conceptos sin cantidad no se reciben.</p>
            <fieldset :disabled="busy || !!pending"><label class="pc-filter"><span>Ubicación de recepción *</span><select
                        x-model="receipt.location_id">
                        <option value="">Selecciona</option><template x-for="l in locations"
                            :key="l.id">
                            <option :value="l.id" x-text="l.name"></option>
                        </template>
                    </select></label><x-panel.data-table label="Cantidades verificadas para recepción">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th>Pendiente</th>
                            <th>Recibir</th>
                        </tr>
                    </thead>
                    <tbody><template x-for="(item,index) in receipt.items" :key="item.id">
                            <tr>
                                <td data-label="Producto"><span x-text="item.product_name"></span><small
                                        x-show="item.source_description" x-text="item.source_description"></small></td>
                                <td data-label="Pendiente" x-text="item.remaining"></td>
                                <td data-label="Recibir"><input class="admin-input" type="number" min="0"
                                        step="0.001" x-model="item.quantity" :max="item.remaining"
                                        :aria-label="'Cantidad recibida concepto ' + (index + 1)" placeholder="Sin recibir">
                                </td>
                            </tr>
                        </template></tbody>
                </x-panel.data-table><label class="pc-filter"><span>Observaciones de recepción</span>
                    <textarea x-model="receipt.notes" maxlength="2000"></textarea>
                </label><label class="admin-check"><input type="checkbox" x-model="receipt.confirmed">Confirmo que
                    verifiqué físicamente estas cantidades.</label></fieldset>
            <p role="alert" x-text="error"></p>
            <div class="iw-row-controls"><button type="button" class="pc-button" @click="closeReceipt()"
                    :disabled="busy || !!pending">Cerrar</button><button type="button" class="pc-button pc-primary"
                    @click="receive()" :disabled="busy"
                    x-text="pending?'Reintentar misma recepción':'Confirmar recepción física'"></button></div>
        </dialog>
    </div>
@endsection
