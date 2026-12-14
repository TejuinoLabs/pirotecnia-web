<section :hidden="!visible('advanced')" class="pa-section" id="product-panel-advanced" role="tabpanel"
    aria-labelledby="product-tab-advanced">
    <h2 class="text-2xl font-bold">Configuración avanzada</h2>
    <p class="text-primary-200">Los controles operativos corresponden a la referencia física principal. Las demás
        presentaciones conservan sus controles propios.</p>
    <div class="pa-grid">
        <x-product-switch model="sections.advanced.active" label="Producto activo" /><x-product-switch
            model="sections.advanced.is_sellable" label="Disponible para venta" /><x-product-switch
            model="sections.advanced.is_event_usable" label="Disponible para eventos" /><x-product-switch
            model="sections.advanced.tracks_individual_assets"
            label="Identificación de activos individuales" /><x-product-switch
            model="sections.advanced.requires_document_review" label="Requiere revisión documental"
            x-bind:disabled="!context?.can_regulated" />
    </div>
    <p class="text-sm text-primary-200">Activar un producto conserva las validaciones de identificación, autorizaciones,
        documentos y operación. Un borrador aún no está disponible en ventas.</p>
    <p class="text-sm text-primary-200">La clasificación de decoración o accesorios aplica a este producto y sus
        presentaciones. Las presentaciones que requieren revisión documental conservan ese requisito y no se incorporan
        automáticamente desde el escáner.</p>
    <details class="pa-details" open>
        <summary>Atributos del tipo de artículo</summary>
        <p class="my-3 text-sm text-primary-200">Se muestran los atributos configurados para el tipo seleccionado. Los
            valores anteriores se conservan.</p>
        <div class="pa-grid"><template x-for="def in attributes" :key="def.code"><label class="pa-field"><span
                        x-text="def.name+(def.unit?' ('+def.unit+')':'')"></span><template
                        x-if="def.data_type==='boolean'"><span class="inline-flex"><input type="checkbox" role="switch"
                                class="sr-only" :checked="sections.advanced.attributes[def.code] === true"
                                @change="setAttribute(def,$event)"><span class="pa-switch-track"
                                aria-hidden="true"></span></span></template><template
                        x-if="def.data_type!=='boolean'"><input class="pa-input"
                            :type="def.data_type === 'number' ? 'number' : 'text'" step="any"
                            :value="attributeDraft[def.code] ?? (typeof sections.advanced.attributes[def.code]==='object' &&
                                sections.advanced.attributes[def.code] !== null ? JSON.stringify(sections.advanced
                                    .attributes[def.code]) : sections.advanced.attributes[def.code] ?? '')"
                            @change="setAttribute(def,$event)"></template></label></template></div>
    </details>
    <details class="pa-details">
        <summary>Valores y vínculo de equipo existente</summary>
        <div class="pa-grid mt-4"><x-product-field model="sections.advanced.reference_value" label="Valor de referencia"
                type="number" min="0" step="0.01" /><x-product-field model="sections.advanced.purchase_cost"
                label="Costo de referencia" type="number" min="0" step="0.01" /><x-product-field
                model="sections.advanced.legacy_equipment_id" label="ID del equipo vinculado (si existe)" type="number"
                min="1" /></div>
    </details>
    <details class="pa-details">
        <summary>Precios y cantidades de venta por volumen existentes</summary>
        <p class="my-3 text-sm text-primary-200">Estos valores se conservan de forma independiente de los precios por
            tipo de cliente. No se infieren equivalencias.</p>
        <div class="pa-grid">
            @foreach (['package' => 'Paquete', 'wholesale_package' => 'Paquete mayoreo', 'distributor' => 'Distribuidor'] as $key => $label)
                <x-product-field model="sections.advanced.price_{{ $key }}"
                    label="Precio {{ mb_strtolower($label) }}" type="number" min="0"
                    step="0.01" /><x-product-field model="sections.advanced.units_{{ $key }}"
                    label="Cantidad {{ mb_strtolower($label) }}" type="number" min="1" step="1" />
            @endforeach
        </div>
    </details>
    <details class="pa-details" x-show="context?.can_rules">
        <summary>Administrar tipos aplicables a atributos</summary>
        <p class="my-3 text-sm text-primary-200">Sin tipos seleccionados, el atributo está disponible para todos. Esta
            configuración afecta al catálogo.</p><template x-for="def in context?.attributes||[]"
            :key="def.id">
            <fieldset class="pa-card my-3">
                <legend x-text="def.name" class="font-bold"></legend>
                <div class="flex flex-wrap gap-3"><template x-for="role in context.roles" :key="role.id"><label
                            class="flex min-h-12 items-center gap-2"><input type="checkbox"
                                x-model.number="def.role_ids" :value="role.id"><span
                                x-text="role.name"></span></label></template></div><button type="button"
                    class="pa-button" @click="saveApplicability(def)" :disabled="locked">Guardar tipos del
                    atributo</button>
            </fieldset>
        </template>
    </details>
</section>
