<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PasswordResetController extends Controller
{
    public function requestForm(): View|RedirectResponse
    {
        if (! User::query()->exists()) {
            return redirect()->route('setup');
        }

        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        if (! User::query()->exists()) {
            return redirect()->route('setup');
        }

        $request->validate(['email' => ['required', 'email']]);

        // Status broker tidak diteruskan ke pengguna: pesan selalu netral
        // agar tidak membocorkan apakah email terdaftar (dan apakah
        // permintaan sedang dibatasi throttle broker).
        Password::sendResetLink($request->only('email'));

        return back()->with('status', 'Jika email tersebut terdaftar, tautan untuk mengatur ulang kata sandi telah dikirim ke email tersebut. Periksa kotak masuk (dan folder spam) Anda.');
    }

    public function resetForm(Request $request, string $token): View|RedirectResponse
    {
        if (! User::query()->exists()) {
            return redirect()->route('setup');
        }

        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email'),
        ]);
    }

    public function reset(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')
                ->with('success', 'Kata sandi berhasil diubah. Silakan masuk dengan kata sandi baru Anda.');
        }

        return back()
            ->withErrors(['email' => 'Tautan atur ulang tidak valid atau sudah kedaluwarsa. Silakan minta tautan baru.'])
            ->onlyInput('email');
    }
}
