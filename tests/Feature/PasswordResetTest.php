<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEUTRAL_MESSAGE = 'Jika email tersebut terdaftar, tautan untuk mengatur ulang kata sandi telah dikirim ke email tersebut. Periksa kotak masuk (dan folder spam) Anda.';

    public function test_login_page_links_to_forgot_password_page(): void
    {
        User::factory()->create();

        $this->get('/masuk')
            ->assertOk()
            ->assertSee(route('password.request'), false);
    }

    public function test_forgot_password_page_renders(): void
    {
        User::factory()->create();

        $this->get('/lupa-kata-sandi')
            ->assertOk()
            ->assertSee('Lupa Kata Sandi', false)
            ->assertSee(route('password.email'), false)
            ->assertSee('auth-login-card', false);
    }

    public function test_reset_link_is_sent_for_registered_email(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post('/lupa-kata-sandi', ['email' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('status', self::NEUTRAL_MESSAGE);

        Notification::assertSentTo($user, ResetPasswordNotification::class);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_unknown_email_gets_same_neutral_message_without_notification(): void
    {
        Notification::fake();
        User::factory()->create();

        $this->post('/lupa-kata-sandi', ['email' => 'tidak-terdaftar@example.com'])
            ->assertRedirect()
            ->assertSessionHas('status', self::NEUTRAL_MESSAGE);

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'tidak-terdaftar@example.com']);
    }

    public function test_reset_page_renders_with_token_and_email(): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);

        $this->get(route('password.reset', ['token' => $token, 'email' => $user->email]))
            ->assertOk()
            ->assertSee('Atur Kata Sandi Baru', false)
            ->assertSee($token, false)
            ->assertSee($user->email, false);
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        $user = User::factory()->create(['password' => Hash::make('kata-sandi-lama-123')]);
        $token = Password::createToken($user);

        $this->post('/atur-ulang-kata-sandi', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'kata-sandi-baru-456',
            'password_confirmation' => 'kata-sandi-baru-456',
        ])->assertRedirect(route('login'))
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('kata-sandi-baru-456', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        // Kata sandi baru bisa dipakai masuk; yang lama tidak.
        $this->post('/masuk', ['email' => $user->email, 'password' => 'kata-sandi-baru-456'])
            ->assertRedirect(route('schools.select'));
        $this->post('/keluar');
        $this->post('/masuk', ['email' => $user->email, 'password' => 'kata-sandi-lama-123'])
            ->assertSessionHasErrors('email');
    }

    public function test_used_token_cannot_be_reused(): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);

        $this->post('/atur-ulang-kata-sandi', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'kata-sandi-baru-456',
            'password_confirmation' => 'kata-sandi-baru-456',
        ])->assertRedirect(route('login'));

        $this->post('/atur-ulang-kata-sandi', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'kata-sandi-lain-789',
            'password_confirmation' => 'kata-sandi-lain-789',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('kata-sandi-baru-456', $user->fresh()->password));
    }

    public function test_invalid_token_does_not_change_password(): void
    {
        $user = User::factory()->create(['password' => Hash::make('kata-sandi-lama-123')]);

        $this->post('/atur-ulang-kata-sandi', [
            'token' => 'token-tidak-valid',
            'email' => $user->email,
            'password' => 'kata-sandi-baru-456',
            'password_confirmation' => 'kata-sandi-baru-456',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('kata-sandi-lama-123', $user->fresh()->password));
    }

    public function test_authenticated_user_is_redirected_from_forgot_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/lupa-kata-sandi')
            ->assertRedirect();
    }
}
