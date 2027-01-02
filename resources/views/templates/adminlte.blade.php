<!DOCTYPE html>

<html class="dark" lang="es">

@php($panelNav = $panelNav ?? app(\App\Services\Panel\PanelNavigation::class)->build(auth()->user(), request()))
<head>@include('components.media-viewer-config')
    <title>{{ collect($panelNav['groups'])->flatMap(fn ($group) => $group['items'])->firstWhere('active', true)['label'] ?? $panelNav['menu_context']['label'] }} · Pirotecnia San Rafael</title>
    @php($sessionAccess = app(\App\Services\Authorization\AuthorizationService::class)->contract(auth()->user()))
    @php($personalWorkspace = $sessionAccess['active_context'] === 'personal' || str_starts_with($sessionAccess['active_context'], 'commercial_account:'))
    <meta name="access-user" content="{{ auth()->id() }}">
    <meta name="access-context" content="{{ $sessionAccess['active_context'] }}">
    <meta name="access-revision" content="{{ $sessionAccess['revision'] }}">
    <meta charset="utf-8" /><meta name="csrf-token" content="{{ csrf_token() }}">
    <meta content="width=device-width, initial-scale=1.0" name="viewport" />
    <link href="https://fonts.googleapis.com" rel="preconnect" />
    <link crossorigin="" href="https://fonts.gstatic.com" rel="preconnect" />
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&amp;family=Manrope:wght@600;700;800&amp;display=swap"
        rel="stylesheet" />
    <link
        href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&amp;display=swap"
        rel="stylesheet" />
    <style>
        .material-symbols-outlined {
            font-variation-settings: 'FILL' 0, 'wght' 400, 'GRAD' 0, 'opsz' 24;
        }

        body {
            font-family: 'Inter', sans-serif;
        }

        h1,
        h2,
        h3,
        .headline {
            font-family: 'Manrope', sans-serif;
        }
    </style>
    @vite(['resources/css/app.css', 'resources/js/app.js', 'resources/css/request-collaboration.css'])
    @stack('styles')
    @livewireStyles
</head>

