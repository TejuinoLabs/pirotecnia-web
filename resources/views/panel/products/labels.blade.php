@extends('templates.adminlte')
@push('styles')@vite(['resources/css/product-labels.css','resources/js/product-labels.js'])@endpush
@section('main-content')
<div class="label-workspace" data-label-workspace>
    <x-panel.page-header title="Impresión de etiquetas" context="Selecciona presentaciones, ajusta el papel y revisa el resultado antes de imprimir."><x-slot:breadcrumb>CATÁLOGO / ETIQUETAS QR Y BARRAS</x-slot:breadcrumb><x-slot:actions><a class="lp-link" href="{{ route('settings.products.index') }}">Volver a productos</a><button class="lp-primary" type="button" data-print aria-describedby="lp-output-reason lp-validation-summary" disabled>Imprimir etiquetas</button><button type="button" data-pdf aria-describedby="lp-output-reason lp-validation-summary" disabled>Descargar PDF</button></x-slot:actions></x-panel.page-header>
    <p>Imprime al 100%, sin ajustar al papel. Las etiquetas internas no sustituyen la identificación obligatoria ni el etiquetado de seguridad.</p>
    <p role="status" aria-live="polite" data-status></p><p id="lp-output-reason" data-output-reason>Selecciona al menos una presentación válida para imprimir o descargar PDF.</p><div role="alert" data-error hidden></div><div id="lp-validation-summary" data-validation-summary role="status" aria-live="polite"></div>
    <div class="lp-grid">
        <section class="lp-panel" aria-labelledby="lp-selection-title"><h2 id="lp-selection-title">1. Productos y presentaciones</h2>
            <form class="lp-row" role="search" data-search-form><label>Buscar producto<input type="search" maxlength="100" data-search placeholder="Nombre, referencia, código, alias o familia"></label><button type="submit">Buscar</button></form>
            <div class="lp-search-results" data-search-results aria-busy="false"></div><div class="lp-pages"><button type="button" data-search-prev disabled>Anterior</button><span data-search-page></span><button type="button" data-search-next disabled>Siguiente</button></div>
            <h2>Cola de impresión <span data-queue-count>0</span></h2><div class="lp-row"><label>Copias para todas<input type="number" min="1" max="500" step="1" data-copies id="lp-copies" aria-describedby="lp-error-copies" value="1"></label><p id="lp-error-copies" class="lp-field-error" data-field-error="copies"></p><button type="button" data-apply-copies>Aplicar a todas</button></div><button type="button" data-clear>Vaciar cola</button>
            <div class="lp-queue" data-queue></div><p>Los códigos se leen de sus referencias existentes. No se crean códigos ni presentaciones al imprimir.</p>
        </section>
        <section class="lp-panel" aria-labelledby="lp-configuration-title"><h2 id="lp-configuration-title">2. Configuración</h2>
            <label for="lp-template">Plantilla</label><select id="lp-template" data-template aria-describedby="lp-template-state"></select>
            <p id="lp-template-state" data-template-state></p>
            <div class="lp-row"><button type="button" data-template-save>Guardar como nueva</button><button type="button" data-template-copy>Duplicar</button><button type="button" data-template-update hidden>Actualizar plantilla</button><button type="button" data-template-delete disabled>Eliminar</button></div>
            <button type="button" data-template-restore>Restaurar valores de la plantilla</button>
            <form id="lp-config" data-configuration aria-label="Configuración de impresión" novalidate>
                <h3 class="lp-section-title">Opciones básicas</h3><div class="lp-controls">
                @foreach(['format'=>['Formato',['code39'=>'Code 39 (compatibilidad)','code128'=>'Code 128 · SKU','qr'=>'QR · SKU','both'=>'Code 128 y QR (etiquetas separadas)']], 'dpi'=>['Resolución',['203'=>'203 DPI','300'=>'300 DPI','600'=>'600 DPI']], 'paper'=>['Papel',['letter'=>'Carta','a4'=>'A4','custom'=>'Personalizado','roll'=>'Rollo térmico']], 'orientation'=>['Orientación',['portrait'=>'Vertical','landscape'=>'Horizontal']], 'mode'=>['Identificación',['external'=>'Exterior de la etiqueta (predeterminado)','internal'=>'Dentro de la etiqueta','barcode'=>'Solo código']]] as $key=>[$label,$values])
                    <div class="{{ $key==='mode'?'lp-wide':'' }}" data-field="{{ $key }}"><label for="lp-{{ $key }}">{{ $label }}</label><select id="lp-{{ $key }}" name="{{ $key }}" aria-describedby="lp-error-{{ $key }}">@foreach($values as $value=>$caption)<option value="{{ $value }}">{{ $caption }}</option>@endforeach</select><p class="lp-field-error" id="lp-error-{{ $key }}" data-field-error="{{ $key }}"></p></div>
                @endforeach
                <div><label for="lp-qr-preset">Tamaño de etiqueta QR</label><select id="lp-qr-preset" data-qr-preset><option value="custom">Personalizado</option>@foreach([10=>'Micro',15=>'Pequeño',20=>'Estándar',25=>'Grande',30=>'Extra grande'] as $size=>$caption)<option value="{{ $size }}">{{ $caption }} · {{ $size }} × {{ $size }} mm</option>@endforeach</select></div>
                <div data-field="qr_size"><label for="lp-qr_size">Tamaño QR incluida zona libre (mm)</label><input id="lp-qr_size" name="qr_size" type="number" min="5" max="290" step="any" aria-describedby="lp-error-qr_size"><p class="lp-field-error" id="lp-error-qr_size" data-field-error="qr_size"></p></div>
                <label class="lp-check"><input type="checkbox" name="show_product">Mostrar nombre del producto</label><label class="lp-check"><input type="checkbox" name="show_presentation">Mostrar presentación</label>
                <label class="lp-check"><input type="checkbox" name="human_readable">Mostrar SKU o código legible</label>
                </div><p>QR y Code 128 codifican únicamente el SKU existente. Las plantillas QR micro imprimen solo el código. Los textos se pueden mostrar fuera o dentro de la etiqueta.</p>
                <details data-advanced><summary>Configuración avanzada <span data-advanced-errors></span></summary><p>Medidas físicas en milímetros; las fuentes se expresan en puntos. La pantalla adapta la escala, la impresión conserva estas medidas.</p><div class="lp-controls">
                @foreach($bootstrap['schema']['ranges'] as $key=>[$min,$max])
                    @continue($key==='qr_size')
                    <div data-field="{{ $key }}" @if(in_array($key,['paper_width','paper_height'])) data-custom-paper hidden @endif><label for="lp-{{ $key }}">{{ $bootstrap['schema']['labels'][$key] }}</label><input id="lp-{{ $key }}" name="{{ $key }}" type="number" min="{{ $min }}" max="{{ $max }}" step="any" required aria-describedby="lp-hint-{{ $key }} lp-error-{{ $key }}"><small id="lp-hint-{{ $key }}">Permitido: {{ $min }}–{{ $max }}{{ str_contains($key,'font')?' pt':' mm' }}@if($key==='barcode_max_width') · 0 usa el espacio disponible @endif</small><p class="lp-field-error" id="lp-error-{{ $key }}" data-field-error="{{ $key }}"></p></div>
                @endforeach
                <label class="lp-wide lp-check"><input type="checkbox" name="cut_lines">Mostrar líneas de corte</label>
                </div><p>QR: zona libre de 4 módulos en cada lado, corrección M y proporción cuadrada. Barras: 10 módulos libres a cada lado. Las barras nunca se estiran ni comprimen para hacerlas caber.</p></details>
            </form>
        </section>
        <section class="lp-panel lp-preview-panel" aria-labelledby="lp-preview-title"><h2 id="lp-preview-title">3. Vista previa</h2><div class="lp-summary" data-summary role="status"></div>
            <p data-preview-state role="status">Sin vista previa.</p><button type="button" data-preview-expand disabled>Pantalla completa</button><div data-issues></div><p class="lp-legend" data-legend>La guía de identificación queda sobre el rectángulo de corte. La vista se adapta a la pantalla; las medidas de impresión siguen siendo milímetros.</p>
            <div class="lp-paper-scroll" tabindex="0" role="region" aria-label="Página de etiquetas"><div class="lp-paper" data-paper>@if($initialSvg){!! $initialSvg !!}@else<x-panel.empty-state message="Selecciona una presentación para ver las etiquetas."/>@endif</div></div>
            <div class="lp-pages"><button type="button" data-page-prev disabled>Anterior</button><span data-page-label>Página 0 de 0</span><button type="button" data-page-next disabled>Siguiente</button></div>
        </section>
    </div>
    <dialog data-template-dialog aria-labelledby="lp-template-title" class="lp-panel"><form method="dialog" data-template-form><h2 id="lp-template-title">Guardar plantilla personal</h2><label for="lp-template-name">Nombre</label><input id="lp-template-name" data-template-name maxlength="80" required aria-describedby="lp-template-error"><label class="lp-check" data-overwrite-control hidden><input type="checkbox" data-overwrite-confirm>Confirmo que quiero actualizar esta plantilla personal con la configuración actual.</label><p id="lp-template-error" data-template-error role="alert"></p><div class="lp-row"><button type="submit" class="lp-primary">Guardar</button><button type="button" data-template-cancel>Cancelar</button></div></form></dialog>
    <dialog data-preview-dialog class="lp-preview-dialog" aria-labelledby="lp-full-preview-title"><header><h2 id="lp-full-preview-title">Vista previa ampliada</h2><button type="button" data-preview-close>Cerrar vista previa</button></header><p data-full-preview-state></p><p data-full-preview-measures></p><div class="lp-full-paper" data-full-paper></div></dialog>
    <script type="application/json" data-bootstrap>{!! json_encode($bootstrap,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) !!}</script>
</div>
@endsection
