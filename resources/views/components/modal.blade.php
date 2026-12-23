@props(['title' => ''])

<div {{ $attributes->merge(['class' => 'fixed inset-0 z-[80] hidden items-center justify-center bg-primary-900/75 p-4 backdrop-blur-sm']) }}
    data-app-modal aria-hidden="true" aria-modal="true" aria-labelledby="{{ $attributes['id'] }}-title" role="dialog" tabindex="-1"
    onclick="if (event.target === this) window.dispatchEvent(new CustomEvent('app-modal-close', { detail: { id: '{{ $attributes['id'] }}' } }));">
    <div class="flex max-h-[calc(100dvh-2rem)] w-full max-w-3xl flex-col overflow-hidden rounded-3xl border border-primary-600/50 bg-primary-800 shadow-2xl shadow-primary-900/40"
        onclick="event.stopPropagation()">
        <div class="flex shrink-0 items-center justify-between gap-4 border-b border-primary-700/60 px-6 py-5">
            <div id="{{ $attributes['id'] }}-title" class="min-w-0">
                @if (isset($header))
                    {{ $header }}
                @else
                    <h4 class="break-words text-xl font-bold text-on-primary">{{ $title }}</h4>
                @endif
            </div>
            <button
                class="inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-primary-700 text-on-primary transition-colors hover:bg-primary-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary"
                aria-label="Cerrar diálogo"
                onclick="window.dispatchEvent(new CustomEvent('app-modal-close', { detail: { id: '{{ $attributes['id'] }}' } }));"
                type="button">
                <span aria-hidden="true" class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>

        @isset($body)
            <div {{ $body->attributes->merge(['class' => 'min-h-0 overflow-y-auto overscroll-contain px-6 py-6']) }}>
                {{ $body }}
            </div>
        @endisset

        @isset($footer)
            <div {{ $footer->attributes->merge(['class' => 'shrink-0 border-t border-primary-700/60 px-6 py-5']) }}>
                {{ $footer }}
            </div>
        @endisset
    </div>
</div>
