<aside id="app-sidebar" class="shell-sidebar bg-primary-100 dark:bg-primary-800 text-on-primary shadow-2xl"
    :inert="desktop ? mode === 'hidden' : !mobile" :role="!desktop && mobile ? 'dialog' : null"
    :aria-modal="!desktop && mobile ? 'true' : null" aria-label="Navegación principal" @keydown="keyboard($event)">
    <div class="shell-brand">
        <span class="material-symbols-outlined text-secondary" aria-hidden="true">explosion</span>
        <span class="shell-label min-w-0"><strong class="block truncate text-sm">Pirotecnia San Rafael</strong><span class="block text-xs text-primary-200">Detonando emociones</span></span>
        <button id="sidebar-close" type="button" class="shell-mobile-close shell-icon" aria-label="Cerrar navegación" @click="close()"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
    </div>
    @php
        $internalMenu=!in_array($panelNav['active_context']['scope_type'],['personal','commercial_account'],true);
        $experienceId=$internalMenu?'global':$panelNav['active_context']['id'];
        $otherAccounts=collect($panelNav['workspaces'])->where('id','!=',$experienceId);
    @endphp
    <div class="px-3 py-2 shell-label">
        <p class="text-sm font-semibold">{{ $internalMenu?'Panel interno':($panelNav['active_context']['scope_type']==='personal'?'Mi cuenta de cliente':$panelNav['active_context']['label']) }}</p>
        @if($otherAccounts->isNotEmpty())
            <details class="mt-2"><summary class="min-h-10 cursor-pointer text-sm underline">Cambiar cuenta</summary>
                @foreach($otherAccounts as $destination)
                    <form action="/workspace/context" method="POST">@csrf<input type="hidden" name="context" value="{{ $destination['id'] }}"><input type="hidden" name="return_to" value="{{ $destination['web_path'] }}"><button class="min-h-12 w-full rounded-lg p-2 text-left text-sm hover:bg-primary-700">{{ $destination['label'] }}</button></form>
                @endforeach
            </details>
        @endif
    </div>
    <div class="shell-nav-scroll">
        <nav aria-label="Módulos del panel">
            @foreach(collect($panelNav['groups'])->sortByDesc('direct') as $group)
                @if($group['direct'])
                    @foreach($group['items'] as $item)
                        <a class="shell-nav-item shell-pos" href="{{ $item['href'] }}" data-nav-link data-nav-aliases="{{ json_encode($item['aliases']) }}" aria-label="{{ $item['label'] }}" @if($item['active']) aria-current="page" @endif
                            @mouseenter="hint($event, @js($item['label']))" @focus="hint($event, @js($item['label']))" @mouseleave="tooltip = ''" @blur="tooltip = ''">
                            <span class="material-symbols-outlined" aria-hidden="true">{{ $item['icon'] }}</span><span class="shell-label">{{ $item['label'] }}</span>
                        </a>
                    @endforeach
                @else
                    <section class="shell-nav-group" data-nav-group="{{ $group['id'] }}">
                        <button type="button" class="shell-group-toggle" data-nav-toggle="{{ $group['id'] }}" aria-controls="nav-{{ $group['id'] }}"
                            :aria-expanded="!!groups['{{ $group['id'] }}']" aria-label="{{ $group['label'] }}" @click="toggleGroup('{{ $group['id'] }}')"
                            @mouseenter="hint($event, @js($group['label']))" @focus="hint($event, @js($group['label']))" @mouseleave="tooltip = ''" @blur="tooltip = ''">
                            <span class="material-symbols-outlined" aria-hidden="true">{{ $group['icon'] }}</span><span class="shell-label flex-1 text-left">{{ $group['label'] }}</span>
                            <span class="shell-label material-symbols-outlined shell-chevron" aria-hidden="true" :class="groups['{{ $group['id'] }}'] ? 'rotate-180' : ''">expand_more</span>
                        </button>
                        <div id="nav-{{ $group['id'] }}" :hidden="!groups['{{ $group['id'] }}']" @unless($group['active']) hidden @endunless>
                            @foreach($group['items'] as $item)
                                <a href="{{ $item['href'] }}" data-nav-link data-nav-aliases="{{ json_encode($item['aliases']) }}" class="shell-nav-item" aria-label="{{ $item['label'] }}" @if($item['active']) aria-current="page" @endif
                                    @mouseenter="hint($event, @js($item['label']))" @focus="hint($event, @js($item['label']))" @mouseleave="tooltip = ''" @blur="tooltip = ''">
                                    <span class="material-symbols-outlined" aria-hidden="true">{{ $item['icon'] }}</span><span class="shell-label">{{ $item['label'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endif
            @endforeach
        </nav>
    </div>
    <footer class="shell-account">
        <div class="flex min-w-0 items-center gap-2 px-2 py-2" aria-label="Cuenta: {{ auth()->user()->name }}">
            <span class="shell-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span><span class="shell-label truncate text-sm">{{ auth()->user()->name }}</span>
        </div>
        <div class="shell-account-controls">
            <button type="button" class="shell-icon shell-desktop-collapse" @click="mode = mode === 'compact' ? 'expanded' : 'compact'; tooltip = ''" :aria-label="mode === 'compact' ? 'Expandir menú' : 'Contraer menú'" :title="mode === 'compact' ? 'Expandir menú' : 'Contraer menú'"><span class="material-symbols-outlined" aria-hidden="true" x-text="mode === 'compact' ? 'keyboard_double_arrow_right' : 'keyboard_double_arrow_left'">keyboard_double_arrow_left</span></button>
            <button type="button" class="shell-icon" @click="accessible = !accessible" :aria-pressed="accessible" aria-label="Ampliar controles de navegación" title="Ampliar controles de navegación"><span class="material-symbols-outlined" aria-hidden="true">accessibility_new</span></button>
            <a href="{{ route('logout') }}" class="shell-icon" aria-label="Cerrar sesión" title="Cerrar sesión"><span class="material-symbols-outlined" aria-hidden="true">logout</span></a>
        </div>
    </footer>
</aside>
