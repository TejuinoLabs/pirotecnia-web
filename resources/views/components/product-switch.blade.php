@props(['model','label'])
<label class="product-switch flex min-w-0 min-h-14 cursor-pointer items-center justify-between gap-4 rounded-xl border border-primary-600 p-3"><span class="switch-label min-w-0">{{ $label }}</span><input type="checkbox" role="switch" x-model="{{ $model }}" {{ $attributes->class(['sr-only']) }}><span aria-hidden="true" class="pa-switch-track"></span></label>
