<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>TDChronos · {{ $title ?? __('ui.public.title') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script>
        // Tema compartido con el panel (tc.theme + .dark, ISSUE-167): la
        // superficie pública arranca oscura salvo preferencia clara.
        try {
            if (window.localStorage.getItem('tc.theme') !== 'light') {
                document.documentElement.classList.add('dark');
            }
        } catch (e) { document.documentElement.classList.add('dark'); }
    </script>
</head>
<body class="public-body tc-shell min-h-screen flex flex-col font-sans text-[var(--tc-text)] antialiased">
    {{-- Menú superior compartido (ISSUE-167): marca, portada, Acerca de,
         acceso a sesión/panel y conmutador de tema claro/oscuro. --}}
    <header class="border-b border-[var(--tc-border)]" data-field="public-nav">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-4 py-3">
            <a href="{{ url('/') }}" class="text-lg font-semibold tracking-tight no-underline">
                TDChronos <span class="text-muted font-normal">2.0</span>
            </a>
            <nav class="flex items-center gap-1 text-sm" aria-label="{{ __('ui.public.nav_aria') }}">
                <a href="{{ url('/') }}" class="rounded-md px-3 py-1.5 no-underline hover:bg-[var(--tc-bg-muted)]">
                    {{ __('ui.public.nav_home') }}
                </a>
                <a href="{{ route('about') }}" class="rounded-md px-3 py-1.5 no-underline hover:bg-[var(--tc-bg-muted)]">
                    {{ __('ui.public.nav_about') }}
                </a>
                @auth
                    <a href="{{ route('panel.home') }}" class="rounded-md px-3 py-1.5 font-medium no-underline hover:bg-[var(--tc-bg-muted)]">
                        {{ __('ui.public.nav_panel') }}
                    </a>
                @else
                    <a href="{{ route('login') }}" class="rounded-md px-3 py-1.5 font-medium no-underline hover:bg-[var(--tc-bg-muted)]">
                        {{ __('ui.public.nav_login') }}
                    </a>
                @endauth
                <button
                    type="button"
                    class="icon-btn"
                    onclick="window.tcToggleTheme()"
                    aria-label="{{ __('ui.public.theme_toggle') }}"
                    title="{{ __('ui.public.theme_toggle') }}"
                    data-field="theme-toggle"
                >
                    <i data-lucide="moon-star"></i>
                </button>
            </nav>
        </div>
    </header>

    <main class="flex-1">
        {{ $slot }}
    </main>

    {{-- Pie compartido (ISSUE-167): copyright con el año en curso. --}}
    <footer class="border-t border-[var(--tc-border)]" data-field="public-footer">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-2 px-4 py-6 text-sm text-muted">
            <span>© {{ now()->year }} TDChronos · {{ __('ui.public.footer_tagline') }}</span>
            <a href="{{ route('about') }}" class="no-underline hover:underline">{{ __('ui.public.nav_about') }}</a>
        </div>
    </footer>

    @livewireScripts
</body>
</html>
