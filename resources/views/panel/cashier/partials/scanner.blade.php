<dialog x-ref="scannerDialog" class="pos-scanner" wire:ignore aria-labelledby="pos-scanner-title"
    @cancel.prevent="closeScanner()" @close="if(scannerOpen && !$el.open) closeScanner()">
    <header class="scanner-header"><h2 id="pos-scanner-title" x-ref="scannerTitle" tabindex="-1">Escanear código</h2>
        <button type="button" @click="closeScanner()" aria-label="Cerrar escáner">Cerrar ✕</button></header>
    <div class="scanner-viewport" :aria-busy="scanner.starting">
        <video x-ref="scannerVideo" playsinline webkit-playsinline muted autoplay aria-label="Vista de la cámara para leer códigos"></video>
        <div class="scanner-guide" aria-hidden="true"><span></span></div>
        <p class="scanner-camera-note" :hidden="scanner.cameraActive" x-text="scanner.starting?'Abriendo cámara…':'Cámara detenida; puedes escribir el código.'"></p>
    </div>
    <p class="scanner-status" role="status" aria-live="polite" x-text="scanner.message"></p>
    <p role="status" :hidden="!scanner.queued" x-text="'Lecturas pendientes: '+scanner.queued+'. Se procesan una a la vez.'"></p>
    <p class="scanner-error" role="alert" :hidden="!scanner.error" x-text="scanner.error"></p>
    <div class="scanner-controls">
        <label>Cámara<select x-model="scanner.deviceId" @change="scannerCamera()" :disabled="scanner.busy || scanner.starting || !scanner.cameras.length"><option value="">Cámara trasera preferida</option><template x-for="camera in scanner.cameras" :key="camera.id"><option :value="camera.id" x-text="camera.label"></option></template></select></label>
        <button type="button" @click="scannerTorch()" :hidden="!scanner.torchSupported" :disabled="!scanner.cameraActive || scanner.busy" :aria-pressed="scanner.torchOn" x-text="scanner.torchOn?'Apagar linterna':'Encender linterna'"></button>
        <button type="button" @click="scannerCamera()" :hidden="scanner.cameraActive" :disabled="scanner.busy || scanner.starting">Activar cámara</button>
        <label :hidden="!scanner.zoomSupported">Acercamiento <span x-text="Number(scanner.zoom).toFixed(1)+'×'"></span><input type="range" aria-label="Acercamiento de cámara" :min="scanner.zoomMin" :max="scanner.zoomMax" :step="scanner.zoomStep" x-model.number="scanner.zoom" @change="scannerZoom()" :disabled="!scanner.cameraActive || scanner.busy"></label>
    </div>
    <div class="scanner-options"><label><input type="checkbox" x-model="scanner.continuous" @change="scannerPreference()" :disabled="scanner.busy || scanner.queued > 0">Escaneo continuo</label>
        <label><input type="checkbox" x-model="prefs.sound" @change="preference()">Sonido</label><label><input type="checkbox" x-model="prefs.haptic" @change="preference()">Vibración</label></div>
    <p>Retira el código de la imagen antes de volver a escanearlo. También puedes usar «Agregar otra unidad del último código» o ajustar cantidades desde el carrito.</p>
    <section class="scanner-last" aria-label="Último producto agregado" :hidden="!scanner.last">
        <h3>Último producto agregado</h3><strong x-text="scanner.last?.product"></strong><p x-text="scanner.last?.presentation"></p><p x-text="'Cantidad en el carrito: '+(scanner.last?.quantity??0)"></p>
        <button type="button" @click="scannerRepeat()" :disabled="scanner.busy || !scanner.repeatAvailable">Agregar otra unidad del último código</button>
    </section>
    <p>Compatible con QR, Code 39, Code 128, EAN, UPC y Data Matrix. Se busca el identificador registrado; los enlaces QR no se abren.</p>
    <form class="scanner-manual" @submit.prevent="scannerManual()"><label for="scanner-manual-code">Escribir código manualmente<input id="scanner-manual-code" x-model="scanner.manual" type="text" maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false" :disabled="scanner.busy" enterkeyhint="go"></label><button type="submit" :disabled="scanner.busy || !scanner.manual.length">Buscar y agregar</button></form>
    <p class="scanner-privacy">La lectura se realiza en tu dispositivo. Las imágenes de la cámara no se envían ni se guardan.</p>
</dialog>
