<details open><summary>Apariencia</summary>
<label>Forma del estallido<select x-model="config.shape" @change="changed()"><template x-for="(preset,key) in catalog.visual_presets" :key="key"><option :value="key" x-text="preset.label"></option></template></select></label>
<label>Color principal<input type="color" x-model="config.primary_color" @input="changed()"></label><label>Color secundario<input type="color" x-model="config.secondary_color" @input="changed()"></label><label class="sd-check"><input type="checkbox" x-model="config.multicolor" @change="changed()">Paleta multicolor</label>
<label>Opacidad<input type="number" min="0" max="1" step="0.05" x-model.number="config.opacity" @change="changed()"></label>
<label>Brillo visual<input type="number" min="0.1" max="2" step="0.1" x-model.number="config.brightness" @change="changed()"></label>
<label>Tamaño de píxel<input type="number" min="1" max="12" step="1" x-model.number="config.pixel_size" @change="changed()"></label>
<label>Escala gráfica<input type="number" min="0.1" max="2" step="0.05" x-model.number="config.graphic_scale" @change="changed()"></label>
</details>
<details><summary>Partículas</summary><label>Distribución gráfica<select x-model="config.distribution" @change="changed()"><option value="random">Variación con semilla</option><option value="uniform">Uniforme</option><option value="spiral">Espiral</option></select></label>
<label>Cantidad de partículas virtuales<input type="number" min="8" max="600" step="1" x-model.number="config.particle_count" @change="changed()"></label>
<label>Tamaño gráfico<input type="number" min="0.5" max="8" step="0.1" x-model.number="config.particle_size" @change="changed()"></label>
<label>Expansión visual<input type="number" min="0.1" max="1.4" step="0.05" x-model.number="config.expansion" @change="changed()"></label>
<label>Desvanecimiento<input type="number" min="0.1" max="5" step="0.1" x-model.number="config.fade" @change="changed()"></label>
<label>Estelas<input type="number" min="0" max="1" step="0.05" x-model.number="config.trail_length" @change="changed()"></label>
<label>Curvatura decorativa<input type="number" min="0" max="1" step="0.05" x-model.number="config.curvature" @change="changed()"></label>
<label>Parpadeo<input type="number" min="0" max="1" step="0.05" x-model.number="config.flicker" @change="changed()"></label>
<label>Variación de tamaño<input type="number" min="0" max="1" step="0.05" x-model.number="config.size_variation" @change="changed()"></label>
<label>Variación de color<input type="number" min="0" max="1" step="0.05" x-model.number="config.color_variation" @change="changed()"></label>
</details>
<details><summary>Animación</summary><label>Transición<select x-model="config.transition" @change="changed()"><option value="smooth">Suave</option><option value="linear">Lineal</option><option value="soft">Progresiva</option></select></label>
<label>Duración visual por ciclo (ms)<input type="number" min="200" max="10000" step="10" x-model.number="config.duration_ms" @change="changed()"></label>
<label>Velocidad visual<input type="number" min="0.25" max="2" step="0.05" x-model.number="config.playback_speed" @change="changed()"></label>
<label>Aparición (fracción)<input type="number" min="0" max="0.4" step="0.01" x-model.number="config.appear" @change="changed()"></label>
<label>Desaparición (fracción)<input type="number" min="0.05" max="0.8" step="0.01" x-model.number="config.disappear" @change="changed()"></label>
<label>Repeticiones<input type="number" min="1" max="8" step="1" x-model.number="config.repetitions" @change="changed()"></label>
<label>Intervalo artístico (ms)<input type="number" min="0" max="3000" step="10" x-model.number="config.interval_ms" @change="changed()"></label>
<label>Dirección gráfica (grados)<input type="number" min="-360" max="360" step="0.1" x-model.number="config.direction" @change="changed()"></label>
</details>
<details><summary>Configuración avanzada</summary>
<label>Semilla de variación<input type="number" min="0" max="2147483647" step="1" x-model.number="config.seed" @change="changed()"></label>
<label>Anclaje X (0–1)<input type="number" min="0" max="1" step="0.01" x-model.number="config.anchor_x" @change="changed()"></label>
<label>Anclaje Y (0–1)<input type="number" min="0" max="1" step="0.01" x-model.number="config.anchor_y" @change="changed()"></label>
</details>
