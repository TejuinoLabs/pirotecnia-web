@extends('templates.adminlte')
@push('styles')
    @vite('resources/css/cashier-pos.css')
@endpush
@section('content')
    <section x-cloak class="pos" x-data="cashierPOS(@js(auth()->id()), @js($canReview), @js(app(\App\Services\Cashier\PosAccess::class)->allows(auth()->user(), 'sales.view_own') || (app(\App\Services\Cashier\PosAccess::class)->scoped(auth()->user()) && app(\App\Services\Cashier\PosAccess::class)->allows(auth()->user(), 'sales.view'))), @js($canRecord))" data-workflow-csrf="{{ csrf_token() }}"
        @focus.window="refreshBusinessDate()" :data-density="density" :data-compact="compactUi" :data-mode="visualMode"
        :data-size="prefs.enabled ? prefs.size : 'normal'" :data-text="prefs.enabled ? prefs.text : 1"
        :data-theme="prefs.theme" :data-pane="mobilePane"
        :class="{
            'high-contrast': prefs.contrast,
            'accounts-enabled': accountsEnabled,
            'accessibility-enabled': prefs
                .enabled,
            'keyboard-open': keyboardOpen,
            'search-keyboard': searchKeyboard
        }"
        :style="{
            '--pos-text': prefs.enabled ? prefs.text : 1,
            '--columns': columns,
            '--image-adjust': prefs
                .image,
            '--button-adjust': prefs.buttons
        }"
        @keydown.window="visualAccountKeydown($event)" @beforeunload.window="beforeLeave($event)"
        @focus.window="refreshCatalog()" @visibilitychange.document="refreshCatalog()"
        @pageshow.window="if($event.persisted) refreshCatalog()" @resize.window="viewport=window.innerWidth"
        @online.window="online=true" @offline.window="online=false">
        <header class="pos-header">
            <a href="/workspace" class="pos-brand" aria-label="Pirotecnia San Rafael, regresar a módulos"
                @click="leavePos($event)"><span aria-hidden="true">✦</span><span>San Rafael<small>POS</small></span></a>
            @if ($canRecord)
                <button type="button" class="context-launch mobile-only" @click="showDialog('contextDialog')"
                    :aria-label="'Punto de venta: ' + (context?.locations?.find(l => Number(l.id) === Number(form
                        .warehouse_location_id))?.name || 'sin seleccionar') + '. Cambiar punto y tarifa'"
                    :title="context?.locations?.find(l => Number(l.id) === Number(form.warehouse_location_id))?.name ||
                        'Seleccionar punto'"><span
                        x-text="context?.locations?.find(l=>Number(l.id)===Number(form.warehouse_location_id))?.name||'Punto'"></span><span
                        aria-hidden="true">⌄</span></button><label class="location-picker"
                    data-ui-group="context"><span>Punto de
                        venta</span><select :disabled="locked" :value="form.warehouse_location_id || ''"
                        x-effect="context?.locations;$nextTick(()=>$el.value=form.warehouse_location_id||'')"
                        :aria-invalid="!form.warehouse_location_id" @change="changeLocation(Number($event.target.value))">
                        <option value="">Selecciona punto de venta</option><template
                            x-for="l in (context?.locations||[])" :key="l.id">
                            <option :value="l.id" x-text="l.name"></option>
                        </template>
                    </select></label>
            @endif
            <div class="header-status"><span class="connection-state" role="status"
                    :aria-label="online ? 'En línea' : 'Sin conexión'"
                    :title="online ? 'En línea; los cobros requieren confirmación' : 'Sin conexión; conserva la cuenta'"
                    x-text="online?'En línea':'Sin conexión'"></span>@include('panel.cashier.partials.continuity')</div><button
                type="button" class="header-operations" @click="closeDialog('operationDialog');openOperations()"
                :disabled="busy" aria-label="Caja y autorizaciones" title="Caja y autorizaciones"><span
                    aria-hidden="true">▣</span><span class="desktop-label">Caja</span></button>
            <button type="button" @click="openReceivables()" :hidden="!canRecord || !context?.delivery_receivables_enabled" :disabled="busy || receivableLoading">Por cobrar</button>
            <button class="header-access" @click="toggleAccessibility()" :aria-pressed="prefs.enabled"
                aria-label="Activar o desactivar accesibilidad"><span aria-hidden="true">Aa</span><span
                    class="desktop-label">Accesibilidad</span></button>
            <button @click="openPublicInbox()" :hidden="!canRecord"
                :class="{ 'pos-requests-urgent': publicInbox?.unread || publicInbox?.overdue }"
                :title="(publicInbox?.unassigned || 0) + ' sin asignar · ' + (publicInbox?.awaiting_customer || 0) +
                ' esperando al cliente · ' + (publicInbox?.overdue || 0) + ' con demora'"
                :aria-label="'Solicitudes sin leer: ' + (publicInbox?.unread || 0)"><svg width="20" height="20"
                    viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 8h18c0-1-3-1-3-8M10 20h4" />
                </svg><span class="desktop-label">Solicitudes</span> <span role="status" aria-live="polite"
                    :hidden="compactUi && !(publicInbox?.unread || publicInbox?.pending)"
                    x-text="compactUi ? (publicInbox?.unread||publicInbox?.pending||'') : (publicInbox?.unread||0)+' nuevas · '+(publicInbox?.pending||0)+' pendientes'"></span></button><button
                class="pos-menu" @click="showDialog('operationDialog')" aria-haspopup="dialog"
                aria-label="Más opciones">•••</button>
        </header>
        @include('panel.cashier.partials.accounts')
        <div class="qr-attention"><button type="button" @click="openQrPayment()">Pagos QR <span
                    x-text="Object.values(qrPayments).filter(p=>!p.applied_at&&!['cancelled','expired','refunded'].includes(p.status)).length"></span></button><span
                role="status" x-text="qrNotice"></span></div>
        <p class="consignment-indicator" x-show="consignmentMode" role="status"><strong
                x-text="'CONSIGNACIÓN · '+(consignment?.account.name||form.client_name)"></strong><button
                @click="openConsignment()" :disabled="busy">Revisar entrega</button></p>
        @include('panel.cashier.consignments')
        <div class="pos-feedback" data-ui-group="operations" data-ui-placement="dialog"><button type="button"
                @click="closeDialog('operationDialog');openOperations()" :disabled="busy">Caja y
                autorizaciones</button></div>
        <div class="pos-feedback draft-problem" role="status" :hidden="!canRecord || (!draftError && draftReady)"><span
                x-text="draftError||'Recuperando venta…'"></span><button type="button" :hidden="!draftError"
                @click="flushDraft().catch(()=>{})" :disabled="draftSaving">Reintentar guardar</button><button
                type="button" :hidden="!draftError && draftReady" @click="recoverDraft()"
                :disabled="draftSaving || busy">Recuperar versión guardada</button></div>
        <div class="pos-feedback" x-show="requestSaleUuid"><span>Hay una solicitud lista para abrir en el POS.</span><button
                type="button" @click="openRequestSale()" :disabled="busy || pending || form.items.length > 0">Abrir venta
                de la
                solicitud</button></div>
        <div class="pos-feedback operational-feedback" aria-live="polite" aria-atomic="true">
            <p :hidden="!error" class="error" role="alert" x-text="'⚠ '+error"></p><a class="action"
                :hidden="!blockedProduct || !context?.can_configure_products"
                :href="'/settings/products?product_id=' + blockedProduct" target="_blank" rel="noopener">Configurar la
                presentación seleccionada</a>
            <p :hidden="!pending" class="error">⚠ Cobro por recuperar. Reintenta la misma operación; no vuelvas a
                cobrar.</p>
            <p class="status sr-only" x-text="status"></p><span class="sr-only" :hidden="!busy"
                role="status">Procesando…</span>
        </div>
        <template x-if="selected?.receipt">
            <section class="receipt" aria-label="Comprobante de venta">
                <h2 x-ref="receiptTitle" tabindex="-1" x-text="'Comprobante '+selected.receipt.folio"></h2>
                <p
                    x-text="selected.sale?.status==='cancelled'?'Venta cancelada':'✓ Operación confirmada · '+(selected.receipt.amount_cents>0?(selected.receipt.method||'cash'):'Sin cobro al momento')">
                </p>
                <p :hidden="selected.receipt.cash_received_cents == null"
                    x-text="'Efectivo recibido: '+money(selected.receipt.cash_received_cents||0)+' · Cambio: '+money(selected.receipt.change_cents||0)">
                </p>
                <p x-show="selected.receipt.payment_reference"
                    x-text="'Mercado Pago · Acreditado · '+(selected.receipt.payment_reference||'')+' · '+money(selected.receipt.other_cents||0)">
                </p>
                <p class="status" x-show="selected.receipt.payment_status==='pending'" x-text="'PENDIENTE DE PAGO · Saldo por cobrar: '+money(selected.receipt.balance_due_cents)"></p>
                <button type="button" x-show="selected.sale?.status!=='cancelled' && selected.receipt.payment_status==='pending'" @click="openReceivableSale(selected.sale.id)" :disabled="receivableLoading">Registrar pago recibido</button>
                <p class="total" x-text="'Cobrado: '+money(selected.receipt.amount_cents)+' MXN'"></p>
                <p x-show="selected.receipt.totals_by_mode"
                    x-text="'Crédito: '+money(selected.receipt.totals_by_mode?.credit||0)+' · Consignación: '+money(selected.receipt.totals_by_mode?.consignment||0)">
                </p>
                <p x-text="'Transferencia: '+money(selected.receipt.transfer_received_cents||0)"></p>
                <p x-show="selected.receipt.card_cents" x-text="'Tarjeta externa: '+money(selected.receipt.card_cents||0)"></p>
                <p x-show="selected.valuation_summary"
                    x-text="'Valoración actual: '+({pending:'Pendiente',partial:'Parcial',valued:'Completa'}[selected.valuation_summary?.status]||'')+' · Importe conocido: '+money(selected.valuation_summary?.known_amount_cents||0)">
                </p>
                <p
                    x-text="'Modalidad general: '+({cash:'Contado',credit:'Crédito',consignment:'Consignación',mixed:'Dividida por importes'}[selected.receipt.sale_mode||'cash'])">
                </p><template x-for="l in selected.items" :key="l.id">
                    <p
                        x-text="l.product_name+' · '+(l.presentation_label||'Unidad')+' · '+l.quantity+' '+l.unit+' · '+(l.subtotal==null?'Precio pendiente':l.subtotal+' MXN')">
                    </p>
                </template><template x-for="pendingStock in (selected.stock_reconciliation||[])" :key="pendingStock.id">
                    <p
                        x-text="'Inventario · Producto #'+pendingStock.product_id+': '+pendingStock.quantity+' · '+({pending:'Pendiente de conciliar con conteo físico',reconciled:'Conciliado mediante conteo físico',cancelled:'Cancelado'})[pendingStock.status]">
                    </p>
                </template>
                <p x-text="'Recibido: '+selected.receipt.received_at+' · Registró #'+selected.receipt.received_by"></p>
                @if (app(\App\Services\Cashier\PosAccess::class)->allows(auth()->user(), 'sales.cancel.request'))
                    <div :hidden="!(selected.sale?.status === 'completed')"><label>Motivo de cancelación (mínimo 5
                            caracteres)<input x-model="reason"></label><button @click="cancel()"
                            :disabled="busy || reason.trim().length < 5"><span class="icon"
                                aria-hidden="true">⊗</span>Solicitar
                            cancelación a otra persona</button></div>
                @endif
                <p role="alert" :hidden="!pdfError" x-text="pdfError"></p>
                <div class="actions"><a class="action" x-show="selected?.sale?.id&&context?.can_edit_confirmed_sales"
                        :href="'/panel/sales/' + selected.sale?.id + '/edit'">Editar venta y cobro</a><a class="action"
                        x-show="selected.valuation_summary?.pending_lines>0" href="/commercial">Asignar precios pendientes
                        en consignaciones</a><button @click="shareReceipt()" :disabled="receiptShareBusy">Compartir nota ·
                        enlace público</button><button @click="shareReceipt()" :disabled="receiptShareBusy">Enviar nota por WhatsApp</button>
                    <p role="alert" x-text="receiptShareError"></p><button @click="downloadReceipt(true)" :disabled="pdfBusy">Imprimir nota</button><button @click="downloadReceipt()"
                        :disabled="pdfBusy"><span
                            x-text="pdfBusy?'Generando nota PDF…':'Descargar nota PDF'"></span></button><button @click="newSale()"><span class="icon"
                            aria-hidden="true">×</span>Nueva
                        venta</button>
                </div>
            </section>
        </template>

        @if ($canRecord)
            <main class="layout" :hidden="history || !!selected?.receipt">
                <section class="catalog-pane" aria-label="Catálogo visual">
                    <div class="catalog-head">
                        <div class="search-row"><label class="search-field"><span class="search-icon"
                                    aria-hidden="true">⌕</span><span class="sr-only">Nombre, SKU, código de
                                    barras, QR o categoría</span><input x-ref="searchInput" type="search"
                                    maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false"
                                    enterkeyhint="search" placeholder="Buscar producto, SKU o alias…" x-model="q"
                                    @input="queueSearch()" @keydown.enter.prevent="search(true)"
                                    :disabled="busy || pending !== null || priceDraft !== null"><button
                                    class="search-clear" @click="clearSearch()" :disabled="busy"
                                    aria-label="Limpiar búsqueda">×</button></label><button type="button"
                                class="scanner-launch primary" @click="openScanner()" :disabled="locked || !canRecord"
                                aria-haspopup="dialog" aria-label="Identificar producto con la cámara"><span
                                    aria-hidden="true">▥</span><span>Escanear</span></button><button
                                @click="openFilters()" aria-haspopup="dialog"
                                :aria-label="'Filtros del catálogo, ' + activeFilterCount + ' activos'">☷<span
                                    class="desktop-label">Filtros</span><span :hidden="!activeFilterCount"
                                    x-text="activeFilterCount"></span></button><button class="dismiss-keyboard"
                                :hidden="!searchKeyboard" @click="$refs.searchInput.blur()"
                                aria-label="Ocultar teclado y ver resultados">Listo</button></div>
                        <div class="active-filters" :hidden="!activeFilterCount" role="group"
                            aria-label="Filtros activos"><button :hidden="group === 'all'"
                                @click="changeGroup('all')" :disabled="busy" :aria-label="'Quitar grupo ' + group"
                                x-text="({toy:'Juguetería',event:'Eventos',unclassified:'Otros'}[group]||group)+' ×'"></button><button
                                :hidden="!category" @click="category='';changeCategory()" :disabled="busy"
                                x-text="((context?.categories||[]).find(c=>Number(c.id)===Number(category))?.name||'Categoría')+' ×'"></button><button
                                class="search-query" :hidden="!q.trim()" @click="clearSearch()"
                                :disabled="busy" :aria-label="'Quitar búsqueda ' + q">Búsqueda: <strong
                                    x-text="q"></strong> ×</button>
                        </div>
                        <p class="catalog-notice" role="status" :hidden="!context?.location_notice"
                            x-text="context?.location_notice"></p>
                        <p class="search-status sr-only" role="status" :hidden="!catalogLoading">Buscando productos…</p>
                    </div>
                    <div class="catalog-scroll">
                        <p class="empty-state" :hidden="visibleProducts.length > 0"
                            x-text="context?.empty_reason||'Busca un producto para comenzar.'"></p>
                        <div class="catalog" x-ref="catalogGrid" :aria-busy="catalogLoading"><template
                                x-for="p in visibleProducts" :key="p.id">
                                <article class="product" :class="{ 'selected': catalogHasProduct(p) }">
                                    <button type="button" class="product-pick" @click="increaseCatalogQuantity(p)"
                                        :disabled="locked"
                                        :aria-label="'Agregar ' + p.name + ', ' + presentationName(p) + ', ' + offer(p).unit_price +
                                            ' MXN'"
                                        :title="p.name"><template x-if="p.image_url&&!p.photoFailed"><span
                                                class="photo-frame">
                                                <img class="photo-backdrop" :src="p.image_url" alt=""
                                                    aria-hidden="true" loading="lazy" decoding="async">
                                                <img class="photo" :src="p.image_url"
                                                    :alt="'Fotografía de ' + p.name" loading="lazy" decoding="async"
                                                    x-on:error="p.photoFailed=true">
                                            </span></template>
                                        <h3><span class="product-added" x-show="catalogHasProduct(p)"
                                                aria-label="Producto en la cuenta activa">✓ </span><span
                                                x-text="p.name"></span></h3>
                                    </button>
                                    <button class="photo-retry" type="button" x-show="p.image_url&&p.photoFailed"
                                        @click="p.photoFailed=false"
                                        :aria-label="'Reintentar fotografía de ' + p.name">Reintentar foto</button>
                                    <p class="card-availability card-match" :hidden="!matchLabel(p)"
                                        x-text="matchLabel(p)">
                                    </p>
                                    <div class="presentation"
                                        :class="{ 'has-options': presentationOptions(p).length > 4 }" role="group"
                                        :aria-label="'Presentaciones de ' + p.name">
                                        <template x-for="o in displayPresentations(p)"
                                            :key="presentationKey(p, o)"><button class="presentation-choice"
                                                @click="chooseVisiblePresentation(p,presentationKey(p,o),$event)"
                                                :disabled="locked"
                                                :aria-pressed="presentationKey(p, offer(p)) === presentationKey(p, o)"><span
                                                    x-text="presentationName(p,o)"></span><strong class="money"
                                                    :class="{
                                                        'wide-price': money(cents(effectivePresentation(p, o)
                                                            .unit_price || '0')).length > 8
                                                    }"
                                                    x-text="cents(effectivePresentation(p,o).unit_price||'0')>0n?money(cents(effectivePresentation(p,o).unit_price)):'Sin precio'"></strong><small
                                                    class="presentation-count"
                                                    :data-in-cart="presentationQuantity(p, o) > 0"
                                                    x-text="presentationQuantity(p,o)>0?'✓ '+catalogQuantityLabel(p,o):''"></small></button></template><template
                                            x-if="presentationOptions(p).length>4">
                                            <details class="presentation-more" @toggle="positionPresentationMenu($event)">
                                                <summary :aria-label="'Más presentaciones de ' + p.name"
                                                    x-text="'Ver '+pluralQuantity(presentationOptions(p).length-4,'presentación más','presentaciones más')+' ▾'">
                                                </summary>
                                                <div class="presentation-overflow"><strong x-text="p.name"></strong>
                                                    <template x-for="o in presentationOptions(p)"
                                                        :key="presentationKey(p, o)"><button class="presentation-choice"
                                                            @click="chooseVisiblePresentation(p,presentationKey(p,o),$event)"
                                                            :disabled="locked"
                                                            :aria-pressed="presentationKey(p, offer(p)) === presentationKey(p, o)"><span
                                                                x-text="presentationName(p,o)"></span><strong
                                                                class="money"
                                                                :class="{
                                                                    'wide-price': money(cents(effectivePresentation(p,
                                                                            o)
                                                                        .unit_price || '0')).length > 8
                                                                }"
                                                                x-text="cents(effectivePresentation(p,o).unit_price||'0')>0n?money(cents(effectivePresentation(p,o).unit_price)):'Sin precio'"></strong><small
                                                                class="presentation-count"
                                                                :data-in-cart="presentationQuantity(p, o) > 0"
                                                                x-text="presentationQuantity(p,o)>0?'✓ '+catalogQuantityLabel(p,o):''"></small></button></template>
                                                </div>
                                            </details>
                                        </template>
                                    </div>
                                    <p class="additional-selected" x-show="selectedAdditional(p)"><span
                                            x-text="'Seleccionada: '+presentationName(p)"></span> · <span class="money"
                                            x-text="money(cents(offer(p).unit_price||'0'))"></span></p>
                                    <p class="card-availability card-stock"
                                        :hidden="offer(p).tracks_inventory === false && !(offer(p).sale_blockers || p
                                            .sale_blockers || []).length"
                                        x-text="offer(p).availability_label||''"></p><button class="stock-untracked"
                                        type="button" :hidden="offer(p).tracks_inventory !== false"
                                        @click="openProductInfo(p)"
                                        :aria-label="'Sin seguimiento de inventario: ' + p.name"
                                        title="Sin seguimiento de inventario"><svg width="16" height="16"
                                            viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"
                                            aria-hidden="true">
                                            <path d="M12 3 3 7.5V17l9 4 9-4V7.5L12 3Z M3 7.5l9 4 9-4M12 12v9M3 3l18 18" />
                                        </svg></button>
                                    <p class="card-warning"
                                        :hidden="!(offer(p).sale_blockers || p.sale_blockers || []).length"
                                        x-text="(offer(p).sale_blockers||p.sale_blockers||[]).join(' ')"></p>
                                    <p class="card-availability card-rate-current"
                                        :hidden="(offer(p).price_tier || offer(p).key) === 'unit'"
                                        x-text="rateLabel(offer(p))+' · '+(cents(offer(p).unit_price||'0')>0n?money(cents(offer(p).unit_price)):'Sin precio')">
                                    </p>
                                    <details class="product-options">
                                        <summary :aria-label="'Opciones de ' + p.name" :title="'Opciones de ' + p.name">
                                            <span aria-hidden="true">•••</span>
                                        </summary><button @click="openProductInfo(p)">Nombre completo y estado</button>
                                        <details class="card-rates">
                                            <summary x-text="'Tarifa: '+rateLabel(offer(p))"></summary><label><span
                                                    class="sr-only">Tarifa de <span x-text="p.name"></span></span><select
                                                    x-model="p.selected_tier" :disabled="locked"><template
                                                        x-for="o in presentationRates(p)" :key="o.key">
                                                        <option :value="o.key"
                                                            x-text="rateLabel(o)+' · '+(cents(o.unit_price||'0')>0n?money(cents(o.unit_price)):'Sin precio')">
                                                        </option>
                                                    </template></select></label>
                                        </details>
                                        <button type="button" @click="openCapture(p)"
                                            :hidden="!(context?.can_capture_products ?? context?.can_configure_products)"
                                            :disabled="locked || !form.warehouse_location_id"
                                            :aria-label="'Agregar presentación de ' + p.name">Agregar
                                            presentación</button>
                                    </details>
                                    <div class="card-quantity"><button class="quantity-decrease"
                                            @click="decreaseCatalogQuantity(p)"
                                            :disabled="locked || accountLoading || !catalogCountsReady() ||
                                                catalogSelectedQuantity(p) === 0"
                                            :aria-label="'Disminuir en uno ' + p.name">−</button><label><span
                                                class="sr-only" x-text="'Cantidad de '+p.name"></span><input
                                                type="number" min="0" max="999999" step="1"
                                                inputmode="numeric" :value="catalogSelectedQuantity(p)"
                                                @change="editCatalogQuantity(p,$event.target.value);$event.target.value=catalogSelectedQuantity(p)"
                                                :disabled="locked"></label><button class="quantity-increase"
                                            @click="increaseCatalogQuantity(p)"
                                            :disabled="locked || accountLoading || !catalogCountsReady()"
                                            :aria-label="'Agregar una unidad de ' + p.name">＋</button></div>
                                </article>
                            </template></div>
                        <div class="pagination"><button @click="catalogNext(-1)"
                                :disabled="busy || catalogLoading || catalogPage <= 1">Anterior</button><span
                                x-text="'Página '+catalogPage+' de '+(context?.products.last_page||1)"></span><button
                                @click="catalogNext(1)"
                                :disabled="busy || catalogLoading || catalogPage >= (context?.products.last_page || 1)">Siguiente</button>
                        </div>
                    </div>
                </section>
                <aside class="summary" aria-label="Carrito de compra">
                    <div data-ui-group="sale" data-ui-placement="dialog"><label class="cart-retention"
                            x-show="!accountsEnabled&&context?.can_manage_public_catalog"><input type="checkbox"
                                x-model="keepCart" @change="changeCartRetention()"
                                :disabled="busy || pending || draftClosed">Guardar este carrito para
                            continuar después</label>
                        <p x-show="!keepCart" class="cart-retention-note">El carrito no se conserva al salir. Un cobro
                            iniciado
                            siempre se puede recuperar.</p>
                    </div>
                    <header class="cart-head">
                        <div>
                            <h2 x-text="accountsEnabled?activeAccountLabel:'Venta actual'"></h2>
                            <p
                                x-text="pluralQuantity(lineCount,'partida','partidas')+' · '+pluralQuantity(itemCount,'unidad','unidades')">
                            </p>
                            <p x-show="Number(form.shipping_cost)>0" x-text="'Envío incluido: '+money(shippingAmount())">
                            </p>
                            <p class="cart-commercial-mode"
                                x-text="({cash:'Contado',credit:'Crédito',consignment:'Consignación',mixed:'Dividida'}[form.sale_mode])">
                            </p>
                        </div><button @click="openClient()" :disabled="locked"
                            x-text="form.client_name&&form.client_name!=='Venta al público'?form.client_name:'+ Cliente'"></button><button
                            class="cart-options"
                            @click="showDialog(accountsEnabled?'accountOptionsDialog':'saleOptionsDialog')"
                            aria-haspopup="dialog"
                            :aria-label="accountsEnabled ? 'Opciones de esta cuenta' : 'Opciones de venta'">•••</button>
                            <nav class="cart-account-actions" x-show="accountsEnabled&&accountEditable" aria-label="Dividir o unir cuentas desde el carrito">
                                <button type="button" x-show="accountMeta?.permissions?.split" @click="openAccountMove('split')" :disabled="locked||accountMoveBusy||!form.items.length" aria-haspopup="dialog">Dividir cuenta</button>
                                <button type="button" x-show="accountMeta?.permissions?.merge" @click="openAccountMove('merge')" :disabled="locked||accountMoveBusy||!form.items.length" aria-haspopup="dialog">Unir cuentas</button>
                            </nav>
                    </header>

                    <div class="sale-context"><button class="mobile-only tariff-launch"
                            @click="showDialog('contextDialog')" :disabled="locked"
                            x-text="context?.client_types?.find(t=>Number(t.id)===Number(form.client_type_id))?.name||'Elegir tarifa'"></button><label
                            class="tariff-picker" data-ui-group="context"><span>Tipo de cliente</span><select
                                :disabled="locked" :value="form.client_type_id || ''"
                                x-effect="context?.client_types;$nextTick(()=>$el.value=form.client_type_id||'')"
                                :aria-invalid="!!context?.client_types?.length && !form.client_type_id"
                                @change="changeClientType($event.target.value)">
                                <option value="">Selecciona tipo de cliente</option><template
                                    x-for="type in (context?.client_types||[])" :key="type.id">
                                    <option :value="type.id" x-text="viewClientTypeName(type)"></option>
                                </template>
                            </select></label><label class="mode-picker"><span class="sr-only">Modalidad general de la
                                venta</span><select x-model="form.sale_mode"
                                @change="if(form.sale_mode==='mixed')showDialog('saleOptionsDialog')"
                                :disabled="locked">
                                <option value="cash" :disabled="hasPendingPrices">Contado</option>
                                <option value="credit" :disabled="hasPendingPrices">Crédito</option>
                                <option value="consignment">Consignación</option>
                                <option value="mixed" :disabled="hasPendingPrices">Dividir por importes</option>
                            </select></label></div>
                    <p class="context-required" :hidden="!contextRequirement" role="status"
                        x-text="contextRequirement"></p>
                    <div class="cart-scroll">
                        <p x-show="hasPendingPrices" class="warning">⚠ Precios pendientes. Solo entrega en consignación a
                            un cliente identificado; importe parcial.</p>
                        <div data-ui-group="sale" data-ui-placement="dialog">
                            <fieldset x-show="form.sale_mode==='mixed'" :disabled="locked">
                                <legend>Dividir el total neto entre modalidades</legend><template
                                    x-for="mode in ['cash','credit','consignment']" :key="mode"><label><span
                                            x-text="{cash:'Contado MXN',credit:'Crédito MXN',consignment:'Consignación MXN'}[mode]"></span><input
                                            inputmode="decimal" :value="form.mode_amounts?.[mode] || ''"
                                            @input="form.mode_amounts??={};form.mode_amounts[mode]=$event.target.value"></label></template>
                                <p role="status"
                                    x-text="allocationDifference===0n?'Distribución completa':'Diferencia por distribuir: '+money(allocationDifference)">
                                </p>
                                <p>El reparto es monetario. Cada producto se entrega una sola vez.</p>
                            </fieldset>
                            <details x-ref="discountControls" x-show="context?.can_discount">
                                <summary>Descuentos generales autorizados</summary><template
                                    x-for="(rule,index) in globalDiscounts()" :key="index">
                                    <div><label>Tipo<select x-model="rule.type" :disabled="locked">
                                                <option value="amount">Importe MXN</option>
                                                <option value="percent">Porcentaje</option>
                                                <option value="bonus">Bonificación 100%</option>
                                            </select></label><label>Valor<input inputmode="decimal" x-model="rule.value"
                                                :disabled="locked"></label><button
                                            @click="removeGlobalDiscount(index)" :disabled="locked">Quitar descuento
                                            general</button></div>
                                </template><button @click="addGlobalDiscount()"
                                    :disabled="locked || globalDiscounts().length >= 10">Agregar descuento
                                    general</button>
                                <p>Se aplican en orden sobre el total de la venta. La distribución debe coincidir con el
                                    total neto
                                    resultante.</p>
                            </details>
                        </div>
                        <div class="cart-lines">
                            <p class="empty-state" :hidden="form.items.length > 0">Tu carrito está vacío.<br>Selecciona
                                un
                                producto para comenzar.</p><template x-for="l in form.items"
                                :key="l.line_uuid || l.product_id + ':' + (l.price_tier || 'unit') + ':' + (l
                                    .commercial_mode || 'cash')">
                                <article class="line" :data-line-uuid="l.line_uuid"
                                    :class="{
                                        'recent-line': lastAddedLine === l
                                            .line_uuid,
                                        'selected-cart-line': selectedCartLineUuid === l.line_uuid
                                    }"
                                    @click="selectCartLine(l,$event)">
                                    <div class="line-heading">
                                        <h3><button type="button" class="line-select" @click="selectCartLine(l)"
                                                :disabled="locked"
                                                :aria-pressed="selectedCartLineUuid === l.line_uuid"
                                                :aria-label="'Seleccionar ' + l.name + ' para escribir su cantidad'"
                                                :title="l.name" x-text="l.name"></button></h3><span
                                            class="line-presentation" x-text="l.presentation_label||'Unidad'"></span>
                                    </div>
                                    <strong class="line-price money" x-show="!l.price_pending"
                                        x-text="money(discountSummary.net[form.items.indexOf(l)]??(cents(l.unit_price||'0')*BigInt(l.count)))"></strong><button
                                        class="line-price line-price-button" x-show="l.price_pending"
                                        @click="editPrice(l)" :disabled="locked"
                                        :aria-label="'Asignar precio de ' + l.name">Asignar precio</button>
                                    <div class="line-bottom"><span class="line-unit money"
                                            x-text="l.price_pending?'Precio pendiente':money(cents(l.unit_price||'0'))+' c/u'"></span>
                                        <div class="quantity"><button @click="decrease(l)"
                                                :disabled="locked || l.count <= 1"
                                                :aria-label="'Disminuir ' + l.name">−</button><input
                                                class="quantity-value" type="text" inputmode="numeric"
                                                enterkeyhint="done" pattern="[0-9]*" autocomplete="off"
                                                :data-cart-quantity="l.line_uuid" :value="l.count"
                                                :disabled="locked"
                                                :aria-label="'Cantidad de ' + l.name + ' · ' + (l.presentation_label || 'Unidad')"
                                                @focus="selectedCartLineUuid=l.line_uuid" @click="$event.target.select()"
                                                @input="editCartQuantity(l,$event)" @blur="finishCartQuantity(l,$event)"
                                                @keydown.enter.prevent="$event.target.blur()"><button @click="add(l)"
                                                :disabled="locked" :aria-label="'Aumentar ' + l.name">＋</button>
                                        </div>
                                        <button class="line-menu" @click="openLineActions(l)"
                                            :aria-label="'Opciones de ' + l.name" aria-haspopup="dialog">•••</button>
                                    </div>
                                    <div class="line-flags"
                                        x-show="l.price_pending||l.entered_price!=null||discountSummary.discount[form.items.indexOf(l)]>0n">
                                        <span x-show="l.price_pending">Precio pendiente</span><span
                                            x-show="l.entered_price!=null">Precio manual</span><span class="line-discount"
                                            x-show="discountSummary.discount[form.items.indexOf(l)]>0n"
                                            x-text="'Descuento −'+money(discountSummary.discount[form.items.indexOf(l)]||0n)"></span>
                                    </div>
                                    <p class="warning" :hidden="!lineStock(l).warning"
                                        x-text="'⚠ '+stockMessage(lineStock(l))"></p>
                                </article>
                            </template>
                        </div>
                    </div>
                    <footer class="checkout">
                        <div class="checkout-tools"><button class="sale-settings"
                                @click="showDialog('saleOptionsDialog')" aria-haspopup="dialog"
                                aria-label="Opciones de venta y distribución">⋯</button><button
                                @click="showDialog('promotionDialog')" aria-haspopup="dialog" :disabled="locked">+
                                Promoción</button><button x-show="context?.can_discount" @click="openSaleDiscounts()"
                                aria-haspopup="dialog" :disabled="locked">+ Descuento</button><button
                                class="last-line-link" x-show="lastAddedLine" @click="scrollLastLine()"
                                aria-label="Ver último producto agregado">↓ Último</button></div>
                        <ul class="active-promotions" x-show="appliedPromotions().length"
                            aria-label="Promociones activas"><template x-for="(benefit,index) in appliedPromotions()"
                                :key="index">
                                <li><button @click="showDialog('promotionDialog')"
                                        x-text="promotionBenefitLabel(benefit)"></button></li>
                            </template></ul>
                        <div class="account-checkout-details">
                            <div data-ui-group="promotion" data-ui-placement="dialog">
                                <p x-show="form.sale_mode!=='cash'">Las promociones se aplican a ventas al contado. Crédito
                                    y consignación conservan sus reglas actuales.</p>
                                <label for="pos-promotion-code">Código promocional (opcional)</label>
                                <div class="pos-promotion-entry">
                                    <input id="pos-promotion-code" class="admin-input" x-model="form.promotion_code"
                                        maxlength="40" @keydown.enter.prevent.stop="applyPromotion()"
                                        :disabled="locked || form.sale_mode!=='cash'"
                                        aria-describedby="pos-promotion-feedback" autocomplete="off">
                                    <button type="button" @click="applyPromotion()"
                                        :disabled="locked || promotionApplying || !form.items.length || form.sale_mode!=='cash'"
                                        :aria-busy="promotionApplying"
                                        x-text="promotionApplying?'Aplicando…':'Aplicar promoción'"></button>
                                </div>
                                <button type="button" x-show="form.promotion_code"
                                    @click="form.promotion_code='';applyPromotion()"
                                    :disabled="locked || promotionApplying">Quitar código promocional</button>
                                <p id="pos-promotion-feedback" role="status" aria-live="polite"
                                    x-show="promotionMessage()" x-text="promotionMessage()"></p>
                                <ul class="pos-applied-promotions" aria-label="Promociones aplicadas" aria-live="polite"
                                    x-show="appliedPromotions().length">
                                    <template x-for="(benefit, index) in appliedPromotions()" :key="index">
                                        <li x-text="promotionBenefitLabel(benefit)"></li>
                                    </template>
                                </ul>
                            </div>
                            <dl class="pos-checkout-breakdown" aria-label="Desglose de la venta">
                                <div x-show="cartDiscount>0n">
                                    <dt x-text="hasPendingPrices?'Subtotal conocido':'Subtotal'"></dt>
                                    <dd data-pos-subtotal x-text="money(cartSubtotal)"></dd>
                                </div>
                                <div x-show="cartDiscount>0n">
                                    <dt>Descuento</dt>
                                    <dd data-pos-discount x-text="money(cartDiscount)"></dd>
                                </div>
                                <div class="checkout-total">
                                    <dt x-text="hasPendingPrices?'Total parcial':'Total'"></dt>
                                    <dd class="total" data-pos-total aria-live="polite" x-text="money(total)"></dd>
                                </div>
                            </dl>
                        </div>
                        <p class="warning" :hidden="!hasPendingPrices">⚠ Importe parcial: las partidas sin precio quedan
                            pendientes de valoración.</p><button class="charge" @click="openPayment()"
                            :disabled="(accountsEnabled && accountMeta?.permissions?.checkout === false) || busy ||
                                promotionApplying || (!pending && (!form.items.length || (hasPendingPrices && form
                                        .sale_mode !==
                                'consignment') ||
                                    allocationDifference !== 0n))"><span
                                x-text="draftOnlinePayment?.status==='approved'?'Confirmar pedido pagado':pending?'Recuperar operación':form.sale_mode==='credit'?'Confirmar crédito':form.sale_mode==='consignment'?'Confirmar consignación':'Cobrar'"></span><span
                                class="money" x-show="!pending&&!['credit','consignment'].includes(form.sale_mode)"
                                x-text="money(dueNow)"></span></button>
                    </footer>
                </aside>
            </main>
            <nav class="mobile-switch" aria-label="Vista de venta" :hidden="history || !!selected?.receipt"><button
                    @click="switchPosPane('catalog')" :aria-pressed="mobilePane === 'catalog'"><span
                        aria-hidden="true">▦</span>Catálogo</button><button @click="switchPosPane('cart')"
                    :aria-pressed="mobilePane === 'cart'"
                    :aria-label="'Carrito: ' + viewQuantity(lineCount) + ' partidas, ' + viewQuantity(itemCount) + ' unidades'"><span
                        aria-hidden="true">🛒</span><span>Carrito <span class="nav-count"
                            x-text="lineCount"></span></span><strong class="nav-amount"
                        x-text="money(total)"></strong><span :hidden="!hasPendingPrices">Precios
                        pendientes</span></button></nav>
        @endif
        <section :hidden="!(history && viewOwn)" aria-label="Historial de ventas">
            <h2>Historial de mis ventas</h2><button @click="run(()=>loadCheckouts())" :disabled="busy">Consultar
                operaciones mixtas</button><template x-for="checkout in checkoutHistory" :key="checkout.uuid"><button
                    @click="openCheckout(checkout.uuid)" :disabled="busy"
                    x-text="'Operación '+checkout.uuid+' · '+checkout.created_at"></button></template>
            <p :hidden="!(!(list?.sales.data || []).length)">No hay ventas cargadas.</p><template
                x-for="s in (list?.sales.data||[])" :key="s.id">
                <div class="actions"><button @click="open(s.id)" :disabled="busy"><span class="icon"
                            aria-hidden="true">▤</span><span
                            x-text="'Comprobante #'+s.id+' · '+s.date+' · '+s.client_name+' · '+s.total+' MXN · '+(s.status==='completed'?'Confirmada':'Cancelada')"></span></button>
                </div>
            </template>
            <div class="actions"><button @click="page--;run(()=>load())" :disabled="busy || page <= 1"><span
                        class="icon" aria-hidden="true">←</span>Historial anterior</button><button
                    @click="page++;run(()=>load())" :disabled="busy || page >= (list?.sales.last_page || 1)"><span
                        class="icon" aria-hidden="true">→</span>Historial siguiente</button></div>
        </section>
        @if ($canReview)
            <section :hidden="!history" aria-label="Revisión independiente">
                <h2>Cancelaciones para revisión independiente</h2><label>Motivo de decisión (mínimo 5 caracteres)<input
                        x-model="reason"></label><template x-for="r in reviews" :key="r.id">
                    <div class="line">
                        <p x-text="'Solicitud #'+r.id+' · Venta #'+r.sale_id+' · '+r.status+' · '+r.reason"></p>
                        <div class="actions" :hidden="!(r.status === 'pending')"><button
                                @click="review(r.id,'approve')" :disabled="busy || reason.trim().length < 5"><span
                                    class="icon" aria-hidden="true">✓</span>Aprobar cancelación ajena</button><button
                                @click="review(r.id,'reject')" :disabled="busy || reason.trim().length < 5"><span
                                    class="icon" aria-hidden="true">×</span>Rechazar cancelación</button></div>
                    </div>
                </template>
            </section>
        @endif

        <dialog x-ref="presentationLinesDialog" aria-labelledby="presentation-lines-title"
            @cancel.prevent="closeDialog('presentationLinesDialog')">
            <header class="sheet-heading">
                <h2 id="presentation-lines-title">Elige la partida que deseas editar</h2><button
                    @click="closeDialog('presentationLinesDialog')" aria-label="Cerrar">×</button>
            </header>
            <p>La cantidad mostrada suma varias partidas. Sus precios y condiciones se conservan por separado.</p>
            <div class="actions"><template x-for="line in presentationEditLines" :key="line.line_uuid"><button
                        @click="closeDialog('presentationLinesDialog');openQuantity(line)"
                        x-text="line.name+' · '+viewQuantity(line.count)+' · '+money(cents(line.unit_price||'0'))+(line.entered_price!=null?' · Precio manual':'')+(line.notes?' · '+line.notes:'')"></button></template>
            </div>
        </dialog>
        @include('panel.cashier.partials.mobile-options')
        @include('panel.cashier.partials.scanner')
        @include('panel.cashier.operations')
        <dialog x-ref="captureDialog" @close="onCaptureDialogClosed()" @cancel.prevent="closeCapture()"
            aria-labelledby="capture-title">
            <form @submit.prevent="saveCapture()">
                <h2 id="capture-title" x-text="captureDraft?.product_id?'Agregar presentación':'Agregar producto'"></h2>
                <p>Confirma la identidad del artículo físico y su autorización para venta. No se registran entradas de
                    inventario.</p>
                <fieldset :disabled="captureSaving || !!captureRequest">
                    <label><span
                            x-text="captureDraft?.product_id?'Nombre de la presentación':'Nombre del producto'"></span><input
                            x-ref="captureName" :value="captureDraft?.name || ''"
                            @input="captureDraft.name=$event.target.value" @change="captureMatches()" maxlength="255"
                            required></label>
                    <div :hidden="!captureCandidates.length">
                        <p>Posibles coincidencias (incluye productos inactivos):</p><template
                            x-for="candidate in captureCandidates" :key="candidate.id">
                            <div><span x-text="candidate.name+(candidate.active?'':' · Inactivo')"></span><button
                                    type="button" @click="reuseCapture(candidate)" :disabled="!candidate.active">Usar
                                    existente</button><button type="button" @click="reuseCapture(candidate,true)"
                                    :disabled="!candidate.active">Nueva presentación de este producto</button></div>
                        </template>
                    </div>
                    <label :hidden="!!captureDraft?.product_id">Clasificación<select
                            :value="captureDraft?.product_role_id || ''"
                            @change="captureDraft.product_role_id=$event.target.value"
                            :required="!captureDraft?.product_id">
                            <option value="">Selecciona clasificación</option><template
                                x-for="role in (context?.capture_product_roles||[])" :key="role.id">
                                <option :value="role.id" x-text="role.name"></option>
                            </template>
                        </select></label>
                    <label>Referencia única (SKU)<input :value="captureDraft?.sku || ''"
                            @input="captureDraft.sku=$event.target.value"
                            placeholder="Se genera automáticamente al guardar" maxlength="255"></label>
                    <label>Unidad / presentación<input :value="captureDraft?.unit || ''"
                            @input="captureDraft.unit=$event.target.value" required maxlength="100"
                            placeholder="Ej. caja c/25"></label>
                    <label>Precio para esta venta (MXN)<input :value="captureDraft?.unit_price || ''"
                            @input="captureDraft.unit_price=$event.target.value" required inputmode="decimal"></label>
                    <label :hidden="!context?.can_save_prices"><input type="checkbox"
                            :checked="captureDraft?.save_price"
                            @change="captureDraft.save_price=$event.target.checked">Guardar también el precio faltante en
                        catálogo para este tipo de cliente.</label>
                    <label>Cantidad para esta venta<input :value="captureDraft?.quantity || 1"
                            @input="captureDraft.quantity=Number($event.target.value)" type="number" min="1"
                            max="999999" step="1" required></label>
                    <label><input type="checkbox" :checked="captureDraft?.identity_confirmed"
                            @change="captureDraft.identity_confirmed=$event.target.checked" required>Identifiqué el
                        artículo y verifiqué que está autorizado para venta.</label>
                    <label :hidden="!!captureDraft?.product_id"><input type="checkbox"
                            :checked="captureDraft?.duplicate_reviewed"
                            @change="captureDraft.duplicate_reviewed=$event.target.checked">Revisé las coincidencias; es un
                        producto diferente.</label>
                </fieldset>
                <p role="alert" class="error" x-text="captureError"></p>
                <p :hidden="!captureRequest">Reintenta para recuperar la misma alta antes de continuar.</p>
                <div class="actions"><button type="button" @click="closeCapture()">Volver a la venta</button><button
                        type="submit" :disabled="captureSaving"
                        x-text="captureRequest?'Recuperar artículo':'Guardar y agregar al carrito'"></button></div>
            </form>
        </dialog>
        <dialog x-ref="clientDialog" @cancel.prevent="closeClient()" aria-labelledby="client-title">
            <form @submit.prevent="submitClient()">
                <h2 id="client-title" x-text="checkoutCustomerPending ? 'Datos de venta y del cliente' : 'Datos del cliente'"></h2>
                <p>Opcionales para venta al público. Se conservan en la nota.</p><div x-show="!accountsEnabled || accountEditable"><label>Buscar cliente registrado<input
                        x-model="customerQuery" @input.debounce.250ms="findCustomers()" maxlength="100"></label><template
                    x-for="c in customerRows" :key="c.id">
                    <div><button type="button" @click="chooseCustomer(c.id)" :disabled="busy || !!customerRequest"
                            x-text="c.name"></button><button type="button" x-show="context?.can_create_customer"
                            @click="editCustomer(c.id)" :disabled="busy || !!customerRequest">Completar o editar
                            cliente</button></div>
                </template><button type="button" x-show="form.customer_id" @click="clearCustomer()">Usar datos libres
                    para venta al público</button><label x-show="customerEditId">Tipo del cliente registrado<select
                        x-model.number="form.client_type_id" :disabled="!!customerRequest">
                        <option :value="null">Selecciona</option><template
                            x-for="type in (context?.client_types||[])" :key="type.id">
                            <option :value="type.id" x-text="viewClientTypeName(type)"></option>
                        </template>
                    </select></label></div><label>Nombre<input x-ref="clientInput" x-model="form.client_name"
                        :readonly="!!customerRequest || !!form.customer_id" maxlength="255"
                        autocomplete="name"></label><label>Fecha de venta (día actual de México)<input type="date"
                        x-model="form.date" readonly required></label><label>Dirección<input x-model="form.client_address"
                        :readonly="!!customerRequest || !!form.customer_id" maxlength="255"
                        autocomplete="street-address"></label><label>Teléfono<input x-model="form.client_phone"
                        :readonly="!!customerRequest || !!form.customer_id" maxlength="100" type="tel"
                        autocomplete="tel"></label><button type="button"
                    x-show="context?.can_create_customer&&!form.customer_id&&(!accountsEnabled||accountEditable)" @click="createCustomer()"
                    :disabled="busy"
                    x-text="customerRequest?'Recuperar cliente registrado':customerEditId?'Guardar cambios del cliente registrado':'Registrar este cliente con el tipo seleccionado'"></button>
                <p role="alert" x-text="error"></p><label>Correo electrónico<input type="email"
                        x-model="form.client_email" :readonly="!!form.customer_id" maxlength="255"
                        autocomplete="email"></label><label>Permiso General<input x-model="form.client_permit"
                        maxlength="100"></label>
                <label>Peso total de la venta (kg, opcional)<input x-ref="saleWeightInput" type="text" inputmode="decimal"
                        x-model="form.total_weight_kg" maxlength="9" pattern="[0-9]{1,5}([.,][0-9]{1,3})?"
                        placeholder="Ej. 2.750" :readonly="!!pending" aria-describedby="sale-weight-help"></label>
                <p id="sale-weight-help">Captura el peso de toda la venta. Acepta hasta tres decimales, con punto o coma.</p>
                <div class="actions"><button type="button" x-show="checkoutCustomerPending" @click="closeClient()">Volver al carrito</button><button type="submit" class="primary" :disabled="busy || !!customerRequest" x-text="checkoutCustomerPending ? 'Continuar al cobro' : 'Guardar cliente y volver'"></button></div>
            </form>
        </dialog>
        @include('panel.cashier.partials.public-requests')
        <dialog x-ref="presentationDialog" aria-labelledby="presentation-title"
            @cancel.prevent="closeDialog('presentationDialog')">
            <h2 id="presentation-title">Cambiar presentación</h2>
            <p x-text="presentationLine?.name"></p><label>Presentación<select x-model="presentationChoice">
                    <option value="">Selecciona</option><template x-for="o in presentationRows"
                        :key="o.presentation_id">
                        <option :value="String(o.presentation_id)"
                            x-text="(o.presentation||o.label)+' · '+(o.requires_price?'Precio pendiente':o.unit_price+' MXN')+' · Stock: '+(o.physical_stock??'No aplicable')">
                        </option>
                    </template>
                </select></label><label>Cantidad<input type="number" min="1" max="999999"
                    x-model.number="presentationQuantity"></label><label
                x-show="presentationLine?.entered_price!=null"><input type="checkbox"
                    x-model="presentationKeepManual">Conservar precio manual para esta presentación</label>
            <p x-show="!presentationRows.length">No hay otras presentaciones activas registradas.</p>
            <p role="alert" x-text="error"></p><button class="primary" @click="applyPresentation()">Aplicar
                presentación</button><button @click="closeDialog('presentationDialog')">Cancelar</button>
        </dialog>
        <dialog x-ref="recoveryDialog" @cancel.prevent="recoveryChoice('cancel')" aria-labelledby="recovery-title">
            <h2 id="recovery-title">Tienes una venta pendiente</h2>
            <p x-text="'Cliente: '+(recoveryDraft?.client_name||'Sin cliente')"></p>
            <p
                x-text="'Creación: '+(recoveryDraft?.created_at||'')+' · Último cambio: '+(recoveryDraft?.last_activity_at||'')">
            </p>
            <p
                x-text="(recoveryDraft?.items?.length||0)+' partidas · '+(recoveryDraft?.items||[]).reduce((sum,l)=>sum+Number(l.quantity),0)+' unidades comerciales'">
            </p>
            <p
                x-text="'Importe conocido: '+money(BigInt(recoveryDraft?.totals?.known_total_cents||0))+' · Precios pendientes: '+(recoveryDraft?.items||[]).filter(l=>l.unit_price==null).length">
            </p>
            <p
                x-text="'Modalidad: '+({cash:'Contado',credit:'Crédito',consignment:'Consignación',mixed:'Mixta'}[recoveryDraft?.sale_mode]||'')">
            </p>
            <div class="actions"><button class="primary" @click="recoveryChoice('continue')"
                    :disabled="busy">Continuar venta anterior</button><button @click="recoveryChoice('suspend')"
                    :disabled="busy">Suspender e iniciar nueva venta</button><button
                    @click="recoveryChoice('discard')" :disabled="busy">Descartar venta anterior</button><button
                    @click="recoveryChoice('cancel')" :disabled="busy">Cancelar</button></div>
            <p role="alert" x-text="error"></p>
        </dialog>
        <dialog x-ref="suspendedDialog" aria-label="Ventas suspendidas">
            <h2>Ventas suspendidas de este dispositivo</h2><label>Buscar cliente<input
                    x-model="suspendedQuery"></label><template
                x-for="d in suspendedDrafts.filter(d=>!suspendedQuery||(d.client_name||'').toLowerCase().includes(suspendedQuery.toLowerCase()))"
                :key="d.uuid">
                <article>
                    <p x-text="(d.client_name||'Sin cliente')+' · '+d.item_count+' partidas · '+d.last_activity_at"></p>
                    <p x-text="'Vendedor #'+d.owner_id+' · Dispositivo '+d.device_id"></p><button
                        @click="restoreSuspended(d.uuid)" :disabled="busy">Recuperar</button><button
                        @click="discardSuspended(d.uuid)" :disabled="busy">Descartar</button>
                </article>
            </template>
            <p x-show="!suspendedDrafts.length">No tienes ventas suspendidas en este dispositivo.</p>
            <details x-show="legacyDrafts.length">
                <summary>Recuperar ventas anteriores sin dispositivo</summary>
                <p>Solo se vinculan a este dispositivo al recuperarlas explícitamente.</p><template
                    x-for="d in legacyDrafts" :key="d.uuid"><button @click="restoreSuspended(d.uuid,true)"
                        :disabled="busy"
                        x-text="'Recuperar '+(d.client_name||'Sin cliente')+' · '+d.created_at"></button></template>
            </details>
            <p role="alert" x-text="error"></p><button @click="closeDialog('suspendedDialog')">Cerrar</button>
        </dialog>
        <dialog x-ref="operationDialog" class="operation-options" @cancel.prevent="closeDialog('operationDialog')"
            aria-labelledby="operation-title">
            <h2 id="operation-title">Opciones del punto de venta</h2>
            <div data-ui-slot="operations"></div><button class="mobile-only" @click="toggleAccessibility()"
                :aria-pressed="prefs.enabled">Accesibilidad</button>
            <p>{{ auth()->user()->name }}</p>
            <p :hidden="!canRecord" x-text="context?.season_name||'Temporada actual'" role="status"></p>
            <p x-show="canRecord && (context?.commercial_seasons||[]).length===1"
                x-text="'Responsable: '+(context?.commercial_seasons?.[0]?.principal_name||'')"></p>
            <label :hidden="!canRecord || (context?.commercial_seasons || []).length <= 1">Responsable de crédito,
                consignación y abonos<select x-model.number="form.season_id"
                    @change="commercialAccountId=(context?.commercial_seasons||[]).find(s=>Number(s.id)===Number(form.season_id))?.account_id||null"
                    :disabled="locked">
                    <option :value="null">Selecciona al responsable</option><template
                        x-for="s in (context?.commercial_seasons||[])" :key="s.id">
                        <option :value="s.id" x-text="s.principal_name"></option>
                    </template>
                </select></label><button :hidden="!context?.can_record_season_payment"
                @click="closeDialog('operationDialog');openSeasonPayment()" :disabled="locked">Registrar abono de
                temporada</button>
            <p role="status"
                x-text="draftSaving?'Guardando venta…':draftError||(draftUnsaved?'Cambios pendientes de guardar':'Venta guardada')">
            </p>
            <p x-text="status"></p>
            <div class="actions"><button x-show="context?.can_manage_public_catalog"
                    @click="closeDialog('operationDialog');openPublicConfig()">Configurar catálogo, entregas y
                    pagos</button><button @click="closeDialog('operationDialog');suspendSale()"
                    :disabled="locked || !form.items.length">Suspender venta</button><button
                    @click="closeDialog('operationDialog');accountsEnabled?showDialog('accountsDialog'):listSuspended()"
                    :disabled="locked">Ventas
                    suspendidas</button><button @click="closeDialog('operationDialog');fullscreen()">Pantalla
                    completa</button><button @click="closeDialog('operationDialog');openSettings()">Ajustes de
                    visualización</button><button :hidden="!(viewOwn || reviewEnabled)"
                    @click="closeDialog('operationDialog');history=!history;selected=null;if(history)run(()=>load())"
                    x-text="history?'Volver al catálogo':'Historial y comprobantes'"></button><button
                    @click="toggleSaleMode()" x-text="saleMode?'Salir del modo venta':'Modo venta'"></button><button
                    @click="closeDialog('operationDialog');openCapture()"
                    :hidden="!(context?.can_capture_products ?? context?.can_configure_products)"
                    :disabled="locked || !form.warehouse_location_id">Agregar producto</button><a href="/workspace"
                    class="action" @click="leavePos($event)">Regresar a mis módulos</a></div><button class="primary"
                @click="closeDialog('operationDialog')">Volver a la venta</button>
        </dialog>
        <dialog x-ref="filtersDialog" @cancel.prevent="closeDialog('filtersDialog')" aria-labelledby="filters-title">
            <h2 id="filters-title">Filtros del catálogo</h2>
            <div class="catalog-filters">
                <div class="groups" role="group" aria-label="Grupo de productos"><template
                        x-for="g in [{id:'all',name:'Todos'},{id:'toy',name:'Juguetería'},{id:'event',name:'Eventos'},{id:'unclassified',name:'Otros'}]"
                        :key="g.id"><button @click="changeGroup(g.id)" :aria-pressed="group === g.id"
                            :disabled="busy" x-text="g.name"></button></template></div><label>Categoría<select
                        x-model="category" @change="changeCategory()" :disabled="busy">
                        <option value="">Todas las categorías</option><template
                            x-for="c in (context?.categories||[])" :key="c.id">
                            <option :value="c.id" x-text="c.name"></option>
                        </template>
                    </select></label>
            </div><button class="primary" @click="closeDialog('filtersDialog')">Ver productos</button>
        </dialog>
        <dialog x-ref="productInfoDialog" @cancel.prevent="closeDialog('productInfoDialog')"
            aria-labelledby="product-info-title">
            <h2 id="product-info-title">Información del artículo</h2><template x-if="productInfo">
                <div>
                    <p x-text="productInfo.name"></p>
                    <p x-text="'Referencia: '+(offer(productInfo).reference||productInfo.sku||'Sin configurar')"></p>
                    <p x-show="offer(productInfo).tracks_inventory===false">Sin seguimiento de inventario. Las existencias
                        no se controlan para esta presentación.</p>
                    <p x-show="offer(productInfo).tracks_inventory!==false"
                        x-text="offer(productInfo).availability_label||''"></p>
                    <p class="warning"
                        x-text="(offer(productInfo).sale_blockers||productInfo.sale_blockers||[]).join(' ')"></p>
                </div>
            </template>
            <fieldset x-show="context?.can_manage_public_catalog">
                <legend>Fotografía del catálogo público</legend>
                <p>Los productos vendibles del POS aparecen automáticamente con su precio público. Esta autorización solo
                    controla la fotografía.</p><label>Referencia de autorización<input x-model="publicProductReference"
                        maxlength="500"></label><label><input type="checkbox" x-model="publicImageApproved">Fotografía
                    con derechos confirmados para publicación</label><button @click="approvePublicProduct(true)"
                    :disabled="busy">Guardar autorización de fotografía</button><button
                    @click="approvePublicProduct(false)" :disabled="busy">Retirar fotografía pública</button>
            </fieldset><button class="primary" @click="closeDialog('productInfoDialog')">Volver al catálogo</button>
        </dialog>
        <dialog x-ref="settingsDialog" class="settings" @cancel.prevent="closeSettings()"
            aria-labelledby="settings-title">
            <h2 id="settings-title">Visualización y accesibilidad</h2>
            <div class="preset-options" role="group" aria-label="Densidad del catálogo"><template
                    x-for="d in [{id:'compact',name:'Compacta'},{id:'normal',name:'Normal'},{id:'accessible',name:'Accesible'},{id:'list',name:'Lista'}]"
                    :key="d.id"><button @click="setDensity(d.id)" :aria-pressed="density === d.id"
                        x-text="d.name"></button></template><button @click="setPreset('xl')"
                    :aria-pressed="visualMode === 'xl'">Accesible XL</button></div>
            <div class="settings-grid"><label><input type="checkbox" x-model="prefs.enabled"
                        @change="preference()">Accesibilidad visual</label><label>Tema<select x-model="prefs.theme"
                        @change="preference()">
                        <option value="dark">Oscuro</option>
                        <option value="light">Claro</option>
                    </select></label><label><input type="checkbox" x-model="prefs.contrast" @change="preference()">Alto
                    contraste</label><label>Tamaño de tarjetas<select x-model.number="prefs.size" @change="preference()">
                        <option :value="0">Grande</option>
                        <option :value="1">Muy grande</option>
                        <option :value="2">Accesibilidad máxima</option>
                    </select></label><label>Tamaño de texto<select x-model.number="prefs.text" @change="preference()">
                        <option :value="1">100 %</option>
                        <option :value="1.25">125 %</option>
                        <option :value="1.5">150 %</option>
                    </select></label><label>Imágenes<select x-model.number="prefs.image" @change="preference()">
                        <option :value=".75">Compactas</option>
                        <option :value="1">Normales</option>
                        <option :value="1.25">Grandes</option>
                    </select></label><label>Botones<select x-model.number="prefs.buttons" @change="preference()">
                        <option :value="1">Normal</option>
                        <option :value="1.15">Grandes</option>
                        <option :value="1.3">Extra grandes</option>
                    </select></label><label>Columnas (adaptadas a pantalla)<select x-model.number="prefs.columns"
                        @change="preference()"><template x-for="n in [0,1,2,3,4,5,6]">
                            <option :value="n" x-text="n||'Automáticas'"></option>
                        </template></select></label><label><input type="checkbox" x-model="prefs.sound"
                        @change="preference()">Sonido de confirmación</label><label><input type="checkbox"
                        x-model="prefs.haptic" @change="preference()">Vibración, si está disponible</label></div>
            <p>Los cambios se aplican al catálogo, carrito, cobro y comprobantes, conservando esta venta.</p>
            <p role="alert" x-text="prefError"></p><button @click="closeSettings()" class="primary">Volver a la
                venta</button>
        </dialog>
        <dialog x-ref="seasonPaymentDialog" aria-label="Abono de temporada">
            <h2>Abono a la cuenta de temporada</h2><template x-if="seasonPayment">
                <fieldset :disabled="busy || !!seasonPaymentRequest || !!seasonPaymentReceipt"><label>Importe MXN<input
                            inputmode="decimal" x-model="seasonPayment.amount"></label><label>Fecha<input type="date"
                            x-model="seasonPayment.date"></label><label>Medio<select x-model="seasonPayment.method">
                            <option value="cash">Efectivo</option>
                            <option value="transfer">Transferencia</option>
                        </select></label></fieldset>
            </template><button x-show="seasonPaymentReceipt"
                @click="seasonPaymentReceipt=null;seasonPaymentRequest=null;seasonPayment={location_id:form.warehouse_location_id,season_id:form.season_id,date:form.date,amount:'',method:'cash',reference:''}">Registrar
                otro abono</button>
            <p x-show="seasonPaymentReceipt"
                x-text="seasonPaymentReceipt?.status==='pending_review'?seasonPaymentReceipt.message:'Abono confirmado: '+(seasonPaymentReceipt?.folio||'')">
            </p>
            <p role="alert" x-text="error"></p><button @click="recordSeasonPayment()"
                :disabled="busy || !!seasonPaymentReceipt"
                x-text="seasonPaymentRequest?'Recuperar mismo abono':'Registrar abono'"></button><button
                @click="closeDialog('seasonPaymentDialog')" :disabled="busy || !!seasonPaymentRequest">Cerrar</button>
        </dialog>
        @include('panel.cashier.partials.qr-payments')
        @include('panel.cashier.partials.receivables')
        <dialog x-ref="paymentDialog" class="payment-dialog" @cancel.prevent="closePayment()"
            aria-labelledby="payment-title">
            <p role="status" x-show="draftOnlinePayment?.status==='approved'">Este pedido ya tiene un pago confirmado.
                Confirma la entrega sin recibir otro pago.</p>
            <h2 id="payment-title" x-text="form.sale_mode==='credit' ? 'Confirmar venta a crédito' : (dueNow===0n ? 'Confirmar venta' : 'Cobrar venta')"></h2>
            <p class="payment-credit-summary" x-show="form.sale_mode==='credit'" x-text="'Importe a crédito: '+money(total-dueNow)+' MXN. Este importe queda pendiente en la cuenta del cliente.'"></p>
            <p x-show="dueNow===0n">No se requiere recibir dinero para finalizar esta operación.</p>
            <p>Total por cobrar</p><strong class="payment-total" x-text="money(dueNow)+' MXN'"></strong>
            <p class="status" role="status" x-show="paymentMethod==='pending'">Se registrará la venta y la salida de inventario. No se registra dinero recibido. El total, incluido el envío, quedará pendiente de cobro.</p>
            <fieldset class="payment-methods" :hidden="dueNow===0n" :disabled="!!pending || busy || qrBusy">
                <legend>Método de pago</legend>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='cash' }"><input type="radio"
                        name="pos-payment-method" value="cash" x-model="paymentMethod"
                        @change="transferReceived='0.00'"><span
                        aria-hidden="true">$</span><span><strong>Efectivo</strong><small>Cobro en
                            caja</small></span></label>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='point' }"><input type="radio"
                        name="pos-payment-method" value="point" x-model="paymentMethod"
                        :disabled="form.sale_mode !== 'cash'" @change="setQrCombined(true);loadDecorationState()"><span
                        aria-hidden="true">▣</span><span><strong>Tarjeta</strong><small>Terminal
                            Point · También permite combinar pagos</small></span></label>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='transfer' }"><input
                        type="radio" name="pos-payment-method" value="transfer" x-model="paymentMethod"
                        @change="cashReceived='0.00'"><span
                        aria-hidden="true">⇄</span><span><strong>Transferencia</strong><small>Depósito
                            bancario</small></span></label>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='mixed' }"><input type="radio"
                        name="pos-payment-method" value="mixed" x-model="paymentMethod"><span
                        aria-hidden="true">＋</span><span><strong>Efectivo + transferencia</strong><small>Pago
                            combinado</small></span></label>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='multiple' }"><input type="radio" name="pos-payment-method" value="multiple" x-model="paymentMethod" :disabled="form.sale_mode!=='cash'"><span aria-hidden="true">＋</span><span><strong>Combinar pagos</strong><small>Efectivo, tarjeta externa y transferencia</small></span></label>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='qr' }"><input type="radio"
                        name="pos-payment-method" value="qr" x-model="paymentMethod"
                        :disabled="!qrEnabled || form.sale_mode!=='cash'"><span
                        aria-hidden="true">▦</span><span><strong>Mercado Pago QR</strong><small>Integración
                            anterior</small></span></label>
                <label class="payment-method" :class="{ 'is-selected': paymentMethod==='decoration_qr' }"><input
                        type="radio" name="pos-payment-method" value="decoration_qr" x-model="paymentMethod"
                        :disabled="!decorationPaymentsEnabled || form.sale_mode!=='cash'"><span
                        aria-hidden="true">↗</span><span><strong>Mercado Pago en línea</strong><small>Cuenta
                            OAuth</small></span></label>
                <label class="payment-method" :class="{'is-selected':paymentMethod==='pending'}" x-show="canDeferDeliveryPayment() || paymentMethod==='pending'">
                    <input type="radio" name="pos-payment-method" value="pending" x-model="paymentMethod" :disabled="!canDeferDeliveryPayment()" @change="selectDeferredDeliveryPayment()">
                    <span aria-hidden="true">◷</span><span><strong>Pendiente de pago</strong><small>Envío a domicilio · Deuda por cobrar</small></span>
                </label>
            </fieldset><label x-show="dueNow>0n && ['transfer','mixed','multiple'].includes(paymentMethod)">Transferencia recibida
                (MXN)<input inputmode="decimal" x-model="transferReceived" :readonly="!!pending || busy"></label><label
                x-show="dueNow>0n && ['transfer','mixed','multiple'].includes(paymentMethod)">Referencia opcional<input
                    x-model="transferReference" :readonly="!!pending || busy" maxlength="255"></label><label
                x-show="dueNow>0n && !['qr','decoration_qr','point','pending'].includes(paymentMethod)">Efectivo recibido (MXN)<input
                    x-ref="cashInput" type="text" inputmode="decimal" x-model="cashReceived"
                    :readonly="!!pending || busy || paymentMethod === 'transfer'" autocomplete="off"
                    @keydown.enter.prevent="confirmPayment()"></label>
            <section x-show="paymentMethod==='multiple'" class="qr-plan">
                <p>Captura lo recibido por cada medio. Puedes combinar dos o tres; usa cero en los que no apliquen.</p>
                <label>Tarjeta ya cobrada en terminal externa (MXN)<input type="text" inputmode="decimal" x-model="cardReceived" :readonly="!!pending || busy"></label>
                <label>Referencia del comprobante de tarjeta<input x-model="cardReference" maxlength="150" :readonly="!!pending || busy"></label>
                <label><input type="checkbox" x-model="cardPaymentConfirmed" :disabled="!!pending || busy">Verifiqué el pago aprobado en la terminal externa</label>
                <p>No captures números de tarjeta. La referencia corresponde a un cobro que ya aprobó la terminal externa.</p>
                <button type="button" @click="paymentMethod='point';setQrCombined(true);loadDecorationState()" :disabled="!!pending || busy">Combinar efectivo con tarjeta Point</button>
            </section>
            <div class="cash-suggestions"
                :hidden="dueNow===0n || !!pending || paymentMethod === 'transfer' || ['qr', 'decoration_qr', 'point', 'pending'].includes(paymentMethod)">
                <template x-for="value in cashSuggestions" :key="value"><button
                        @click="cashReceived=money(value).slice(1)" :disabled="busy"
                        x-text="BigInt(value)===total?'Pago exacto':money(value)"></button></template>
            </div>
            <p x-show="dueNow>0n && !['qr','decoration_qr','point','pending'].includes(paymentMethod)" class="payment-change" role="status"
                x-text="cashShortage>0n?'Faltan '+money(cashShortage):'Cambio a entregar: '+money(change)"></p>
            <div :hidden="!['qr', 'decoration_qr', 'point'].includes(paymentMethod)" class="qr-combined-choice">
                <label><input type="checkbox" :checked="qrCombined" @change="setQrCombined($event.target.checked)"
                        :disabled="qrBusy"> Combinar métodos de pago</label>
                <div class="qr-plan" :hidden="!qrCombined">
                    <p>Indica los importes que se cobrarán por separado.</p>
                    <label>Efectivo por cobrar (MXN)<input x-model="qrCashPlan" inputmode="decimal"
                            :disabled="qrBusy"></label>
                    <label>Transferencia por verificar (MXN)<input x-model="qrTransferPlan" inputmode="decimal"
                            :disabled="qrBusy"></label>
                    <label :hidden="!Number(qrTransferPlan.replace(',', '.'))">Referencia de transferencia<input
                            x-model="qrReference" maxlength="150" :disabled="qrBusy"></label>
                </div>
                <p class="point-electronic-total"
                    x-text="(paymentMethod==='point'?'A la terminal: ':'Pago electrónico: ')+pointElectronicAmountLabel()">
                </p>
            </div>
            <p role="alert" class="error" x-text="paymentError||error"></p>
            <p :hidden="!pending">La solicitud está protegida: reintenta para recuperar el mismo comprobante.</p>
            <section :hidden="!(paymentMethod === 'point')" id="point-payment-status" class="point-payment-status"
                aria-label="Estado de la terminal" aria-live="polite" aria-atomic="true"
                :data-tone="pointPaymentPresentation().tone" :data-state="pointPaymentPresentation().code">
                <p class="point-terminal-label">Terminal de esta caja</p>
                <strong data-point-state-title x-text="pointPaymentPresentation().title"></strong>
                <p data-point-state-description x-text="pointPaymentPresentation().description"></p>
                <button type="button" :disabled="qrBusy || pointStateLoading" @click="loadDecorationState()">Volver a
                    consultar</button>
            </section>
            <label><input type="checkbox" x-model="printReceiptOnConfirm" :disabled="!!pending || checkoutConfirming"> Imprimir nota al confirmar</label><p>También puedes enviar la nota por WhatsApp al finalizar la venta.</p>
            <div class="actions">
                <button @click="closePayment()" :disabled="busy || checkoutConfirming || !!pending">Volver al carrito</button>
                <button x-show="['qr','decoration_qr','point'].includes(paymentMethod)" class="primary"
                    @click="generateQrPayment()"
                    :aria-describedby="paymentMethod === 'point' ? 'point-payment-status' : null"
                    :disabled="qrBusy || (paymentMethod==='point' && (pointStateLoading || !pointTerminal || pointTerminal.busy ||
                    Number(pointTerminal.location_id) !== Number(form.warehouse_location_id)))"
                    x-text="qrBusy?'Preparando…':paymentMethod==='point'?'Cobrar '+pointElectronicAmountLabel():'Generar QR'"></button>
                <button x-show="!['qr','decoration_qr','point'].includes(paymentMethod)" class="primary"
                    @click="confirmPayment()" :disabled="busy || checkoutConfirming || (!pending && paymentMethod!=='pending' && cashShortage > 0n)"
                    x-text="consignmentMode?'Entregar a consignación':(pending?'Recuperar comprobante':(form.sale_mode==='credit'?'Confirmar venta a crédito':(paymentMethod==='pending'?'Registrar venta pendiente de pago':(dueNow===0n?'Confirmar venta':'Confirmar cobro'))))"></button>
            </div>
        </dialog>
        <dialog x-ref="priceDialog" @close="onPriceDialogClosed()" @cancel.prevent="cancelPrice()" class="price-dialog"
            aria-labelledby="pos-price-title">
            <form @submit.prevent="confirmPrice()">
                <h2 id="pos-price-title">Revisar precio e inventario</h2>
                <img :hidden="!priceDraft?.product.image_url" :src="priceDraft?.product.image_url || ''"
                    alt="Fotografía del producto" class="resolution-photo" x-on:error="$event.target.hidden=true">
                <p x-text="priceDraft?.product.name"></p>
                <p
                    x-text="'REF / código: '+(priceDraft?.offer.reference||priceDraft?.offer.barcode||priceDraft?.product.sku||'Sin código registrado')">
                </p>
                <p
                    x-text="(priceDraft?.offer.presentation||priceDraft?.offer.label||'')+' · Cantidad: '+(priceDraft?.amount||1)">
                </p>
                <p x-text="priceDraft?.stock.location"></p>
                <p :hidden="!priceDraft?.stock.tracks && !priceDraft?.stock.untracked"
                    x-text="priceDraft?stockMessage(priceDraft.stock):''" role="status"></p>
                <p
                    x-text="'Precio original aplicable: '+(priceDraft?.offer.requires_price?'Precio pendiente':money(cents(priceDraft?.offer.unit_price||'0')))">
                </p>
                <label>Precio unitario de esta presentación (MXN)<input x-ref="priceInput" type="text"
                        inputmode="decimal" x-model="priceInput" autocomplete="off"
                        :readonly="!!priceDraft?.request || (cents(priceDraft?.offer.unit_price || '0') > 0n && !context
                            ?.can_override_prices)"
                        :disabled="priceSaving" :aria-invalid="!!priceError"
                        aria-describedby="pos-price-help pos-price-error"></label>
                <p
                    x-text="/^\d{1,9}(?:[.,]\d{1,2})?$/.test(priceInput)?'Subtotal: '+money(cents(String(priceInput).replace(',','.'))*BigInt(priceDraft?.amount||1)):'Subtotal: precio pendiente'">
                </p>
                <p
                    x-text="priceDraft?.current_price==null?'Precio aplicado: pendiente':'Precio aplicado: '+money(cents(priceDraft.current_price))">
                </p><label>Motivo del ajuste (opcional)<input x-model="priceReason" maxlength="500"
                        :disabled="priceSaving"></label><button type="button"
                    @click="priceInput=priceDraft.offer.unit_price;priceReason='Restaurar precio aplicable'"
                    :disabled="priceSaving || priceDraft?.offer.requires_price">Restaurar precio original</button>
                <p id="pos-price-help">El precio temporal se aplica únicamente a esta venta. Guardar en catálogo requiere
                    permiso de administración de productos.</p>
                <a class="action"
                    :hidden="!context?.can_regularize_inventory || context?.can_request_stock || !priceDraft?.stock.warning || !
                        priceDraft?.stock.tracks"
                    :href="'/panel/inventories?product_id=' + (priceDraft?.offer.product_id || priceDraft?.product.id) +
                    '&location_id=' + form.warehouse_location_id"
                    target="_blank" rel="noopener">Regularizar inventario sin cerrar esta venta</a>
                <details :hidden="!context?.can_request_stock || !priceDraft?.stock.warning || !priceDraft?.stock.tracks">
                    <summary>Solicitar regularización de inventario</summary><label><span
                            x-text="'Conteo físico real en '+(priceDraft?.offer.inventory_unit||'unidades de inventario')"></span><input
                        type="text" inputmode="decimal" x-model="stockCount"
                        @keydown.enter.prevent="requestStockCount()" :readonly="!!priceDraft?.stockRequest"
                        :disabled="stockSaving"></label><label>Motivo del conteo<input x-model="stockReason"
                            @keydown.enter.prevent="requestStockCount()" :readonly="!!priceDraft?.stockRequest"
                            :disabled="stockSaving"></label><button type="button" @click="requestStockCount()"
                        :disabled="stockSaving">Solicitar ajuste para revisión</button>
                    <p role="status" x-text="stockStatus"></p>
                    </details>
                    <a class="action" :hidden="!context?.can_configure_products || !priceDraft?.stock.untracked"
                        :href="'/settings/products?product_id=' + (priceDraft?.offer.product_id || priceDraft?.product.id)"
                        target="_blank" rel="noopener">Configurar control de inventario</a>
                    <p id="pos-price-error" class="error" :hidden="!priceError" x-text="priceError"
                        role="alert">
                    </p>
                    <div class="actions"><button type="button" @click="cancelPrice()">Cancelar</button><button
                            type="button" @click="pendingPrice()" :disabled="false">Agregar con precio
                            pendiente</button><button type="submit" :disabled="false">Usar precio solo para esta
                            venta</button><button type="button" x-show="priceDraft?.request"
                            @click="retryCatalogPrice(false)" :disabled="priceSaving">Reintentar guardar
                            precio</button><button type="button" x-show="!priceDraft?.offer.requires_price"
                            @click="existingPrice()">Agregar con precio existente</button><button type="button"
                            @click="confirmPrice(true)"
                            :hidden="!context?.can_save_prices || cents(priceDraft?.offer.unit_price || '0') > 0n || (form
                                .client_type_id && (priceDraft?.offer.price_tier || priceDraft?.offer
                                    .key) !== 'unit')"
                            :disabled="priceSaving">Agregar y guardar precio</button></div>
            </form>
        </dialog>
    </section>
@endsection
