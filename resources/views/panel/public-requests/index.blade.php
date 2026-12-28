@extends('templates.adminlte')
@section('main-content')
    <section class="catalog-page request-workspace" x-data="publicRequestWorkspace(@js(auth()->id()))" data-workflow-csrf="{{ csrf_token() }}"
        :data-accessible="accessible" :aria-busy="busy" @beforeunload.window="guardLeave($event)" @delivery-dirty="deliveryDirty=$event.detail" @collaboration-dirty="collaborationDirty=$event.detail">
        <x-panel.page-header title="Solicitudes del catálogo"
            context="Atiende las solicitudes; la recepción todavía no confirma una venta."><x-slot:breadcrumb>COMERCIAL /
                SOLICITUDES</x-slot:breadcrumb><x-slot:actions><button class="pc-button" type="button"
                    @click="toggleAccessibility()" :aria-pressed="accessible">Aa · Accesibilidad</button><a href="/cashier"
                    class="pc-button">Volver al punto de venta</a></x-slot:actions></x-panel.page-header>
        <div class="rq-feedback" aria-live="polite" aria-atomic="true">
            <p role="status" x-text="busy?'Actualizando…':message"></p>
            <p role="alert" x-show="error" x-text="error"></p><button class="pc-button" type="button" x-show="error"
                @click="reload()" :disabled="busy">Recargar datos del servidor</button>
        </div>
        <div x-show="!detail">
            <nav class="rq-tabs" aria-label="Bandejas de solicitudes"><template x-for="tab in tabs"
                    :key="tab.key"><button type="button" class="pc-button"
                        :aria-current="filters.group === tab.key ? 'page' : null" @click="setGroup(tab.key)"
                        :disabled="busy"><span x-text="tab.label"></span><strong
                            x-text="inbox?.counts?.[tab.key]??'—'"></strong></button></template></nav>
            <nav class="rq-tabs" aria-label="Agrupar por pago"><template x-for="tab in [{key:'all',label:'Todos los pagos'},{key:'paid',label:'Pagados'},{key:'pending',label:'Pendientes de pago'},{key:'transfer',label:'Por transferencia'},{key:'cash',label:'En efectivo'}]" :key="tab.key"><button class="pc-button" type="button" :aria-current="filters.payment_group===tab.key?'page':null" @click="setPaymentGroup(tab.key)" :disabled="busy"><span x-text="tab.label"></span> <strong x-text="inbox?.payment_counts?.[tab.key]??'—'"></strong></button></template></nav>
            <form @submit.prevent="load(1)"><x-panel.table-toolbar><label class="pc-filter pc-search"><span>Buscar cliente,
                            teléfono o referencia</span><input type="search" x-model="filters.q" maxlength="100"
                            placeholder="Nombre o referencia de solicitud"></label><label
                        class="pc-filter"><span>Estado</span><select x-model="filters.status" @change="load(1)">
                            <option value="">Todos los estados</option><template
                                x-for="(label,key) in inbox?.states||{}" :key="key">
                                <option :value="key" x-text="label"></option>
                            </template>
                        </select></label><label class="rq-check"><input type="checkbox" x-model="filters.mine"
                            @change="load(1)">Mis solicitudes</label><label class="rq-check"><input type="checkbox"
                            x-model="filters.unread" @change="load(1)">Sin leer</label><button class="pc-button"
                        type="submit" :disabled="busy">Buscar</button><button class="pc-button" type="button"
                        @click="clearFilters()" :disabled="busy">Limpiar</button></x-panel.table-toolbar></form>
            <div class="rq-inbox">
                <x-panel.data-table label="Solicitudes del catálogo público">
                    <thead>
                        <tr>
                            <th scope="col">Solicitud / cliente</th>
                            <th scope="col">Recibida</th>
                            <th scope="col">Estado / pago</th>
                            <th scope="col">Responsable</th>
                            <th scope="col">Acción</th>
                        </tr>
                    </thead>
                    <tbody><template x-for="row in inbox?.requests?.data||[]" :key="row.id">
                            <tr>
                                <th scope="row"><span class="rq-unread" x-show="row.unread">● Sin leer</span><a
                                        :href="'#solicitud-' + row.id" class="rq-reference"
                                        x-text="row.reference"></a><small x-text="row.customer_name"></small></th>
                                <td data-label="Recibida"><span x-text="row.submitted.label"></span><small
                                        x-text="row.submitted.relative"></small></td>
                                <td data-label="Estado"><x-panel.status-indicator x-text="row.status_label" /><strong x-text="row.payment_label"></strong><small x-text="({cash:'Efectivo',transfer:'Transferencia',mercadopago:'Mercado Pago'}[row.payment_method]||'Sin método')"></small></td>
                                <td data-label="Responsable" x-text="row.employee_name"></td>
                                <td data-label="Acción"><a class="pc-button" :href="'#solicitud-' + row.id">Abrir
                                        solicitud</a></td>
                            </tr>
                        </template></tbody>
                </x-panel.data-table>
                <x-panel.empty-state x-show="!busy&&!inbox?.requests?.data?.length"
                    message="No hay solicitudes en esta bandeja. Prueba otra bandeja o limpia los filtros." />
            </div>
            <nav class="pc-pagination" aria-label="Paginación de solicitudes"><button class="pc-button"
                    @click="load(page-1)" :disabled="busy || page <= 1">Anterior</button><span
                    x-text="(inbox?.requests?.total??0)+' solicitudes · Página '+page+' de '+(inbox?.requests?.last_page||1)"></span><button
                    class="pc-button" @click="load(page+1)"
                    :disabled="busy || page >= (inbox?.requests?.last_page || 1)">Siguiente</button></nav>
        </div>
        <template x-if="detail">
            <div class="rq-detail">
                <a class="pc-button" :href="'/cashier/solicitudes/' + detail.id + '/colaborar'">Propuestas y conversación
                    con
                    el cliente</a>
                <header class="rq-summary">
                    <div><a class="pc-button" :href="listHash()" @click="confirmBack($event)">← Volver a la bandeja</a>
                        <h2 tabindex="-1" x-ref="detailTitle" x-text="detail.reference"></h2>
                        <p x-text="detail.submitted.label+' · '+detail.submitted.relative"></p>
                    </div>
                    <div><x-panel.status-indicator x-text="detail.status_label" />
                        <p x-text="'Responsable: '+detail.employee_name"></p>
                    </div>
                </header>
                @include('panel.public-requests.partials.deliveries')
                @include('panel.public-requests.partials.conversation')
                <div class="rq-detail-grid">
                    <div>
                        <section class="admin-section">
                            <h2>Información del cliente</h2>
                            <dl class="rq-fields">
                                <div>
                                    <dt>Nombre</dt>
                                    <dd x-text="detail.customer.name"></dd>
                                </div>
                                <div>
                                    <dt>Teléfono</dt>
                                    <dd>
                                        <a :href="generateWhatsAppUrl(detail)" x-text="detail.customer.phone || 'No proporcionado'"
                                            :aria-label="'Escribir por WhatsApp a ' + detail.customer.name"
                                            target="_blank" rel="noopener noreferrer"></a>
                                    </dd>
                                </div>
                                <div>
                                    <dt>Correo</dt>
                                    <dd x-text="detail.customer.email||'No proporcionado'"></dd>
                                </div>
                            </dl>
                            <p x-text="'Entrega: '+({rapid:'A domicilio rápido',scheduled:'A domicilio programado por ruta',pickup:'Recoger en sucursal',legacy:'Envío previamente solicitado'}[detail.customer.delivery_method]||(detail.delivery_quote?'Envío a domicilio':'Recoger en sucursal'))"></p>
                            <p x-text="'Pago elegido: '+({cash:'Efectivo',transfer:'Transferencia',mercadopago:'Mercado Pago'}[detail.customer.payment_method]||'Por confirmar')"></p>
                            <p x-show="detail.payment" x-text="'Estado de pago: '+(detail.payment?.label||'Pendiente')"></p>
                            <form x-show="detail.can_approve_transfer" @submit.prevent="approveTransfer()">
                                <h3>Aprobar transferencia</h3>
                                <p>Verifica el depósito en la cuenta del negocio. Un comprobante enviado por WhatsApp no confirma por sí solo la recepción.</p>
                                <label>Importe recibido MXN<input inputmode="decimal" x-model="transferApproval.amount" required></label>
                                <label>Referencia bancaria<input x-model="transferApproval.reference" minlength="3" maxlength="150" required></label>
                                <label><input type="checkbox" x-model="transferApproval.verified" required>Confirmo que verifiqué el ingreso en la cuenta bancaria</label>
                                <button class="pc-button" type="submit" :disabled="busy">Aprobar pago por transferencia</button>
                            </form>
                            <p role="status" x-show="detail.payment_cancellation_notice" x-text="detail.payment_cancellation_notice"></p>
                            <p x-show="detail.customer.notes" x-text="detail.customer.notes"></p>
                        </section>
                        <section class="admin-section" x-show="detail.can_manage_catalog_families"
                            aria-labelledby="request-families-title">
                            <h2 id="request-families-title">Catálogo para este cliente</h2>
                            <p>Habilita familias adicionales solo para esta solicitud, mediante su enlace privado y la
                                cuenta con el correo verificado del cliente.</p>
                            <button type="button" class="pc-button" @click="loadFamilyAccess()"
                                :disabled="busy || editingItems">Configurar familias</button>
                            <template x-if="familyAccess">
                                <div class="rq-family-access">
                                    <label>Buscar familia<input class="admin-input" type="search" x-model="familyQuery"
                                            maxlength="100"></label>
                                    <fieldset>
                                        <legend>Familias habilitadas para esta solicitud</legend>
                                        <div class="rq-family-options">
                                            <template
                                                x-for="family in familyAccess.families.filter(item=>item.name.toLocaleLowerCase('es').includes(familyQuery.toLocaleLowerCase('es')))"
                                                :key="family.id"><label class="rq-check"><input type="checkbox"
                                                        :value="family.id" x-model="familySelection"
                                                        :disabled="busy"><span
                                                        x-text="family.name"></span></label></template>
                                        </div>
                                        <p x-show="!familyAccess.families.length">No hay familias activas disponibles.</p>
                                    </fieldset>
                                    <p x-show="!familyAccess.account_available">La solicitud necesita un correo válido para
                                        habilitar el acceso por cuenta. El enlace privado seguirá funcionando.</p>
                                    <p>El cliente debe verificar el mismo correo registrado en la solicitud al guardar esta
                                        habilitación. Si cambias el correo, vuelve a guardar las familias. Quita todas las
                                        selecciones para revocar el acceso adicional.</p>
                                    <div class="rq-primary-actions"><button type="button" class="pc-button"
                                            @click="familySelection=[...familyAccess.family_ids]"
                                            :disabled="busy">Descartar selección</button><button type="button"
                                            class="pc-button pc-primary" @click="saveFamilyAccess()"
                                            :disabled="busy || !familyAccessDirty()">Guardar familias</button></div>
                                </div>
                            </template>
                        </section>
                        <section class="admin-section rq-products">
                            <div class="admin-section-heading">
                                <h2>Productos solicitados</h2><button class="pc-button" type="button"
                                    x-show="detail.can_edit_items&&!editingItems" @click="startItems()"
                                    :disabled="busy">Cambiar productos</button>
                            </div><x-panel.data-table label="Productos de la solicitud">
                                <thead>
                                    <tr>
                                        <th scope="col">Producto</th>
                                        <th scope="col">Presentación</th>
                                        <th scope="col">Cantidad</th>
                                        <th scope="col">Precio público</th>
                                        <th scope="col">Subtotal</th>
                                        <th scope="col" x-show="editingItems">Quitar</th>
                                    </tr>
                                </thead>
                                <tbody><template x-for="line in (editingItems?itemDraft:detail.items)"
                                        :key="line.presentation_id">
                                        <tr>
                                            <th scope="row"><span x-text="line.display_name"></span><small
                                                    x-show="line.text_needs_review">Texto de origen por revisar</small>
                                            </th>
                                            <td data-label="Presentación"
                                                x-text="line.presentation_label||'Sin presentación registrada'"></td>
                                            <td data-label="Cantidad"><span x-show="!editingItems"
                                                    x-text="quantity(line.quantity)"></span><label
                                                    x-show="editingItems"><span class="sr-only"
                                                        x-text="'Cantidad de '+line.display_name"></span><input
                                                        class="admin-input" type="number" min="1" max="999999"
                                                        step="1" x-model="line.quantity"></label></td>
                                            <td data-label="Precio público" x-text="money(line.unit_price)"></td>
                                            <td data-label="Subtotal"
                                                x-text="editingItems?'Al guardar':money(line.subtotal)"></td>
                                            <td x-show="editingItems"><button class="pc-button" type="button"
                                                    @click="itemDraft=itemDraft.filter(l=>l!==line)"
                                                    :aria-label="'Quitar ' + line.display_name">Quitar</button></td>
                                        </tr>
                                    </template></tbody>
                            </x-panel.data-table>
                            <div x-show="editingItems" class="rq-product-editor"><label>Motivo de la propuesta<input
                                        class="admin-input" x-model="proposalReason" minlength="5" maxlength="1000"
                                        required></label><label>Buscar producto o nombre popular<input class="admin-input"
                                        type="search" x-model="productQuery" @input.debounce.300ms="searchProducts()"
                                        maxlength="100"></label>
                                <p role="status" x-show="productLoading">Buscando productos…</p>
                                <div class="rq-product-options"><template x-for="product in productRows"
                                        :key="product.id">
                                        <div><strong x-text="product.name"></strong>
                                            <p x-show="!product.presentations.length">Sin presentaciones activas para
                                                agregar.</p><template x-for="presentation in product.presentations"
                                                :key="presentation.id"><button type="button" class="pc-button"
                                                    @click="addProduct(product,presentation)"
                                                    x-text="'Agregar '+presentation.name+' · '+money(presentation.price)"></button></template>
                                        </div>
                                    </template></div>
                                <p x-show="!productLoading&&!productRows.length">No se encontraron productos.</p>
                                <nav class="pc-pagination" aria-label="Páginas de productos del panel"
                                    x-show="productLastPage>1"><button type="button" class="pc-button"
                                        @click="searchProducts(productPage-1)"
                                        :disabled="productLoading || productPage <= 1">Anterior</button><span
                                        x-text="'Página '+productPage+' de '+productLastPage"></span><button
                                        type="button" class="pc-button" @click="searchProducts(productPage+1)"
                                        :disabled="productLoading || productPage >= productLastPage">Siguiente</button>
                                </nav>
                                <p>Puedes agregar productos aunque no estén publicados en el catálogo.</p>
                                <p>Los productos nuevos usan precio público; las presentaciones conservadas mantienen su
                                    precio cotizado. Guarda para actualizar el pedido.</p>
                            </div>
                            <p class="rq-total" x-show="!editingItems"
                                x-text="'Importe conocido de productos: '+knownTotal()"></p>
                            <p x-show="detail.items.some(l=>l.unit_price===null)">Hay precios pendientes. El importe
                                conocido no es el total definitivo.</p>
                        </section>
                        <section class="admin-section">
                            <h2>Seguimiento para el cliente</h2>
                            <p>Comparte este enlace privado para consultar el estado.</p><label>Enlace de seguimiento<input
                                    class="admin-input" readonly :value="detail.tracking_url"
                                    @focus="$el.select()"></label><button class="pc-button" type="button"
                                @click="copyTracking()">Copiar enlace</button><a class="pc-button"
                                :href="detail.tracking_url" target="_blank" rel="noopener noreferrer">Ver seguimiento</a>
                        </section>
                        <section class="admin-section">
                            <h2>Dirección y entrega</h2>
                            <p x-text="detail.customer.address||'Dirección no proporcionada'"></p>
                            <p x-show="detail.customer.address_references" x-text="detail.customer.address_references">
                            </p>
                            <p
                                x-text="detail.delivery_quote ? 'Envío solicitado · '+(detail.delivery_quote.fee_cents==null?'Tarifa pendiente':moneyCents(detail.delivery_quote.fee_cents)) : 'Sin envío solicitado'">
                            </p>
                            <details x-show="detail.can_review_delivery" :inert="editingItems">
                                <summary>Verificar dirección y tarifa</summary>
                                <p>Completa solo la información verificada. La tarifa no autoriza el transporte.</p>
                                <form @submit.prevent="saveDelivery()">
                                    <fieldset :disabled="busy">
                                        <div class="rq-fields"><label>Latitud verificada<input class="admin-input"
                                                    type="number" step="any" min="-90" max="90"
                                                    x-model="delivery.latitude"></label><label>Longitud verificada<input
                                                    class="admin-input" type="number" step="any" min="-180"
                                                    max="180" x-model="delivery.longitude"></label><label
                                                x-show="detail.delivery_quote?.method==='road'">Distancia por carretera
                                                verificada (km)<input class="admin-input" type="number" step="any"
                                                    min="0" x-model="delivery.distance_km"></label></div>
                                        <details>
                                            <summary>Ajuste manual y detalles técnicos</summary><label>Ajuste manual de
                                                tarifa (MXN), opcional<input class="admin-input" inputmode="decimal"
                                                    x-model="delivery.fee_override"></label>
                                        </details><label>Fuente y motivo de verificación
                                            <textarea class="admin-input" required minlength="5" maxlength="500" x-model="delivery.reason"></textarea>
                                        </label><button class="pc-button" type="submit">Guardar tarifa revisada</button>
                                    </fieldset>
                                </form>
                            </details>
                        </section>
                        <details class="admin-section">
                            <summary>Historial de actividad <span x-text="'('+detail.activity.length+')'"></span></summary>
                            <ol class="rq-timeline"><template x-for="(activity,index) in detail.activity"
                                    :key="index">
                                    <li><strong x-text="activity.label"></strong><span
                                            x-text="activity.actor+' · '+activity.date.label"></span><small
                                            x-text="activity.date.relative"></small>
                                        <p x-show="activity.notes" x-text="activity.notes"></p>
                                    </li>
                                </template></ol>
                        </details>
                        <details class="admin-section" x-show="detail.can_assign||secondaryActions().length"
                            :inert="editingItems" @toggle="if($event.target.open&&detail.can_assign)searchEmployees()">
                            <summary>Opciones administrativas</summary>
                            <div x-show="detail.can_assign">
                                <h3 x-text="detail.assigned_to?'Reasignar responsable':'Asignar responsable'"></h3>
                                <label>Buscar empleado por nombre<input class="admin-input" type="search"
                                        x-model="employeeQuery" @input.debounce.300ms="searchEmployees()" maxlength="100"
                                        autocomplete="off"></label>
                                <p role="status" x-show="employeeLoading">Buscando empleados autorizados…</p>
                                <fieldset class="rq-employees">
                                    <legend>Empleados autorizados</legend><template x-for="employee in employees"
                                        :key="employee.id"><label class="rq-check"><input type="radio"
                                                name="responsable" :value="employee.id"
                                                x-model="employeeId"><span><strong x-text="employee.name"></strong><small
                                                    x-text="employee.roles"></small></span></label></template>
                                    <p x-show="!employeeLoading&&!employees.length">No hay empleados que coincidan.</p>
                                </fieldset><label x-show="needsAssignmentReason()">Motivo de reasignación
                                    <textarea class="admin-input" x-model="assignmentReason" minlength="5" maxlength="500"></textarea>
                                </label><button class="pc-button" type="button" @click="assign()"
                                    :disabled="busy || !employeeId || needsAssignmentReason() && assignmentReason.trim().length < 5">Guardar
                                    responsable</button>
                            </div><label x-show="detail.can_manage">Notas internas de esta revisión
                                <textarea class="admin-input" x-model="notes" maxlength="1000"></textarea>
                            </label>
                            <div class="rq-exceptions"><template x-for="action in secondaryActions()"
                                    :key="action.status">
                                    <div><button class="pc-button" type="button" @click="review(action)"
                                            :disabled="busy || !!action.reason" x-text="action.label"></button>
                                        <p x-text="action.reason"></p>
                                    </div>
                                </template></div>
                        </details>
                    </div>
                    <aside>
                        <section class="admin-section rq-checklist">
                            <h2 tabindex="-1" data-review-heading>Validaciones requeridas</h2>
                            <ul><template x-for="check in detail.checklist" :key="check.label">
                                    <li :data-check-state="check.state"><strong><span
                                                x-text="checkLabel(check.state)+' · '"></span><span
                                                x-text="check.label"></span></strong>
                                        <p x-text="check.detail"></p>
                                    </li>
                                </template></ul>
                            <fieldset x-show="hasAction('confirmed')||hasAction('authorized_delivery')"
                                :disabled="busy || editingItems || !detail.can_manage || !detail.owns_request">
                                <legend>Confirmación de esta revisión</legend><label class="rq-check"><input
                                        type="checkbox" x-model="checks.regulatory">Revisé permisos, disponibilidad y
                                    condiciones regulatorias</label>
                                <div x-show="hasAction('authorized_delivery')"><label class="rq-check"><input
                                            type="checkbox" x-model="checks.transport">Confirmo transporte
                                        autorizado</label><label class="rq-check"><input type="checkbox"
                                            x-model="checks.products">Confirmo mercancía autorizada</label><label
                                        class="rq-check"><input type="checkbox" x-model="checks.destination">Confirmo
                                        destino autorizado</label></div>
                            </fieldset>
                        </section>
                        <section class="admin-section" x-show="detail.can_prepare">
                            <h2>Venta en el punto de venta</h2>
                            <p>Abre la venta para revisar productos, importes y forma de pago. Se registra al confirmar en
                                el POS.</p><label>Punto de venta autorizado<select class="admin-input" data-pos-location
                                    x-model="locationId" :disabled="!!detail.draft_id">
                                    <option value="">Selecciona un punto de venta</option><template
                                        x-for="location in locations" :key="location.id">
                                        <option :value="location.id" x-text="location.name"></option>
                                    </template>
                                </select></label><button class="pc-button" type="button" @click="prepare()"
                                :disabled="busy || editingItems || (!locationId && !detail.draft_id)">Abrir venta en
                                POS</button>
                        </section>
                        <p class="admin-section" x-show="detail.sale_confirmed">Venta confirmada y vinculada a esta
                            solicitud.</p>
                    </aside>
                </div>
                <footer class="rq-action-footer">
                    <p
                        x-text="detail.closed?'Solicitud cerrada; su historial se conserva.':!detail.owns_request?'Otra persona está atendiendo esta solicitud.':'La confirmación requiere revisión autorizada.'">
                    </p>
                    <div class="rq-primary-actions"><template x-if="cancellationAction()">
                            <div x-show="!editingItems"><button class="pc-button" type="button"
                                    @click="review(cancellationAction())"
                                    :disabled="busy || !!blockReason(cancellationAction())"
                                    aria-describedby="rq-cancel-reason">Cancelar solicitud</button><small
                                    id="rq-cancel-reason" x-text="blockReason(cancellationAction())"></small></div>
                        </template>
                        <div x-show="editingItems"><button class="pc-button" type="button" @click="cancelItems()"
                                :disabled="busy">Descartar cambios</button><button class="pc-button pc-primary"
                                type="button" @click="saveItems()" :disabled="busy || !itemDraft.length">Enviar
                                propuesta</button></div><button class="pc-button" type="button"
                            x-show="!editingItems&&(hasAction('confirmed')||hasAction('authorized_delivery'))"
                            @click="focusChecklist()">Revisar requisitos</button><template
                            x-for="action in primaryActions()" :key="action.status">
                            <div x-show="!editingItems"><button class="pc-button pc-primary" type="button"
                                    @click="review(action)" :disabled="busy || !!blockReason(action)"
                                    :aria-describedby="'rq-reason-' + action.status" x-text="action.label"></button><small
                                    :id="'rq-reason-' + action.status" x-text="blockReason(action)"></small></div>
                        </template>
                    </div>
                </footer>
            </div>
        </template>
    </section>
@endsection
