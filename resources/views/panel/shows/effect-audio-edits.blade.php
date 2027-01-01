<details open><summary>Edición sonora no destructiva</summary>
<label>Recorte inicial (ms)<input type="number" min="0" max="59980" step="1" x-model.number="audioEdits.trim_start_ms" @change="changed()"></label>
<label>Recorte final (ms)<input type="number" min="20" max="60000" step="1" x-model.number="audioEdits.trim_end_ms" @change="changed()"></label>
<label>Volumen<input type="number" min="0" max="2" step="0.01" x-model.number="audioEdits.gain" @change="changed()"></label>
<label>Entrada gradual (ms)<input type="number" min="0" max="10000" step="1" x-model.number="audioEdits.fade_in_ms" @change="changed()"></label>
<label>Salida gradual (ms)<input type="number" min="0" max="10000" step="1" x-model.number="audioEdits.fade_out_ms" @change="changed()"></label>
<label>Cambio de tono digital (semitonos)<input type="number" min="-12" max="12" step="0.1" x-model.number="audioEdits.pitch_semitones" @change="changed()"></label>
<label>Velocidad<input type="number" min="0.25" max="2" step="0.05" x-model.number="audioEdits.speed" @change="changed()"></label>
<label>Repeticiones<input type="number" min="1" max="8" step="1" x-model.number="audioEdits.repeats" @change="changed()"></label>
<label class="sd-check"><input type="checkbox" x-model="audioEdits.normalize" @change="changed()">Normalizar pico digital</label><label class="sd-check"><input type="checkbox" x-model="audioEdits.muted" @change="changed()">Silenciar recurso</label></details>
