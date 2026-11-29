<x-layouts.public-tailwind title="Atur Kata Sandi Baru · SPJ BOSP" narrow cardClass="auth-login-surface">
    <div class="auth-login-card mx-auto w-full max-w-sm px-1 py-1 sm:px-2">
        <div class="auth-login-heading text-center">
            <h1 class="text-2xl font-bold text-[var(--ui-fg-strong)]" data-page-header-raw>Atur Kata Sandi Baru</h1>
            <p class="mt-2 text-sm leading-6 text-[var(--ui-fg-muted)]">Masukkan kata sandi baru untuk akun Anda
                (minimal 12 karakter).</p>
        </div>

        <form method="POST" action="{{ route('password.update') }}" class="auth-login-form mt-7 space-y-5">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">

            <x-ui.field label="Email" for="reset-email" :required="true" :error="$errors->first('email')">
                <div class="relative">
                    <span
                        class="auth-login-icon pointer-events-none absolute inset-y-0 left-0 flex w-11 items-center justify-center"
                        aria-hidden="true">
                        <x-ui.icon name="mail" size="sm" />
                    </span>
                    <x-ui.input id="reset-email" type="email" name="email" value="{{ old('email', $email) }}"
                        required autofocus autocomplete="email" />
                </div>
            </x-ui.field>

            <x-ui.field label="Kata Sandi Baru" for="reset-password" :required="true"
                :error="$errors->first('password')">
                <div class="relative" x-data="{ show: false }">
                    <span
                        class="auth-login-icon pointer-events-none absolute inset-y-0 left-0 flex w-11 items-center justify-center"
                        aria-hidden="true">
                        <x-ui.icon name="lock" size="sm" />
                    </span>
                    <x-ui.input id="reset-password" type="password" name="password" required
                        autocomplete="new-password" ::type="show ? 'text' : 'password'" />
                    <button type="button" @click="show = !show"
                        :aria-label="show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'"
                        :title="show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'"
                        class="auth-login-password-toggle absolute inset-y-0 right-0 flex w-12 items-center justify-center transition">
                        <span x-show="!show"><x-ui.icon name="eye-off" size="sm" /></span>
                        <span x-show="show" x-cloak><x-ui.icon name="eye" size="sm" /></span>
                    </button>
                </div>
            </x-ui.field>

            <x-ui.field label="Konfirmasi Kata Sandi Baru" for="reset-password-confirmation" :required="true"
                :error="$errors->first('password_confirmation')">
                <div class="relative" x-data="{ show: false }">
                    <span
                        class="auth-login-icon pointer-events-none absolute inset-y-0 left-0 flex w-11 items-center justify-center"
                        aria-hidden="true">
                        <x-ui.icon name="lock" size="sm" />
                    </span>
                    <x-ui.input id="reset-password-confirmation" type="password" name="password_confirmation"
                        required autocomplete="new-password" ::type="show ? 'text' : 'password'" />
                    <button type="button" @click="show = !show"
                        :aria-label="show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'"
                        :title="show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'"
                        class="auth-login-password-toggle absolute inset-y-0 right-0 flex w-12 items-center justify-center transition">
                        <span x-show="!show"><x-ui.icon name="eye-off" size="sm" /></span>
                        <span x-show="show" x-cloak><x-ui.icon name="eye" size="sm" /></span>
                    </button>
                </div>
            </x-ui.field>

            <x-ui.button type="submit" class="auth-login-submit w-full">Atur Ulang Kata Sandi</x-ui.button>
        </form>

        <p class="mt-5 text-center text-sm">
            <a href="{{ route('login') }}" class="auth-login-forgot font-medium hover:underline">Kembali masuk</a>
        </p>
    </div>
</x-layouts.public-tailwind>
