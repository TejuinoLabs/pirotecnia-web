@props(['groups'])
<div class="shell-directory">
    @forelse($groups as $group)
        <section id="directory-{{ $group['id'] }}" aria-labelledby="directory-title-{{ $group['id'] }}">
            <h2 id="directory-title-{{ $group['id'] }}">{{ $group['label'] }}</h2>
            @foreach(collect($group['items'])->where('advanced', false) as $item)
                <a class="shell-directory-link" href="{{ $item['href'] }}">
                    <span class="material-symbols-outlined text-primary-200" aria-hidden="true">{{ $item['icon'] }}</span>
                    <span class="min-w-0 flex-1"><span class="block text-sm font-medium">{{ $item['label'] }}</span>@if($item['description'])<span class="mt-1 block text-xs text-primary-200">{{ $item['description'] }}</span>@endif</span>
                    <span class="material-symbols-outlined text-primary-200" aria-hidden="true">chevron_right</span>
                </a>
            @endforeach
            @if(collect($group['items'])->contains('advanced', true))
                <details><summary>Opciones heredadas</summary>
                    @foreach(collect($group['items'])->where('advanced', true) as $item)
                        <a class="shell-directory-link" href="{{ $item['href'] }}"><span class="min-w-0"><span class="block text-sm">{{ $item['label'] }}</span><span class="mt-1 block text-xs text-primary-200">{{ $item['description'] }}</span></span></a>
                    @endforeach
                </details>
            @endif
        </section>
    @empty
        <p class="text-sm text-primary-200">No hay opciones disponibles para tus permisos actuales.</p>
    @endforelse
</div>
