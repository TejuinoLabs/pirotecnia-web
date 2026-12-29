@extends('templates.adminlte')
@section('content')
<div class="catalog-page price-workbook" x-data="priceWorkbookImport()" data-csrf="{{ csrf_token() }}" :aria-busy="busy">
    <a href="{{ route('settings.products.price-matrix') }}" class="pw-back"><span aria-hidden="true">←</span> Presentaciones y precios</a>
    <header class="pw-heading"><div><p class="pw-eyebrow">Catálogo · Importación</p><h1>Importar productos, precios y existencias Excel</h1><p>Carga tu lista de precios o control de polvorín, relaciona los artículos y revisa los cambios antes de confirmar.</p></div><span class="pw-file-badge">Excel · .xlsx</span></header>
    <ol class="pw-steps" aria-label="Progreso de la importación">
        <li :aria-current="step===1?'step':null" :class="{'is-complete':step>1}"><span class="pw-step-number">1</span><div><strong>Cargar archivo</strong><small>Selecciona tu lista Excel</small></div></li>
        <li :aria-current="step===2?'step':null" :class="{'is-complete':step>2}"><span class="pw-step-number">2</span><div><strong>Relacionar artículos</strong><small>Asigna tarifas y presentaciones</small></div></li>
        <li :aria-current="step===3?'step':null"><span class="pw-step-number">3</span><div><strong>Revisar e importar</strong><small>Confirma los cambios</small></div></li>
    </ol>
    <div role="alert" tabindex="-1" x-ref="feedback" class="pw-notice pw-notice--error" x-show="feedbackError||rowIssues.length" x-cloak>
        <p x-text="rowIssues.length ? rowIssues.length+' artículos requieren revisión. Aparecen primero en el listado.' : feedbackError"></p>
        <ul class="pw-error-list"><template x-for="issue in rowIssues" :key="issue.row"><li>
            <button type="button" class="pw-error-link" @click="goToRow(issue.row)" x-text="'Fila '+issue.row+' · '+issue.name+' → Corregir'"></button>
            <template x-for="message in issue.messages" :key="message"><p class="pw-muted" x-text="message"></p></template>
        </li></template></ul>
    </div>
    <div role="status" class="pw-notice" x-show="status" x-cloak x-text="status"></div>
    <p role="status" class="pw-notice" x-show="busy" x-cloak x-text="pending ? 'Importando productos, precios y existencias… El proceso puede tardar unos minutos. Mantén esta pantalla abierta.' : 'Procesando la solicitud…'"></p>
    <p role="status" class="pw-notice pw-notice--warning" x-show="pending" x-cloak>El guardado está pendiente de confirmación. Usa “Recuperar mismo guardado” para consultar el resultado.</p>

    <details class="pw-card pw-upload" open :open="!source">
        <summary><span class="pw-document-icon" aria-hidden="true">XLSX</span><span class="pw-upload-title"><strong>Archivo de precios</strong><small x-text="source ? (file?.name || 'Archivo cargado') : 'Lista de Precios y Existencias'"></small></span><span class="pw-badge" x-show="source" x-cloak>Cargado</span><span class="pw-disclosure" aria-hidden="true">⌄</span></summary>
        <div class="pw-upload-layout">
            <fieldset :disabled="locked" class="pw-upload-box">
                <span class="material-symbols-outlined pw-upload-icon" aria-hidden="true">upload_file</span>
                <h2>Selecciona tu lista de precios</h2>
                <p>Un archivo Excel con los costos y las cuatro tarifas de venta.</p>
                <label for="price-workbook-file" class="sr-only">Seleccionar archivo Excel</label>
                <input id="price-workbook-file" type="file" accept=".xlsx" @change="file=$event.target.files[0]" class="pw-file-input" aria-describedby="price-file-help">
                <label class="pw-field">Costo en el control de polvorín<select x-model="costColumn" class="pw-input"><option value="">Selecciona si cargas un control de polvorín</option><option value="B">B · Nvos precios distribuidor</option><option value="C">C · PRECIO</option></select></label>
                <p id="price-file-help" class="pw-muted">Formato .xlsx · Hasta 2 MB · Primera hoja del archivo</p>
                <button type="button" class="pw-button pw-button--primary" @click="upload()" :disabled="locked||!file"><span class="material-symbols-outlined" aria-hidden="true">upload</span><span x-text="busy ? 'Revisando archivo…' : 'Cargar y revisar archivo'"></span></button>
                <p class="pw-upload-caption">Los cambios se aplican después de tu confirmación.</p>
            </fieldset>
            <aside class="pw-format" aria-labelledby="price-format-title">
                <h2 id="price-format-title">Así debe venir tu Excel</h2><p>Conserva las columnas de la lista original.</p>
                <dl class="pw-columns">
                    <div><dt>A</dt><dd>Nombre del artículo</dd></div><div class="pw-column-cost"><dt>C</dt><dd>Costo de compra <small>Precio nosotros / Precio por pieza</small></dd></div>
                    <div><dt>E</dt><dd>Mayoreo</dd></div><div><dt>F</dt><dd>Mayoreo crédito</dd></div><div><dt>G</dt><dd>Medio mayoreo</dd></div><div><dt>H</dt><dd>Público</dd></div>
                </dl>
                <p>También se admite Control Polvorín: A producto, B o C costo, D existencia, F menudeo, G medio mayoreo, H mayoreo e I especial. TOTAL y las hojas de entradas y salidas no se importan.</p><details class="pw-format-help"><summary>Importes y fórmulas admitidos</summary><p>Usa importes positivos con hasta dos decimales. También puedes multiplicar el costo de la misma fila, por ejemplo <code>=C2*1.7</code>. Se admiten hasta 500 artículos.</p></details>
            </aside>
        </div>
    </details>
    <p class="pw-preserved"><span class="material-symbols-outlined" aria-hidden="true">verified_user</span>Las existencias se modifican solo si eliges importarlas. Las ventas anteriores se conservan.</p>

    <template x-if="source"><section class="pw-notice" aria-label="Avance de vinculaciones">
        <div class="pw-matches-toolbar"><div><strong>Tu avance de vinculación</strong><p role="status" x-text="savingDraft?'Guardando avance…':draftDirty||draftPending?'Hay cambios por guardar.':savedAt?'Avance guardado en tu cuenta.':'Guarda para retomar después.'"></p><p class="pw-muted">Se guarda automáticamente. También puedes guardarlo aquí y volver a subir el archivo para continuar. Esto todavía no aplica precios.</p></div>
        <button type="button" class="pw-button" @click="persistProgress()" :disabled="locked||draftConflict||(!draftDirty&&!draftPending)" x-text="savingDraft?'Guardando…':draftPending?'Reintentar guardar avance':'Guardar avance'"></button></div>
        <p role="alert" class="pw-pending" x-show="draftError" x-text="draftError"></p>
        <button type="button" class="pw-button" x-show="draftConflict" @click="upload(true)" :disabled="locked||!file">Recuperar avance guardado</button>
    </section></template>

    <template x-if="source&&!review"><section class="pw-stage" aria-labelledby="price-matches-title">
        <header class="pw-section-heading"><div><p class="pw-eyebrow">Paso 2</p><h2 id="price-matches-title">Relaciona las tarifas y los artículos</h2><p x-text="source.matches.length+' artículos detectados · '+source.skipped+' encabezados, continuaciones o filas vacías omitidas'"></p></div></header>
        <template x-for="error in source.errors" :key="error.row"><p role="alert" class="pw-notice pw-notice--error" x-text="'Fila '+error.row+': '+error.message"></p></template>
        <p class="pw-notice pw-notice--warning" x-show="source.errors.length">Corrige las filas indicadas en el Excel y vuelve a cargar el archivo para continuar.</p>
        <section class="pw-card pw-settings" aria-labelledby="price-types-title">
            <h3 id="price-types-title">¿A qué tipo de cliente corresponde cada tarifa?</h3><p class="pw-muted">Asigna un tipo distinto a cada tarifa. Los costos y precios vacíos conservan los valores actuales.</p>
            <fieldset :disabled="locked" class="pw-fields pw-fields--four">
                <template x-for="[key,label] in Object.entries(source.labels)" :key="key"><label class="pw-field"><span x-text="label"></span><select x-model="types[key]" class="pw-input"><option value="">Selecciona un tipo</option><template x-for="type in source.types" :key="type.id"><option :value="type.id" x-text="type.name"></option></template></select></label></template>
            </fieldset>
        </section>
        <template x-if="source.format==='polvorin'"><section class="pw-card pw-settings" aria-labelledby="polvorin-stock-title">
            <h3 id="polvorin-stock-title">Existencias del polvorín</h3>
            <p class="pw-notice pw-notice--warning">Se leen los resultados guardados en Excel, incluidas las fórmulas de existencia. Recalcula y guarda el archivo antes de cargarlo. Las entradas y salidas históricas no se vuelven a registrar.</p>
            <p class="pw-muted" x-text="'Columna de costo elegida: '+source.cost_column+'. Los costos y saldos vacíos se conservan; un saldo cero sí se aplica.'"></p>
            <fieldset :disabled="locked" class="pw-fields">
                <label class="pw-field" x-show="source.can_import_stock"><span><input type="checkbox" x-model="stock.apply"> Importar D · EXISTENCIA como saldo final de un conteo físico</span></label>
                <label class="pw-field" x-show="stock.apply">Polvorín o almacén de destino<select class="pw-input" x-model="stock.location_id"><option value="">Selecciona la ubicación</option><template x-for="location in source.locations" :key="location.id"><option :value="location.id" x-text="location.name"></option></template></select></label>
            </fieldset>
            <p class="pw-muted">El saldo sustituye la existencia actual de cada referencia seleccionada en esa ubicación, sin sumarla ni convertir cajas a piezas.</p>
        </section></template>
        <details class="pw-card pw-new-settings">
            <summary><span><strong>Configuración de artículos nuevos</strong><small>Tipo, unidad y estado de las altas</small></span><span class="pw-disclosure" aria-hidden="true">⌄</span></summary>
            <div class="pw-details-body">
                <fieldset :disabled="locked" class="pw-fields pw-fields--three">
                    <label class="pw-field">Tipo de artículo predeterminado<select x-model="newProduct.product_role_id" class="pw-input"><option value="">Selecciona un tipo para las altas</option><template x-for="role in source.roles" :key="role.id"><option :value="role.id" x-text="role.name"></option></template></select></label>
                    <label class="pw-field">Unidad predeterminada<input x-model="newProduct.unit" maxlength="100" class="pw-input"></label>
                    <label class="pw-check"><input type="checkbox" x-model="newProduct.active"><span><strong>Crear activos para operaciones</strong><small>Sin marcar, las altas quedan inactivas.</small></span></label>
                </fieldset>
                <p class="pw-muted">Puedes ajustar el tipo y la unidad por fila. Los artículos mantienen la revisión documental y se publican por separado.</p>
            </div>
        </details>
        <div class="pw-matches-toolbar"><div><h3>Artículos del archivo</h3><p>Las coincidencias únicas quedan vinculadas. Primero aparecen los pendientes; elige entre sus coincidencias o cambia la búsqueda.</p></div><button type="button" class="pw-button" @click="prepareNew()" :disabled="locked">Preparar artículos sin coincidencia como nuevos</button></div>
        <div class="pw-selection-summary" role="status"><span><strong x-text="selected.length"></strong> seleccionados</span><span><strong x-text="creating"></strong> nuevos</span><span><strong x-text="source.matches.filter(row=>row.presentation_id&&!row.create).length"></strong> vinculados</span><span :class="{'pw-pending':unmatched>0}"><strong x-text="unmatched"></strong> pendientes de vincular</span></div>
        <template x-for="row in visible" :key="row.row"><article class="pw-card pw-article" :class="{'pw-article--omitted':!row.selected,'pw-article--error':rowMessages(row).length}" :id="'pw-row-'+row.row" tabindex="-1">
            <header class="pw-article-heading"><label class="pw-check"><input type="checkbox" x-model="row.selected" :disabled="locked"><span><small x-text="'Fila '+row.row"></small><strong x-text="row.name"></strong></span></label><span class="pw-badge" :class="{'pw-badge--pending':row.selected&&!row.create&&!row.presentation_id}" x-text="!row.selected?'Omitido':row.create?'Artículo nuevo':row.presentation_id?'Vinculado':'Por vincular'"></span></header>
            <template x-for="message in rowMessages(row)" :key="message"><p class="pw-notice pw-notice--error" x-text="message"></p></template>
            <p class="pw-notice pw-notice--warning" x-show="row.link_warning" x-text="row.link_warning"></p>
            <dl class="pw-prices"><div class="pw-prices__cost"><dt>Costo de compra</dt><dd x-text="'$'+row.cost"></dd></div><template x-for="[key,label] in Object.entries(source.labels)" :key="key"><div><dt x-text="label"></dt><dd x-text="row.prices[key]===null?'Sin cambio':'$'+row.prices[key]"></dd></div></template></dl>
            <label class="pw-check pw-create-check"><input type="checkbox" x-model="row.create" :disabled="locked||!row.selected"><span>Crear como artículo nuevo</span></label>
            <fieldset x-show="row.create" :disabled="locked||!row.selected||!row.create" class="pw-fields pw-fields--three">
                <label class="pw-field">Nombre del artículo nuevo<input :id="'pw-new-name-'+row.row" x-model="row.newName" maxlength="255" class="pw-input"></label>
                <label class="pw-field">Tipo de artículo<select x-model="row.newRole" class="pw-input"><option value="">Usar el predeterminado</option><template x-for="role in source.roles" :key="role.id"><option :value="role.id" x-text="role.name"></option></template></select></label>
                <label class="pw-field">Unidad<input x-model="row.newUnit" :placeholder="newProduct.unit" maxlength="100" class="pw-input"></label>
            </fieldset>
            <fieldset x-show="!row.create" :disabled="locked||!row.selected||row.create" class="pw-presentation-field">
                <div class="pw-autocomplete" @click.outside="row.searchOpen=false" @focusout="if(!$el.contains($event.relatedTarget))row.searchOpen=false">
                    <label class="pw-field" :for="'pw-presentation-'+row.row">Buscar y vincular presentación</label>
                    <div class="pw-autocomplete-input">
                        <span class="material-symbols-outlined" aria-hidden="true">search</span>
                        <input :id="'pw-presentation-'+row.row" type="text" :value="row.search" @input="searchPresentation(row,$event.target.value)" @focus="openPresentationSearch(row)" @keydown.arrow-down.prevent="movePresentation(row,1)" @keydown.arrow-up.prevent="movePresentation(row,-1)" @keydown.enter.prevent="choosePresentation(row)" @keydown.escape.prevent.stop="row.searchOpen=false" maxlength="500" class="pw-input" autocomplete="off" role="combobox" aria-autocomplete="list" aria-haspopup="listbox" :aria-expanded="!!row.searchOpen&&!locked&&row.selected&&!row.create" :aria-controls="'pw-results-'+row.row" :aria-activedescendant="activePresentationId(row)" :aria-describedby="'pw-search-help-'+row.row" placeholder="Escribe un nombre, presentación o SKU">
                        <button type="button" class="pw-search-clear" x-show="row.search" @click="searchPresentation(row,'');$el.parentElement.querySelector('input').focus()" :aria-label="'Limpiar búsqueda de fila '+row.row" :disabled="locked||!row.selected">×</button>
                    <div class="pw-search-popover" x-show="row.searchOpen&&!row.create&&row.selected&&!locked" x-cloak>
                        <ul class="pw-search-results" role="listbox" :id="'pw-results-'+row.row" :aria-label="'Presentaciones encontradas para fila '+row.row">
                            <template x-for="(p,index) in options(row)" :key="p.id"><li role="option" :id="'pw-option-'+row.row+'-'+p.id" :aria-selected="row.activeOption===index" :class="{'is-active':row.activeOption===index}" @pointerdown.prevent @click="selectPresentation(row,p)" @mousemove="row.activeOption=index">
                                <strong x-text="p.product_name"></strong><span x-text="p.name+' · SKU '+(p.sku||p.id)"></span><small x-show="label(p).endsWith(' · Inactivo')">Inactivo · se conservará su estado</small>
                            </li></template>
                            <li role="option" aria-disabled="true" x-show="!options(row).length">No encontramos coincidencias.</li>
                        </ul>
                        <div class="pw-search-empty" x-show="!options(row).length"><p>Prueba otro nombre o SKU para buscar en tiempo real.</p><button type="button" class="pw-button" @click="startNewArticle(row)" :disabled="locked||!row.selected">Agregar como artículo nuevo</button></div>
                    </div>
                    </div>
                    <p class="pw-muted pw-search-help" :id="'pw-search-help-'+row.row" role="status" x-text="presentationHelp(row)"></p>
                </div>
            </fieldset>
        </article></template>
        <nav class="pw-pagination" aria-label="Filas del archivo"><button type="button" class="pw-button" @click="page--" :disabled="locked||page<=1">← Anterior</button><span x-text="'Página '+page+' de '+pages"></span><button type="button" class="pw-button" @click="page++" :disabled="locked||page>=pages">Siguiente →</button></nav>
        <footer class="pw-action-bar"><div><strong x-text="selected.length+' artículos seleccionados'"></strong><small x-text="unmatched ? 'Vincula u omite los artículos pendientes para continuar.' : 'Revisa los costos y tarifas antes de confirmar.'"></small></div><div class="pw-action-buttons"><button type="button" class="pw-button" @click="persistProgress()" :disabled="locked||draftConflict||(!draftDirty&&!draftPending)" x-text="savingDraft?'Guardando…':draftPending?'Reintentar guardar avance':'Guardar avance'"></button><button type="button" class="pw-button pw-button--primary" @click="prepare()" :disabled="locked||!!source.errors.length||!selected.length||!!unmatched">Revisar cambios <span aria-hidden="true">→</span></button></div></footer>
    </section></template>

    <template x-if="review"><section class="pw-stage" aria-labelledby="price-confirm-title">
        <header class="pw-section-heading"><div><p class="pw-eyebrow">Paso 3</p><h2 id="price-confirm-title">Confirma productos, precios y existencias</h2><p>Compara los valores actuales con los que se importarán. Los cambios se guardan juntos.</p></div></header>
        <p class="pw-notice pw-notice--warning" x-show="review.stock_count" x-text="review.stock_count+' saldos finales se aplicarán en '+review.stock_location+'. Se registrará cada ajuste de inventario.'"></p>
        <dl class="pw-review-metrics"><div><dt>Costos de compra</dt><dd x-text="review.entries.length"></dd></div><div><dt>Tarifas de venta</dt><dd x-text="review.price_count"></dd></div><div><dt>Artículos nuevos</dt><dd x-text="review.create_count"></dd></div><div><dt>Artículos omitidos</dt><dd x-text="review.omitted_rows"></dd></div></dl>
        <template x-for="entry in reviewEntries" :key="entry.row"><article class="pw-card pw-article">
            <header class="pw-review-heading"><span class="pw-badge" x-text="'Fila '+entry.row"></span><div><h3 x-text="entry.presentation"></h3><p class="pw-muted" x-text="'En el Excel: '+entry.name"></p></div></header>
            <p class="pw-new-summary" x-show="entry.new_product" x-text="entry.new_product ? 'Alta nueva · '+entry.new_product.role_name+' · Unidad: '+entry.new_product.unit+' · '+(entry.new_product.active?'Activo':'Inactivo') : ''"></p>
            <p class="pw-notice" x-show="entry.stock" x-text="entry.stock ? 'Existencia: '+entry.stock.previous_quantity+' → '+entry.stock.quantity+' en '+review.stock_location : ''"></p>
            <div class="pw-comparison-scroll"><table class="pw-comparison" data-mobile-cards="off"><caption class="sr-only" x-text="'Cambios de precios para fila '+entry.row"></caption><thead><tr><th scope="col">Concepto · MXN</th><th scope="col">Actual</th><th scope="col">A importar</th></tr></thead><tbody>
                <tr><th scope="row">Costo de compra</th><td x-text="entry.expected_cost??'Sin configurar'"></td><td x-text="entry.cost??'Conservar'"></td></tr>
                <template x-for="price in entry.prices" :key="price.client_type_id"><tr><th scope="row" x-text="review.types[price.client_type_id]"></th><td x-text="price.expected_price??'Sin configurar'"></td><td x-text="price.price"></td></tr></template>
            </tbody></table></div>
        </article></template>
        <nav class="pw-pagination" aria-label="Cambios de precios"><button type="button" class="pw-button" @click="page--" :disabled="locked||page<=1">← Anterior</button><span x-text="'Página '+page+' de '+reviewPages"></span><button type="button" class="pw-button" @click="page++" :disabled="locked||page>=reviewPages">Siguiente →</button></nav>
        <footer class="pw-action-bar"><div><strong>Todo listo para importar</strong><small x-text="review.stock_count ? 'Se sustituirán '+review.stock_count+' saldos en '+review.stock_location+'. Los vacíos se conservan.' : 'Los costos y tarifas vacíos conservarán su valor actual.'"></small></div><div class="pw-action-buttons"><button type="button" class="pw-button" @click="review=null;page=matchPage||1" :disabled="locked">Volver a las coincidencias</button><button type="button" class="pw-button" @click="prepare()" :disabled="locked">Actualizar revisión</button><button type="button" class="pw-button pw-button--primary" @click="confirm()" :disabled="busy" x-text="pending?'Recuperar mismo guardado':'Confirmar importación'"></button></div></footer>
    </section></template>
</div>
@endsection
