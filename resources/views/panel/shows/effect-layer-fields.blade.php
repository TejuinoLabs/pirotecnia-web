<label>Inicio de la capa (ms)<input type="number" min="0" max="60000" step="10" x-model.number="layer.start_ms" @change="changed()"></label>
<label>Duración (ms)<input type="number" min="20" max="60000" step="10" x-model.number="layer.duration_ms" @change="changed()"></label>
<label>Volumen de capa<input type="number" min="0" max="2" step="0.01" x-model.number="layer.gain" @change="changed()"></label>
<div x-show="layerIsVisual(layer)"><label>Posición X<input type="number" min="0" max="1" step="0.01" x-model.number="layer.x" @change="changed()"></label>
<label>Posición Y<input type="number" min="0" max="1" step="0.01" x-model.number="layer.y" @change="changed()"></label>
<label>Escala<input type="number" min="0.01" max="4" step="0.01" x-model.number="layer.scale" @change="changed()"></label>
<label>Rotación gráfica<input type="number" min="-3600" max="3600" step="0.1" x-model.number="layer.rotation" @change="changed()"></label>
<label>Opacidad<input type="number" min="0" max="1" step="0.01" x-model.number="layer.opacity" @change="changed()"></label>
</div><label class="sd-check"><input type="checkbox" x-model="layer.active" @change="changed()">Capa activa</label><label class="sd-check"><input type="checkbox" x-model="layer.muted" @change="changed()">Silenciar audio de capa</label><label class="sd-check"><input type="checkbox" x-model="layer.loop" @change="changed()">Repetir recurso durante la capa</label>
