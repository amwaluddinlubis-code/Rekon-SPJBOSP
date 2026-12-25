<?php

namespace App\Services\Siplah;

use App\Models\SiplahPendingSession;
use App\Models\SiplahSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pairing terbalik: helper login lebih dulu, server menitipkan sesi sebagai
 * pending dan menerbitkan kode pendek yang ditampilkan helper. Pengguna yang
 * sudah login di aplikasi memasukkan kode itu untuk mengklaim sesi menjadi
 * miliknya. Kode hanya lahir sesudah login selesai, jadi tidak kedaluwarsa
 * di tengah proses login dan tidak ada perintah berkode untuk disalin.
 */
class SiplahPendingSessionService
{
    /** Alfabet tanpa karakter ambigu (I, L, O, 0, 1) agar mudah diketik ulang. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 8;

    /**
     * Titipkan sesi hasil login helper. Kode asli hanya dikembalikan ke helper
     * untuk ditampilkan; database hanya menyimpan hash kode dan claim token.
     *
     * @param  array<int, mixed>  $cookies
     * @param  array{account_name?: ?string, account_email?: ?string}  $profile
     * @return array{code: string, claim_token: string, expires_at: Carbon}
     */
    public function create(array $cookies, array $profile = []): array
    {
        $normalizedCookies = SiplahCookiePolicy::sanitize($cookies);

        $this->purgeStale();

        $code = $this->generateCode();
        $claimToken = bin2hex(random_bytes(24));
        $expiresAt = now()->addMinutes(max(1, (int) config('spj.siplah.pending_ttl_minutes', config('spj.siplah.pairing_ttl_minutes', 10))));

        SiplahPendingSession::query()->create([
            'code_hash' => hash('sha256', $this->normalize($code)),
            'claim_token_hash' => hash('sha256', $claimToken),
            'cookies' => $normalizedCookies,
            'account_name' => $profile['account_name'] ?? null,
            'account_email' => $profile['account_email'] ?? null,
            'expires_at' => $expiresAt,
        ]);

        return ['code' => $code, 'claim_token' => $claimToken, 'expires_at' => $expiresAt];
    }

    /**
     * Status pending untuk polling helper: pending, claimed, atau expired.
     * Claim token hanya dipegang helper yang membuat pending ini.
     */
    public function status(string $claimToken): string
    {
        $pending = SiplahPendingSession::query()
            ->where('claim_token_hash', hash('sha256', trim($claimToken)))
            ->first();

        if (! $pending) {
            return 'expired';
        }

        if ($pending->isClaimed()) {
            return 'claimed';
        }

        if ($pending->isExpired()) {
            $pending->delete();

            return 'expired';
        }

        return 'pending';
    }

    /**
     * Klaim sesi pending menjadi sesi SiPLah milik pengguna aplikasi.
     * Cookie pending dihapus sesudah klaim; baris ditinggalkan berstatus
     * claimed agar polling helper tahu prosesnya selesai.
     */
    public function claim(User $user, string $code): SiplahSession
    {
        $normalized = $this->normalize($code);

        if (strlen($normalized) !== self::CODE_LENGTH) {
            throw new SiplahPairingException('Kode dari helper tidak valid atau sudah kedaluwarsa. Jalankan ulang helper untuk kode baru.');
        }

        return DB::transaction(function () use ($user, $normalized): SiplahSession {
            $pending = SiplahPendingSession::query()
                ->where('code_hash', hash('sha256', $normalized))
                ->lockForUpdate()
                ->first();

            if (! $pending || $pending->isClaimed() || $pending->isExpired() || ! is_array($pending->cookies)) {
                throw new SiplahPairingException('Kode dari helper tidak valid atau sudah kedaluwarsa. Jalankan ulang helper untuk kode baru.');
            }

            $cookies = SiplahCookiePolicy::sanitize($pending->cookies);

            $session = SiplahSession::query()->firstOrNew(['user_id' => $user->id]);
            $session->forceFill([
                'cookies' => $cookies,
                'status' => SiplahSession::STATUS_CONNECTED,
                'account_name' => $pending->account_name,
                'account_email' => $pending->account_email,
                'connected_at' => now(),
                'last_used_at' => now(),
                'last_error' => null,
            ])->save();

            $pending->forceFill([
                'cookies' => null,
                'claimed_at' => now(),
                'claimed_by' => $user->id,
            ])->save();

            return $session->refresh();
        });
    }

    private function generateCode(): string
    {
        do {
            $raw = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $raw .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code = substr($raw, 0, 4).'-'.substr($raw, 4);
        } while (SiplahPendingSession::query()->where('code_hash', hash('sha256', $raw))->exists());

        return $code;
    }

    private function purgeStale(): void
    {
        SiplahPendingSession::query()
            ->where('expires_at', '<=', now())
            ->delete();
    }

    private function normalize(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?? '';
    }
}
