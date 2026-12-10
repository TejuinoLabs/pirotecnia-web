@php
    $id = $fieldId($name);
    $htmlName = str_starts_with($name,'payload.') ? 'payload['.substr($name,8).']' : $name;
    $invalid = $formErrors->has($name);
@endphp
<div class="wc-field">
    <label for="{{ $id }}">{{ $label }}@if(in_array($name, \App\Services\Website\WebsiteContentService::requiredFields($section), true))<span class="wc-required"> · Obligatorio al aprobar</span>@endif</label>
    @if($type==='textarea')<textarea id="{{ $id }}" name="{{ $htmlName }}" rows="{{ str_contains($name,'body')?5:3 }}" maxlength="{{ $max }}" @if($invalid) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>{{ $current }}</textarea>
    @else<input id="{{ $id }}" name="{{ $htmlName }}" type="{{ $type }}" maxlength="{{ $max }}" value="{{ $current }}" @if($invalid) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>@endif
    @if($invalid)<p id="{{ $id }}-error" class="wc-field-error">{{ $formErrors->first($name) }}</p>@endif
</div>
