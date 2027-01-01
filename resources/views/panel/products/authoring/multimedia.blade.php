<section :hidden="!id||!visible('multimedia')" class="pa-section" id="product-panel-multimedia" role="tabpanel" aria-labelledby="product-tab-multimedia">
    <header class="pc-content-heading"><div><h2 class="text-2xl font-bold">Multimedia</h2><p>Las fotografías y videos son opcionales. Agregarlos no los publica.</p></div>
        <label class="pa-field">Contenido de<select class="pa-input" x-model="mediaScope"><option value="">Producto principal</option><template x-for="presentation in sections.multimedia.presentations" :key="presentation.id"><option :value="String(presentation.id)" x-text="presentation.name"></option></template></select></label>
    </header>
    <p x-show="mediaScope" class="pc-content-notice">Esta presentación hereda el contenido general cuando no tiene fotografías, videos o descripciones propias. Guardar aquí no cambia su SKU, precio ni inventario.</p>
    <template x-if="contentCover()"><div class="pc-content-cover">
        <button type="button" @click="enlargeContentPhoto(contentCover())" aria-label="Ampliar fotografía principal"><img :src="contentCover().image" :alt="contentCover().alt" loading="lazy"></button>
        <div><h3 class="text-xl font-bold">Fotografía principal</h3><p>Se reutiliza en las pantallas que identifican visualmente el producto.</p><label class="pa-button">Reemplazar fotografía<input type="file" class="sr-only" accept="image/jpeg,image/png,image/webp" @change="replaceContentPhoto(contentCover(),$event.target.files[0]);$event.target.value=''" :disabled="mediaBusy||locked"></label></div>
    </div></template>
    <div class="pc-content-drop" @dragover.prevent @drop.prevent="uploadContentFiles([...$event.dataTransfer.files])">
        <p x-show="!contentRows().length" class="font-bold">Aún no hay contenido propio en esta selección</p>
        <p>Arrastra fotografías aquí o selecciónalas desde tu dispositivo.</p>
        <label class="pa-button pa-primary">Agregar fotografías<input type="file" class="sr-only" multiple accept="image/jpeg,image/png,image/webp" @change="uploadContentFiles([...$event.target.files]);$event.target.value=''" :disabled="mediaBusy||locked"></label>
        <button type="button" class="pa-button" x-show="context?.can_media_library" @click="openContentLibrary()" :disabled="mediaBusy||locked">Elegir de la biblioteca</button>
        <button type="button" class="pa-button" @click="editContentVideo()" :disabled="mediaBusy||locked">Agregar enlace de video</button>
        <button type="button" class="pa-button" x-show="!mediaScope&&!contentRows().some(row=>row.admin_media_id)&&/\/admin\/media\//.test(sections.general.image_url||'')" @click="importContentPrimary()">Usar la fotografía actual</button>
        <p class="text-sm">JPG, PNG o WebP · hasta 10 MB por archivo. Puedes seleccionar varias fotografías.</p>
    </div>
    <p role="status" aria-live="polite" x-text="mediaProgress"></p>
    <button type="button" class="pa-button" x-show="!mediaBusy&&mediaUploads.some(row=>!row.done)" @click="retryContentUploads()">Reintentar cargas pendientes</button>
    <div class="pc-content-grid">
        <template x-for="row in contentRows()" :key="mediaKey(row)"><article class="pa-card pc-media-card" draggable="true" @dragstart="mediaDrag=row" @dragend="mediaDrag=null" @dragover.prevent @drop.prevent.stop="dropContentMedia(mediaDrag,row)">
            <template x-if="row.admin_media_id||row.asset_id"><button type="button" class="pc-media-thumbnail" @click="enlargeContentPhoto(row)"><img :src="row.image" :alt="row.alt" loading="lazy" decoding="async"></button></template>
            <template x-if="row.video_url"><div class="pc-video-tile"><template x-if="row.video?.thumbnail"><img :src="row.video.thumbnail" alt="Vista previa del video" loading="lazy" referrerpolicy="no-referrer" x-on:error="$el.hidden=true"></template><span aria-hidden="true">▶</span><strong x-text="row.title||'Video demostrativo'"></strong><span x-text="row.video?.provider||'Proveedor no disponible'"></span><button type="button" class="pa-button" @click="openContentPlayer(row.video,row.title)" :disabled="!row.video">Reproducir</button></div></template>
            <div class="pc-media-actions">
                <button type="button" class="pa-button" @click="moveContentMedia(row,-1)" :disabled="contentRows().indexOf(row)===0" aria-label="Mover recurso antes">↑</button>
                <button type="button" class="pa-button" @click="moveContentMedia(row,1)" :disabled="contentRows().indexOf(row)===contentRows().length-1" aria-label="Mover recurso después">↓</button>
                <button type="button" class="pa-button" x-show="row.admin_media_id||row.asset_id" @click="selectContentCover(row)" :aria-pressed="row.is_cover" x-text="row.is_cover?'Principal':'Usar como principal'"></button>
                <button type="button" class="pa-button" x-show="row.video_url" @click="editContentVideo(row)">Editar video</button>
            </div>
            <details class="pa-details"><summary>Descripción, visibilidad y acciones</summary>
                <label class="pa-field">Título opcional<input class="pa-input" x-model="row.title" maxlength="255"></label>
                <label class="pa-field" x-show="row.admin_media_id||row.asset_id">Texto alternativo<input class="pa-input" x-model="row.alt" maxlength="255"></label>
                <label class="pa-field">Descripción opcional<textarea class="pa-input" rows="2" x-model="row.description" maxlength="3000"></textarea></label>
                <label class="flex gap-2 py-2"><input type="checkbox" x-model="row.rights_confirmed">Confirmo los derechos de uso de este recurso.</label>
                <label class="flex gap-2 py-2"><input type="checkbox" x-model="row.is_public">Permitir uso público cuando la ficha esté publicada y el producto autorizado.</label>
                <label class="pa-button" x-show="row.admin_media_id||row.asset_id">Reemplazar<input type="file" class="sr-only" accept="image/jpeg,image/png,image/webp" @change="replaceContentPhoto(row,$event.target.files[0]);$event.target.value=''" :disabled="mediaBusy"></label>
                <button type="button" class="pa-button text-error" @click="removeContentMedia(row)">Quitar de este producto</button>
            </details>
        </article></template>
    </div>
    <section class="pa-card" x-show="libraryOpen" x-ref="contentLibraryRegion" tabindex="-1" aria-labelledby="product-library-title">
        <h3 id="product-library-title" class="text-xl font-bold">Biblioteca multimedia</h3>
        <div class="pc-media-actions"><label class="pa-field flex-1">Buscar fotografías<input class="pa-input" x-model="libraryQuery" @keydown.enter.prevent="openContentLibrary(1)"></label><button type="button" class="pa-button" @click="openContentLibrary(1)" :disabled="mediaBusy">Buscar</button><button type="button" class="pa-button" @click="libraryOpen=false">Cerrar biblioteca</button></div>
        <p x-show="!libraryRows.length&&!mediaBusy">No hay fotografías disponibles para esta búsqueda.</p>
        <div class="pc-content-grid"><template x-for="asset in libraryRows" :key="asset.id"><button type="button" class="pa-card pc-library-item" @click="chooseContentAsset(asset)"><img :src="asset.image" :alt="asset.alt||asset.title" loading="lazy"><span x-text="asset.title"></span><small>Reutilizar archivo</small></button></template></div>
        <div class="pc-media-actions"><button type="button" class="pa-button" @click="openContentLibrary(libraryPage-1)" :disabled="mediaBusy||libraryPage<=1">Anterior</button><span x-text="libraryPage+' / '+libraryLastPage"></span><button type="button" class="pa-button" @click="openContentLibrary(libraryPage+1)" :disabled="mediaBusy||libraryPage>=libraryLastPage">Siguiente</button></div>
    </section>
    <section class="pa-card" x-show="videoForm" aria-labelledby="product-video-form-title">
        <h3 id="product-video-form-title" class="text-xl font-bold">Enlace de video</h3>
        <label class="pa-field">URL de YouTube, Vimeo o proveedor autorizado<input class="pa-input" x-ref="contentVideoUrl" type="url" :value="videoForm?.url||''" @input="if(videoForm)videoForm.url=$event.target.value;videoPreview=null;++videoGeneration" @input.debounce.400ms="previewContentVideo()" maxlength="2048"></label>
        <p class="text-sm">Solo enlaces HTTPS. No se solicitan identificadores, HTML ni iframes.</p>
        <label class="pa-field">Título opcional<input class="pa-input" :value="videoForm?.title||''" @input="if(videoForm)videoForm.title=$event.target.value" maxlength="255"></label>
        <label class="pa-field">Descripción opcional<textarea class="pa-input" :value="videoForm?.description||''" @input="if(videoForm)videoForm.description=$event.target.value" rows="2" maxlength="3000"></textarea></label>
        <p class="text-error" role="alert" x-text="videoError"></p>
        <p role="status" x-show="videoPreview" x-text="'Proveedor identificado: '+(videoPreview?.provider||'')"></p>
        <button type="button" class="pa-button" @click="openContentPlayer(videoPreview,videoForm?.title)" :disabled="!videoPreview">Vista previa</button>
        <button type="button" class="pa-button pa-primary" @click="saveContentVideo()" :disabled="!videoPreview">Agregar a la selección</button>
        <button type="button" class="pa-button" @click="videoForm=null;videoPreview=null;++videoGeneration">Cancelar</button>
    </section>
    <template x-if="contentPresentation()"><section class="pa-card"><h3 class="text-xl font-bold">Descripción específica de la presentación</h3><p>Deja estos campos vacíos para heredar la información general.</p><label class="pa-field">Descripción corta<textarea class="pa-input" x-model="contentPresentation().summary" rows="2" maxlength="1000"></textarea></label><label class="pa-field">Descripción detallada<textarea class="pa-input" x-model="contentPresentation().description" rows="4" maxlength="10000"></textarea></label></section></template>
</section>
