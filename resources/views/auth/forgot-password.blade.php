<x-layouts.public-tailwind title="Lupa Kata Sandi · SPJ BOSP" narrow cardClass="auth-login-surface">
    <div class="auth-login-card mx-auto w-full max-w-sm px-1 py-1 sm:px-2">
        <div class="auth-login-heading text-center">
            <h1 class="text-2xl font-bold text-[var(--ui-fg-strong)]" data-page-header-raw>Lupa Kata Sandi</h1>
            <p class="mt-2 text-sm leading-6 text-[var(--ui-fg-muted)]">Masukkan email akun Anda. Kami akan mengirim
                tautan untuk mengatur ulang kata sandi.</p>
        </div>

        @if (session('status'))
            <div class="auth-login-status mt-5" role="status">{{ session('status') }}</div>
        @endif

        <form method="POST" action="{{ route('password.email') }}" class="auth-login-form mt-7 space-y-5">
            @csrf
            <x-ui.field label="Email" for="forgot-email" :required="true" :error="$errors->first('email')">
                <div class="relative">
                    <span
                        class="auth-login-icon pointer-events-none absolute inset-y-0 left-0 flex w-11 items-center justify-center"
                        aria-hidden="true">
                        <x-ui.icon name="mail" size="sm" />
                    </span>
                    <x-ui.input id="forgot-email" type="email" name="email" value="{{ old('email') }}" required
                        autofocus autocomplete="email" />
                </div>
            </x-ui.field>

            <x-ui.button type="submit" class="auth-login-submit w-full">Kirim Tautan Atur Ulang</x-ui.button>
        </form>

        <p class="mt-5 text-center text-sm">
            <a href="{{ route('login') }}" class="auth-login-forgot font-medium hover:underline">Kembali masuk</a>
        </p>
    </div>
</x-layouts.public-tailwind>
