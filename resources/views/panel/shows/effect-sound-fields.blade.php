<details open><summary>Síntesis digital</summary><label>Oscilador<select x-model="config.waveform" @change="changed()"><option value="sine">Senoidal</option><option value="triangle">Triangular</option><option value="square">Cuadrada</option><option value="sawtooth">Diente de sierra</option><option value="noise">Ruido artificial</option></select></label><label>Filtro digital<select x-model="config.filter" @change="changed()"><option value="lowpass">Paso bajo</option><option value="highpass">Paso alto</option></select></label>
<label x-show="config.waveform!=='noise'">Frecuencia digital inicial (Hz)<input type="number" min="40" max="10000" step="1" x-model.number="config.frequency_start" @change="changed()"></label>
<label x-show="config.waveform!=='noise'">Frecuencia digital final (Hz)<input type="number" min="40" max="10000" step="1" x-model.number="config.frequency_end" @change="changed()"></label>
<label x-show="config.waveform!=='noise'">Mezcla de ruido artificial<input type="number" min="0" max="1" step="0.01" x-model.number="config.noise" @change="changed()"></label>
<label>Entrada de la envolvente (ms)<input type="number" min="1" max="1000" step="1" x-model.number="config.attack_ms" @change="changed()"></label>
<label>Desvanecimiento digital<input type="number" min="0.1" max="12" step="0.1" x-model.number="config.decay" @change="changed()"></label>
<label>Corte del filtro (Hz)<input type="number" min="40" max="10000" step="1" x-model.number="config.cutoff" @change="changed()"></label>
<label>Pulsos digitales<input type="number" min="1" max="80" step="1" x-model.number="config.pulses" @change="changed()"></label>
<label>Variación rítmica<input type="number" min="0" max="1" step="0.05" x-model.number="config.pulse_jitter" @change="changed()"></label>
<label>Nivel del sintetizador<input type="number" min="0" max="1" step="0.01" x-model.number="config.volume" @change="changed()"></label>
<label>Duración base (ms)<input type="number" min="100" max="15000" step="10" x-model.number="config.duration_ms" @change="changed()"></label>
<label>Semilla sonora<input type="number" min="0" max="2147483647" step="1" x-model.number="config.seed" @change="changed()"></label>
</details>
