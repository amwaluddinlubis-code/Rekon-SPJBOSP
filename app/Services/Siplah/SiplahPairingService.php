<?php

namespace App\Services\Siplah;

use App\Models\SiplahPairingCode;
use App\Models\SiplahSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SiplahPairingService
{
    /**
     * Buat kode penghubung sekali pakai. Kode asli hanya dikembalikan ke
     * pemanggil (flash sekali tampil); database hanya menyimpan hash SHA-256.
     *
     * @return array{code: string, expires_at: Carbon}
     */
    public function create(User $user): array
    {
        SiplahPairingCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->delete();

        $raw = strtoupper(bin2hex(random_bytes(6)));
        $code = implode('-', str_split($raw, 4));
        $expiresAt = now()->addMinutes(max(1, (int) config('spj.siplah.pairing_ttl_minutes', 10)));

        SiplahPairingCode::query()->create([
            'user_id' => $user->id,
            'code_hash' => hash('sha256', $this->normalize($code)),
            'expires_at' => $expiresAt,
        ]);

        return ['code' => $code, 'expires_at' => $expiresAt];
    }

    public function findValid(string $code): SiplahPairingCode
    {
        $normalized = $this->normalize($code);
        if (strlen($normalized) < 8) {
            throw new SiplahPairingException('Kode penghubung tidak valid atau sudah kedaluwarsa.');
        }

        $pairing = SiplahPairingCode::query()
            ->where('code_hash', hash('sha256', $normalized))
            ->first();

        if (! $pairing || $pairing->consumed_at !== null || $pairing->expires_at === null || $pairing->expires_at->isPast()) {
            throw new SiplahPairingException('Kode penghubung tidak valid atau sudah kedaluwarsa.');
        }

        return $pairing;
    }

    /**
     * @param  array<int, mixed>  $cookies
     * @param  array{account_name?: ?string, account_email?: ?string}  $profile
     */
    public function consume(SiplahPairingCode $pairing, array $cookies, array $profile = []): SiplahSession
    {
        $normalizedCookies = SiplahCookiePolicy::sanitize($cookies);

        return DB::transaction(function () use ($pairing, $normalizedCookies, $profile): SiplahSession {
            $affected = SiplahPairingCode::query()
                ->whereKey($pairing->id)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->update(['consumed_at' => now(), 'updated_at' => now()]);

            if ($affected === 0) {
                throw new SiplahPairingException('Kode penghubung tidak valid atau sudah kedaluwarsa.');
            }

            $session = SiplahSession::query()->firstOrNew(['user_id' => $pairing->user_id]);
            $session->forceFill([
                'cookies' => $normalizedCookies,
                'status' => SiplahSession::STATUS_CONNECTED,
                'account_name' => $profile['account_name'] ?? null,
                'account_email' => $profile['account_email'] ?? null,
                'connected_at' => now(),
                'last_used_at' => now(),
                'last_error' => null,
            ])->save();

            return $session->refresh();
        });
    }

    private function normalize(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?? '';
    }
}