<body class="shell min-h-screen overflow-x-hidden bg-primary-900 text-on-primary selection:bg-primary/30"
    x-data="panelNavigation({{ auth()->id() }}, '{{ $panelNav['active_group'] }}')"
    :data-nav-mode="mode" :data-nav-mobile="mobile" :data-nav-accessible="accessible"
    @keydown.escape.window="escape($event)">
    <a href="#main-content" :inert="mobile" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-primary-800 focus:p-3 focus:text-on-primary">Saltar al contenido principal</a>
    <div id="sidebar-overlay" class="shell-overlay" :hidden="!mobile" hidden @click="close()" aria-hidden="true"></div>
    @include('templates.adminlte.grouped-sidebar')
    <div class="shell-tooltip" role="tooltip" :hidden="!tooltip" hidden x-text="tooltip" :style="{ top: tooltipTop + 'px' }"></div>

    <header
        :inert="mobile" class="shell-header fixed inset-x-0 top-0 z-30 flex h-16 items-center border-b border-primary-600/20 bg-primary-900/80 px-4 font-['Manrope'] font-medium shadow-sm backdrop-blur-xl dark:bg-primary-800/80 sm:px-6 lg:px-8">
        <div class="flex w-full items-center gap-3">
            <button
                class="shell-icon inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-on-primary transition-colors hover:bg-primary-700/60"
                id="sidebar-open" type="button" @click="toggleMenu()" aria-label="Mostrar u ocultar navegación" aria-controls="app-sidebar" :aria-expanded="desktop ? mode !== 'hidden' : mobile">
                <span class="material-symbols-outlined" aria-hidden="true">menu</span>
            </button>

            @unless($personalWorkspace)
            <form action="{{ route('search.global') }}"
                class="flex min-w-0 flex-1 items-center rounded-full bg-primary-800 px-3 py-2 transition-all focus-within:ring-1 focus-within:ring-accent/30 lg:max-w-xl lg:px-4"
                method="GET">
                <input
                    class="min-w-0 w-full border-none bg-transparent text-sm text-on-primary placeholder:text-primary-200 focus:ring-0"
                    name="q" aria-label="Buscar eventos, empleados, productos o ventas" placeholder="Buscar…" type="text"
                    value="{{ request('q') }}" />
                <button
                    class="hidden rounded-full bg-primary-700 px-3 py-1 text-xs font-semibold text-on-primary transition hover:bg-primary-600 sm:inline-flex"
                    type="submit">
                    Buscar
                </button>
                <button
                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-primary-700 text-on-primary transition hover:bg-primary-600 sm:hidden"
                    type="submit" aria-label="Buscar">
                    <span class="material-symbols-outlined text-sm" aria-hidden="true">arrow_forward</span>
                </button>
            </form>
            @endunless
            <a href="/workspace" class="max-w-40 truncate text-xs" aria-label="Ir al inicio">{{ $panelNav['menu_context']['scope_type']==='personal'?'Mi cuenta de cliente':$panelNav['menu_context']['label'] }}</a>

            <div class="ml-auto flex items-center gap-2 sm:gap-4">
                @unless($personalWorkspace)
                    @include('components.request-attention')
                @endunless
                <div class="mx-1 hidden h-8 w-px bg-primary-600/40 sm:block"></div>
                <div class="hidden items-center gap-3 sm:flex">
                    <span class="hidden text-sm text-on-primary lg:inline">Pirotecnia San Rafael</span>
                    <div
                        class="flex h-8 w-8 items-center justify-center rounded-full border border-primary-600/40 bg-primary-700 text-on-primary">
                        <span class="material-symbols-outlined text-lg">shield_person</span>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <main id="main-content" tabindex="-1" class="shell-main min-h-screen" :inert="mobile">
        @include('templates.adminlte.module-scope')
        @hasSection('main-content')
            @yield('main-content')
        @else
            @yield('content')
        @endif
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const syncResponsiveTables = (root = document) => {
                root.querySelectorAll('table').forEach((table) => {
                    if (table.dataset.mobileCards === 'off') {
                        return;
                    }

                    if (!table.classList.contains('responsive-stack-table')) {
                        table.classList.add('responsive-stack-table');
                    }

                    if (
                        !table.classList.contains('responsive-stack-table-dark') &&
                        !table.classList.contains('responsive-stack-table-light')
                    ) {
                        table.classList.add('responsive-stack-table-light');
                    }

                    const headers = Array.from(table.querySelectorAll('thead th')).map((header) =>
                        header.textContent.replace(/\s+/g, ' ').trim()
                    );

                    if (headers.length === 0) {
                        return;
                    }

                    table.querySelectorAll('tbody tr').forEach((row) => {
                        Array.from(row.children).forEach((cell, index) => {
                            if (!(cell instanceof HTMLTableCellElement) || cell.tagName !== 'TD') {
                                return;
                            }

                            if (cell.dataset.label && cell.dataset.label.trim() !== '') {
                                return;
                            }

                            const label = headers[index] ?? '';

                            if (label !== '') {
                                cell.dataset.label = label;
                            }
                        });
                    });
                });
            };

            let responsiveSyncScheduled = false;
            const scheduleResponsiveTableSync = () => {
                if (responsiveSyncScheduled) {
                    return;
                }

                responsiveSyncScheduled = true;

                window.requestAnimationFrame(() => {
                    responsiveSyncScheduled = false;
                    syncResponsiveTables();
                });
            };

            syncResponsiveTables();

            document.addEventListener('livewire:navigated', () => {
                syncResponsiveTables();
            });

            document.addEventListener('livewire:initialized', () => {
                if (window.Livewire?.hook) {
                    window.Livewire.hook('morphed', ({ el }) => {
                        syncResponsiveTables(el);
                    });
                }
            });

            const tableObserver = new MutationObserver(() => {
                scheduleResponsiveTableSync();
            });

            tableObserver.observe(document.body, {
                childList: true,
                subtree: true,
            });
        });
    </script>

    @yield('extra-script')
    @livewireScriptConfig
</body>

</html>
