<section :hidden="!visible('classification')" class="pa-section" id="product-panel-classification" role="tabpanel"
    aria-labelledby="product-tab-classification">
    <h2 class="text-2xl font-bold">Clasificación y familias</h2>
    <div class="pa-grid"><label class="pa-field">Grupo de venta<select x-model="sections.classification.sales_group"
                class="pa-input">
                <option value="unclassified">Sin clasificar</option>
                <option value="toy">Juguetería pirotécnica</option>
                <option value="event">Eventos</option>
            </select></label></div>
    <fieldset class="pa-card space-y-3">
        <legend class="font-bold">Familias del producto</legend><label class="pa-field">Buscar familias existentes<input
                x-model="familyQuery" @input="familyFeedback=''"
                @keydown.enter.prevent="if (!$event.isComposing) addFamilyFromSearch()" type="search" class="pa-input"
                autocomplete="off" placeholder="Escribe el nombre de una familia" aria-controls="product-family-options"
                aria-describedby="product-family-help product-family-feedback"></label>
        <p id="product-family-help" class="text-sm text-primary-200">Escribe para filtrar. Marca una casilla o pulsa
            Enter para agregar una coincidencia única. Después guarda la sección. Para crear una familia nueva, usa
            «Familias → Crear familia» en el catálogo.</p><button type="button" class="pa-button"
            @click="addFamilyFromSearch()" :disabled="locked || !familyQuery.trim()">Agregar familia</button>
        <p id="product-family-feedback" role="status" x-text="familyFeedback"></p>
        <div class="flex flex-wrap gap-2"><template
                x-for="family in (context?.families||[]).filter(f=>sections.classification.family_ids.includes(f.id))"
                :key="family.id"><button type="button" class="pa-chip" @click="toggleFamily(family.id)"
                    :aria-label="'Quitar familia ' + family.name"><span x-text="family.name"></span><span
                        aria-hidden="true">×</span></button></template></div>
        <div id="product-family-options" class="max-h-56 overflow-y-auto"><template x-for="family in filteredFamilies"
                :key="family.id"><label
                    class="flex min-h-12 items-center gap-3 rounded-lg px-3 hover:bg-primary-700"><input type="checkbox"
                        :checked="sections.classification.family_ids.includes(family.id)"
                        @change="toggleFamily(family.id)"><span
                        x-text="family.name+(family.active?'':' (inactiva)')"></span></label></template>
            <p :hidden="!!filteredFamilies.length">No hay familias que coincidan.</p>
        </div>
    </fieldset>
    @foreach (['effects' => 'Efectos', 'colors' => 'Colores'] as $key => $label)
        <fieldset class="pa-card">
            <legend class="font-bold">{{ $label }}</legend>
            <div class="flex flex-wrap gap-4"><template x-for="row in context?.{{ $key }}||[]"
                    :key="row.id"><label class="flex min-h-12 items-center gap-2"><input type="checkbox"
                            x-model.number="sections.classification.{{ $key }}" :value="row.id"><span
                            x-text="row.name"></span></label></template></div>
        </fieldset>
    @endforeach
</section>
