<div class="sd-tools sd-editor-tools" x-show="!presentation" role="group" aria-label="Herramientas del editor">
    <button type="button" class="sd-constructor-button" @click="openBuilder()" :disabled="!ctx.builder_available" data-action="open-effect-builder">Constructor de efectos</button>
    <button type="button" @click="openLibrary()" :disabled="!canEdit">＋ Agregar efecto</button>
    <button type="button" @click="togglePanel('left')" :aria-expanded="leftOpen" aria-controls="sd-library">Biblioteca</button>
    <button type="button" @click="openAsset()" :disabled="!ctx.can_manage_effects" data-action="import-gif">Importar GIF</button>
    <button type="button" @click="togglePanel('right')" :aria-expanded="rightOpen" aria-controls="sd-inspector">Propiedades</button>
    <button type="button" @click="toggleTimeline()" :aria-expanded="timelineOpen" aria-controls="sd-timeline">Línea de tiempo</button>
    <button type="button" @click="command('undo')" :disabled="!canEdit" title="Ctrl/⌘ Z">Deshacer</button>
    <button type="button" @click="command('redo')" :disabled="!canEdit" title="Ctrl/⌘ Mayús Z">Rehacer</button>
    <label class="sd-inline">Zoom<select :value="viewZoom" @change="changeZoom($event.target.value)" aria-label="Zoom del escenario"><option value="0.25">25 %</option><option value="0.5">50 %</option><option value="1">100 %</option><option value="1.5">150 %</option><option value="2">200 %</option><option value="4">400 %</option></select></label>
    <button type="button" @click="fit()">Ajustar lienzo</button>
    <label class="sd-check"><input type="checkbox" x-model="gridVisible" @change="rememberWorkspace()">Cuadrícula</label>
    <label class="sd-check"><input type="checkbox" x-model="gridSnap" @change="rememberWorkspace()">Ajuste</label>
    <button type="button" @click="save()" :disabled="saving||!canEdit||conflict||assetBusy" x-text="saving?'Guardando…':'Guardar / recuperar'"></button>
    <button type="button" @click="togglePresentation()">Presentación</button>
    <button type="button" @click="fullscreen()" :aria-pressed="fullscreenMode!=='normal'" data-action="workspace-fullscreen" x-text="fullscreenMode==='normal'?'Pantalla completa de edición':'Salir de pantalla completa'"></button>
    <details class="sd-secondary-tools">
        <summary>Más herramientas</summary>
        <div class="sd-secondary-menu sd-tools">
            <button type="button" @click="command('copy')" :disabled="!canEdit||!selectedIds.length">Copiar</button>
            <button type="button" @click="command('paste')" :disabled="!canEdit">Pegar</button>
            <button type="button" @click="command('duplicate')" :disabled="!canEdit||!selectedIds.length">Duplicar</button>
            <button type="button" @click="command('remove')" :disabled="!canEdit||!selectedIds.length">Eliminar</button>
            <button type="button" @click="command('group')" :disabled="!canEdit||selectedIds.length<2">Agrupar</button>
            <button type="button" @click="command('ungroup')" :disabled="!canEdit||!selectedIds.length">Desagrupar</button>
            <button type="button" @click="saveTemplate()" :disabled="!canEdit||!doc.items.length">Guardar plantilla</button>
            <label class="sd-inline">Plantilla<select x-model="templateId"><option value="">Selecciona…</option><template x-for="template in templates" :key="template.id"><option :value="template.id" x-text="template.name"></option></template></select></label>
            <button type="button" @click="insertTemplate()" :disabled="!canEdit||!templateId">Agregar plantilla</button>
        </div>
    </details>
</div>
