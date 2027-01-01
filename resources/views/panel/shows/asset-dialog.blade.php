<dialog x-ref="assetDialog" class="sd-dialog" aria-labelledby="sd-asset-title">
    <form @submit.prevent="saveAsset()">
        <header><h2 id="sd-asset-title" x-text="assetEditing?'Editar recurso visual':'Agregar efectos GIF'"></h2><button type="button" @click="$refs.assetDialog.close()" :disabled="libraryBusy" aria-label="Cerrar recursos">Cerrar</button></header>
        <p>La duración es visual y corresponde a la animación; no representa la duración real del producto.</p>
        <label x-show="!assetEditing">Archivos GIF<input x-ref="assetFiles" type="file" accept="image/gif,.gif" multiple :disabled="libraryBusy||!!assetEditing" @change="assetFiles=[...$event.target.files]"></label>
        <p x-show="!assetEditing">Hasta 5 MB por GIF. Puedes seleccionar varios; se conservará el nombre de cada archivo.</p>
        <label>Nombre del recurso<input x-model="assetForm.name" maxlength="160" :required="!!assetEditing||assetFiles.length===1" :disabled="libraryBusy"></label>
        <label>Categoría<select x-model="assetForm.category" :disabled="libraryBusy"><option value="bombas">Bombas</option><option value="candiles">Candiles</option><option value="cakes">Cakes</option><option value="genericos">Genéricos</option></select></label>
        <label>Buscar producto asociado<input type="search" x-model="productSearch" @input.debounce.350ms="context()" placeholder="Nombre o SKU" :disabled="libraryBusy"></label>
        <label>Producto, opcional<select x-model="assetForm.product_id" :disabled="libraryBusy"><option value="">Efecto genérico · sin producto</option><template x-for="product in ctx.products" :key="product.id"><option :value="product.id" x-text="product.name+' · '+(product.sku||'')"></option></template></select></label>
        <div class="sd-input-grid"><label>Anclaje X (0–1)<input type="number" min="0" max="1" step="0.01" x-model="assetForm.anchor_x" required :disabled="libraryBusy"></label><label>Anclaje Y (0–1)<input type="number" min="0" max="1" step="0.01" x-model="assetForm.anchor_y" required :disabled="libraryBusy"></label><label>Escala predeterminada<input type="number" min="0.01" max="10" step="0.01" x-model="assetForm.default_scale" required :disabled="libraryBusy"></label></div>
        <label class="sd-check"><input type="checkbox" x-model="assetForm.active" :disabled="libraryBusy">Recurso activo</label>
        <p x-show="assetEditing">Las propiedades de las instancias existentes se conservan. Para otra animación, crea un recurso nuevo.</p>
        <p role="status" x-text="libraryProgress"></p><p role="alert" x-show="error" x-text="message"></p>
        <footer><button type="button" @click="$refs.assetDialog.close()" :disabled="libraryBusy">Cancelar</button><button class="sd-primary" type="submit" :disabled="libraryBusy" x-text="libraryBusy?'Procesando…':'Guardar recurso'"></button></footer>
    </form>
</dialog>
