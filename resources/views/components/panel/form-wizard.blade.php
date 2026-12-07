@props(['steps'])
<nav aria-label="Progreso de revisión documental"><ol class="admin-wizard">
@foreach($steps as $index => $label)
<li><button type="button" @click="wizardGo({{ $index }})" :disabled="busy||!!pending||{{ $index }}>maxStep" :aria-current="step==={{ $index }}?'step':null">{{ $index + 1 }}. {{ $label }}</button></li>
@endforeach
</ol></nav>
