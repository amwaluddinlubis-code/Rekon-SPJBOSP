@props(['title' => null, 'narrow' => false, 'wide' => false, 'cardClass' => null])
@php $isAuthLogin = str_contains((string) $cardClass, 'auth-login-surface'); @endphp
<!doctype html>
<html lang="id" class="h-full">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? config('app.name', 'SPJ BOSP Web') }}</title>
    <x-theme-init />
    @vite('resources/css/app.css')
</head>

<body class="public-layout min-h-full text-[var(--ui-fg)] {{ request()->routeIs('schools.select', 'years.select') ? 'context-selector-body' : '' }}"
    style="background: var(--ui-surface-soft);">
    <x-toast-notifications />
    <main
        class="public-layout-main mx-auto flex min-h-screen items-center p-4 sm:p-8 {{ $wide ? 'max-w-6xl' : ($narrow || request()->routeIs('schools.select', 'years.select') ? 'max-w-xl' : 'max-w-3xl') }} {{ $isAuthLogin ? 'auth-login-page' : '' }} {{ request()->routeIs('schools.select', 'years.select') ? 'context-selector-page' : '' }}">
        @if ($isAuthLogin)
            {{-- Panel visual split-screen khusus halaman login (desain disetujui pengguna 2026-11-29).
                 Murni presentasi: ilustrasi SVG inline bertoken tema, tanpa aset eksternal. --}}
            <div class="auth-login-visual">
                <div class="auth-login-visual-brand">
                    <img src="{{ asset('images/logo-app-spj.png') }}" alt="" class="auth-login-visual-logo"
                        onerror="this.remove();">
                    <span>SPJ BOSP</span>
                </div>
                <div class="auth-login-visual-art" aria-hidden="true">
                    <svg viewBox="0 0 320 240" role="presentation" focusable="false">
                        <ellipse class="art-glow" cx="160" cy="128" rx="118" ry="86" />
                        <circle class="art-dot" cx="52" cy="58" r="3" />
                        <circle class="art-dot" cx="268" cy="44" r="2.5" />
                        <circle class="art-dot" cx="288" cy="104" r="3" />
                        <circle class="art-dot" cx="36" cy="120" r="2.5" />
                        <circle class="art-dot" cx="238" cy="196" r="2.5" />
                        <circle class="art-dot" cx="76" cy="206" r="2" />
                        {{-- Bendera --}}
                        <path class="art-line" d="M160 46V28" />
                        <path class="art-fill-accent" d="M160 28l15 4.5L160 37z" />
                        {{-- Atap segitiga + jendela bundar --}}
                        <path class="art-line" d="M106 72 160 46l54 26" />
                        <circle class="art-fill-soft" cx="160" cy="63" r="5" />
                        {{-- Gedung utama --}}
                        <rect class="art-line" x="116" y="72" width="88" height="94" />
                        <rect class="art-fill-soft" x="127" y="84" width="15" height="21" rx="2" />
                        <rect class="art-fill-soft" x="178" y="84" width="15" height="21" rx="2" />
                        <rect class="art-fill-soft" x="127" y="114" width="15" height="21" rx="2" />
                        <rect class="art-fill-soft" x="178" y="114" width="15" height="21" rx="2" />
                        <path class="art-line" d="M148 166v-34a12 12 0 0 1 24 0v34" />
                        {{-- Sayap kiri & kanan --}}
                        <path class="art-line" d="M86 100l30-10v76H86z" />
                        <path class="art-line" d="M234 100l-30-10v76h30z" />
                        <rect class="art-fill-soft" x="94" y="112" width="13" height="17" rx="2" />
                        <rect class="art-fill-soft" x="213" y="112" width="13" height="17" rx="2" />
                        {{-- Alas gedung --}}
                        <path class="art-line" d="M78 166h164" />
                        <path class="art-line-soft" d="M92 176h136" />
                        {{-- Tumpukan buku --}}
                        <rect class="art-line" x="34" y="188" width="56" height="13" rx="3" />
                        <path class="art-line-soft" d="M42 194.5h40" />
                        <rect class="art-line" x="41" y="175" width="46" height="13" rx="3" />
                        <path class="art-fill-accent" d="M76 175v13l-4-3.5L68 188v-13z" />
                        {{-- Kalkulator --}}
                        <rect class="art-line" x="230" y="158" width="54" height="60" rx="9" />
                        <rect class="art-fill-soft" x="238" y="166" width="38" height="12" rx="3" />
                        <rect class="art-fill-accent" x="238" y="185" width="10" height="8" rx="2" />
                        <rect class="art-fill-soft" x="252" y="185" width="10" height="8" rx="2" />
                        <rect class="art-fill-soft" x="266" y="185" width="10" height="8" rx="2" />
                        <rect class="art-fill-soft" x="238" y="198" width="10" height="8" rx="2" />
                        <rect class="art-fill-soft" x="252" y="198" width="10" height="8" rx="2" />
                        <rect class="art-fill-accent" x="266" y="198" width="10" height="8" rx="2" />
                    </svg>
                </div>
                <div class="auth-login-visual-tagline">
                    <p class="auth-login-visual-title">Kelola Dana BOS Lebih Rapi</p>
                    <p class="auth-login-visual-sub">Transparan • Akuntabel • Mudah Dilacak</p>
                </div>
            </div>
        @endif
        <section
            class="relative w-full rounded-xl border border-[var(--ui-line)] {{ $cardClass ?? (request()->routeIs('schools.select', 'years.select') ? 'context-selector-surface' : 'bg-[var(--ui-surface-base)]') }} p-5 shadow-xl sm:p-7"
            style="box-shadow: var(--profile-floating-shadow, 0 20px 45px rgb(15 23 42 / .12));">
            @if (request()->routeIs('schools.select', 'years.select'))
                <form method="POST" action="{{ route('logout') }}" class="context-logout absolute right-4 top-4 z-10">
                    @csrf
                    <x-ui.button type="submit" variant="secondary" icon="logout" aria-label="Keluar"
                        title="Keluar" class="!min-h-[var(--profile-control-height)] !w-[var(--profile-control-height)] !justify-center !p-0" />
                </form>
            @endif
            @if ($errors->any())
                <div class="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800"><b>Data
                        belum dapat diproses.</b>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            {{ $slot }}
        </section>
    </main>
    <div class="public-theme-controls fixed bottom-4 right-4 z-50 flex items-center gap-2">
        <label class="sr-only" for="public-theme-select">Tema tampilan</label>
        <select id="public-theme-select" data-theme-selector class="public-theme-select" aria-label="Tema tampilan"></select>
        <button type="button" data-theme-toggle class="public-theme-toggle" aria-label="Gunakan tema gelap"
            title="Gunakan tema gelap">
            <span data-theme-icon="sun" class="hidden" aria-hidden="true">
                <x-ui.icon name="sun" size="sm" />
            </span>
            <span data-theme-icon="moon" aria-hidden="true">
                <x-ui.icon name="moon" size="sm" />
            </span>
            <span class="sr-only">Ganti tema tampilan</span>
        </button>
    </div>
    @vite('resources/js/app.js')
    <x-ui.hint-dialog />
</body>

</html>
