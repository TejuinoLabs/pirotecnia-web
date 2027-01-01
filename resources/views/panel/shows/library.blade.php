<div class="sd-library-controls">
    <label>Buscar efecto<input type="search" x-model="effectQuery" @input.debounce.300ms="loadEffects()" placeholder="Nombre del recurso"></label>
    <div class="sd-input-grid"><label>Categoría<select x-model="effectCategory" @change="loadEffects()"><option value="">Todas</option><template x-for="category in ctx.effect_categories||['bombas','candiles','cakes','genericos']" :key="category"><option :value="category" x-text="category"></option></template></select></label><label>Producto<select x-model="effectProduct" @change="loadEffects()"><option value="">Todos</option><template x-for="p in [...ctx.related_products,...ctx.products.filter(p=>!ctx.related_products.some(r=>r.id===p.id))]" :key="p.id"><option :value="p.id" x-text="p.name"></option></template></select></label></div>
    <label>Tipo de recurso<select x-model="effectKind" @change="loadEffects()"><option value="">Todos</option><template x-for="kind in ctx.effect_kinds||['gif']" :key="kind"><option :value="kind" x-text="resourceType(kind)"></option></template></select></label><label class="sd-check"><input type="checkbox" x-model="onlyEffectFavorites" @change="loadEffects()">Solo favoritos</label>
    <label class="sd-check"><input type="checkbox" x-model="includeInactive" @change="loadEffects()">Mostrar inactivos</label>
    <div x-show="ctx.can_manage_effects" class="sd-tools"><button type="button" @click="openAsset()" :disabled="libraryBusy">＋ Agregar GIF</button><button type="button" @click="installStarters()" :disabled="libraryBusy" title="Conserva cada calibre y variante por separado">Preparar biblioteca inicial</button></div>
    <p role="status" x-text="libraryProgress"></p>
</div>
<p x-show="!effects.length" class="sd-empty">La biblioteca está vacía para estos filtros. Agrega tus GIF o prepara los recursos iniciales.</p>
<div class="sd-imported-effect" x-show="importedEffect" role="status">
    <strong>Recurso seleccionado</strong><span x-text="importedEffect?.name"></span>
    <button type="button" x-show="typeof addEffect==='function'" @click="addEffect(importedEffect)" :disabled="!importedEffect?.active || (typeof canEdit!=='undefined' && !canEdit)">Agregar recurso importado al cabezal</button>
</div>
<div class="sd-effect-list">
    <template x-for="effect in effects" :key="effect.id">
        <article :data-effect-id="effect.id" class="sd-effect" :class="{'is-inactive':!effect.active,'is-selected':selectedEffectId===effect.id}" :draggable="effect.active" @dragstart="dragEffect($event,effect)">
            <button type="button" class="sd-effect-preview" @mouseenter="hoverEffect=effect.id" @mouseleave="hoverEffect=null" @focus="hoverEffect=effect.id" @blur="hoverEffect=null" @click="typeof addEffect==='function'?addEffect(effect):(ctx.can_manage_effects?editResource(effect):viewResource(effect))" :disabled="!effect.active || (typeof canEdit!=='undefined' && !canEdit)" :aria-label="'Agregar '+effect.name+' al escenario'">
                <img :src="hoverEffect===effect.id&&!reducedMotion&&effect.animation_url?effect.animation_url:effect.thumbnail_url" :alt="effect.name" loading="lazy" width="150" height="95">
            </button>
            <div><strong x-text="effect.name"></strong><small x-text="resourceType(effect.kind)+' · v'+(effect.version||1)"></small><small x-text="effect.product_name||'Genérico · sin producto'"></small><small x-text="(effect.duration_ms/1000).toFixed(2)+' s visuales · '+effect.width+' × '+effect.height"></small></div>
            <button type="button" x-show="ctx.can_manage_effects" @click="editResource(effect)" :disabled="libraryBusy" :aria-label="'Editar recurso '+effect.name">Editar</button><button type="button" @click="viewResource(effect)" :disabled="libraryBusy">Previsualizar</button><button type="button" x-show="typeof replaceResource==='function'&&typeof selectedIds!=='undefined'&&selectedIds.length" @click="replaceResource(effect)" :disabled="typeof canEdit!=='undefined'&&!canEdit">Reemplazar selección</button>
        </article>
    </template>
</div>
<nav class="sd-tools" aria-label="Páginas de efectos"><button type="button" @click="loadEffects(effectPage-1)" :disabled="effectPage<=1">Anterior</button><span x-text="effectPage+' / '+effectLast"></span><button type="button" @click="loadEffects(effectPage+1)" :disabled="effectPage>=effectLast">Siguiente</button></nav>
