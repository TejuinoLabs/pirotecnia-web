<dialog x-ref="scannerDialog" class="pos-scanner" wire:ignore aria-labelledby="pos-scanner-title"
    @cancel.prevent="closeScanner()" @close="if(scannerOpen && !$el.open) closeScanner()">
    <header class="scanner-header">
        <h2 id="pos-scanner-title" x-ref="scannerTitle" tabindex="-1">Escanear productos</h2>
        <button type="button" @click="closeScanner()" aria-label="Cerrar identificación">Cerrar ✕</button>
    </header>
    <p x-text="scannerCartEnabled ? 'Decoración y accesorios habilitados: se agrega una presentación al carrito por lectura estable.' : 'Consulta de solo lectura; no modifica el carrito ni las existencias.'"></p>
    <div class="scanner-viewport" :data-state="scanner.status" :aria-busy="scanner.starting">
        <video x-ref="scannerVideo" playsinline webkit-playsinline muted autoplay
            aria-label="Cámara para identificar productos"></video>
        <div x-ref="scannerGuide" class="scanner-guide" aria-hidden="true"><span>+</span></div>
        <p class="scanner-camera-note" :hidden="scanner.cameraActive"
            x-text="scanner.starting?'Abriendo cámara…':'Cámara detenida'"></p>
    </div>
    <p class="scanner-status" role="status" aria-live="polite" x-text="scanner.message"></p>
    <progress aria-label="Estabilidad de la identificación" max="1" :value="scanner.progress"></progress>
    <p class="scanner-error" role="alert" :hidden="!scanner.error" x-text="scanner.error"></p>
    <section class="scanner-last" aria-label="Producto identificado" :hidden="!scanner.last">
        <h3 x-text="scanner.last?.name"></h3>
        <p x-text="scanner.last?.presentation"></p>
        <p x-text="'SKU: '+(scanner.last?.sku || 'Sin SKU registrado')"></p>
        <p :hidden="scanner.last?.active">Producto o presentación inactiva. Requiere revisión del catálogo.</p>
        <p :hidden="!scannerCartEnabled || !scanner.last || scanner.last?.cart_eligible">La incorporación desde el escáner requiere clasificar este producto como decoración o accesorio sin composición pirotécnica y revisar sus requisitos documentales en el catálogo.</p>
        <div :hidden="!scanner.reviewPending || scannerCartPending">
            <p x-text="scanner.last?.review_reason"></p>
            <p>Confirma el resultado de la revisión física. Esto no autoriza una venta ni ajusta el inventario.</p>
            <button type="button" @click="scannerReview('verified')">Verificado físicamente</button>
            <button type="button" @click="scannerReview('not_found')">No localizado</button>
            <button type="button" @click="scannerReview('rejected')">Rechazar identificación</button>
        </div>
    </section>
    <details class="scanner-settings">
        <summary>Controles de cámara y sonido</summary>
        <div class="scanner-controls">
            <label>Cámara<select x-model="scanner.deviceId" @change="scannerCamera()"
                    :disabled="scanner.busy || scannerCartPending || scanner.starting || scanner.reviewPending">
                    <option value="">Trasera preferida</option><template x-for="camera in scanner.cameras"
                        :key="camera.id">
                        <option :value="camera.id" x-text="camera.label"></option>
                    </template>
                </select></label>
            <button type="button" @click="scannerTorch()" :hidden="!scanner.torchSupported"
                :disabled="!scanner.cameraActive" :aria-pressed="scanner.torchOn"
                x-text="scanner.torchOn?'Apagar linterna':'Encender linterna'"></button>
            <label :hidden="!scanner.zoomSupported">Acercamiento <span
                    x-text="Number(scanner.zoom).toFixed(1)+'×'"></span><input type="range"
                    aria-label="Acercamiento de cámara" :min="scanner.zoomMin" :max="scanner.zoomMax"
                    :step="scanner.zoomStep" x-model.number="scanner.zoom" @change="scannerZoom()"
                    :disabled="!scanner.cameraActive || scanner.reviewPending"></label>
        </div>
        <div class="scanner-options"><label><input type="checkbox" x-model="prefs.sound"
                    @change="preference(); prepareScannerAudio()">Sonido de identificación</label><label><input
                    type="checkbox" x-model="prefs.haptic" @change="preference()">Vibración</label></div>
    </details>
    <button type="button" @click="scannerCamera()" :hidden="scanner.cameraActive"
        :disabled="scanner.busy || scannerCartPending || scanner.starting || scanner.reviewPending">Activar cámara</button>
    <form class="scanner-manual" @submit.prevent="scannerManual()"><label for="scanner-manual-code">Código manual<input
                id="scanner-manual-code" x-model="scanner.manual" type="text" maxlength="255" autocomplete="off"
                autocapitalize="off" spellcheck="false" :disabled="scanner.busy || scannerCartPending || scanner.reviewPending"
                enterkeyhint="search"></label><button type="submit"
            :disabled="scanner.busy || scannerCartPending || scanner.reviewPending || !scanner.manual.length">Identificar</button></form>
    <details class="scanner-history">
        <summary x-text="'Historial de esta sesión ('+scanner.history.length+'/100)'"></summary>
        <p>Solo permanece durante esta sesión; no sustituye un conteo de inventario.</p>
        <ol><template x-for="entry in scanner.history" :key="entry.id">
                <li><strong x-text="entry.name"></strong><span
                        x-text="' · '+entry.presentation+' · SKU '+entry.sku"></span>
                    <p
                        x-text="new Date(entry.timestamp).toLocaleTimeString('es-MX')+' · '+({pending:'Pendiente de revisión',verified:'Verificado físicamente',not_found:'No localizado',rejected:'Rechazado',identified:'Identificado'}[entry.review])">
                    </p>
                </li>
            </template></ol>
    </details>
    <p>Retira el código al menos medio segundo para volver a identificarlo. Compatible con QR, Code 39, Code 128, EAN,
        UPC y Data Matrix. Los enlaces QR no se abren.</p>
    <p class="scanner-privacy">Las imágenes se analizan en tu dispositivo; no se envían ni se guardan.</p>
    <button type="button" @click="closeScanner()">Finalizar identificación</button>
</dialog>
