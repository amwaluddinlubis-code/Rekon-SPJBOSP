<?php

namespace App\Http\Controllers;

use App\Models\SiplahSession;
use App\Services\Siplah\SiplahApiClient;
use App\Services\Siplah\SiplahApiException;
use App\Services\Siplah\SiplahCookiePolicy;
use App\Services\Siplah\SiplahOrderNormalizer;
use App\Services\Siplah\SiplahPairingException;
use App\Services\Siplah\SiplahPairingService;
use App\Services\Siplah\SiplahPendingSessionService;
use App\Services\Siplah\SiplahSessionExpiredException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint penerima cookie dari helper WebView2 lokal (SiplahLoginHelper).
 * Dua jalan masuk: pairing code dari aplikasi (store) dan pairing terbalik
 * (pending: helper login dulu, pengguna mengklaim kode dari aplikasi).
 * Keduanya bukan route sesi pengguna; cookie tidak pernah dikembalikan.
 */
class SiplahHelperController
{
    public function store(
        Request $request,
        SiplahPairingService $pairing,
        SiplahApiClient $api
    ): JsonResponse {
        $data = $this->validateCookies($request, withCode: true);

        try {
            $pairingCode = $pairing->findValid($data['code']);
            $cookies = SiplahCookiePolicy::sanitize($data['cookies']);
        } catch (SiplahPairingException $exception) {
            return response()->json([
                'ok' => false,
                'status' => 'invalid_code',
                'message' => $exception->getMessage(),
            ], 422);
        }

        $profile = $this->verifyProfile($api, $cookies, $pairingCode->user_id);
        if ($profile instanceof JsonResponse) {
            return $profile;
        }

        try {
            $pairing->consume($pairingCode, $cookies, $profile);
        } catch (SiplahPairingException $exception) {
            return response()->json([
                'ok' => false,
                'status' => 'invalid_code',
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'status' => 'connected',
            'message' => 'Akun SiPLah berhasil terhubung.',
        ]);
    }

    /**
     * Pairing terbalik: helper yang sudah login menitipkan sesi dan menerima
     * kode pendek untuk ditampilkan. Sesi baru menjadi milik pengguna aplikasi
     * sesudah kode itu diklaim dari halaman Integrasi SiPLah.
     */
    public function pending(
        Request $request,
        SiplahPendingSessionService $pendingSessions,
        SiplahApiClient $api
    ): JsonResponse {
        $data = $this->validateCookies($request, withCode: false);

        try {
            $cookies = SiplahCookiePolicy::sanitize($data['cookies']);
        } catch (SiplahPairingException $exception) {
            return response()->json([
                'ok' => false,
                'status' => 'invalid_cookie',
                'message' => $exception->getMessage(),
            ], 422);
        }

        $profile = $this->verifyProfile($api, $cookies, 0);
        if ($profile instanceof JsonResponse) {
            return $profile;
        }

        $pending = $pendingSessions->create($cookies, $profile);

        return response()->json([
            'ok' => true,
            'status' => 'pending',
            'code' => $pending['code'],
            'claim_token' => $pending['claim_token'],
            'expires_at' => $pending['expires_at']->toIso8601String(),
            'message' => 'Masukkan kode ini di halaman Integrasi SiPLah untuk menghubungkan akun.',
        ]);
    }

    /** Polling helper menunggu kodenya diklaim dari aplikasi. */
    public function pendingStatus(
        Request $request,
        SiplahPendingSessionService $pendingSessions
    ): JsonResponse {
        $data = $request->validate([
            'claim_token' => ['required', 'string', 'max:128'],
        ]);

        return response()->json([
            'ok' => true,
            'status' => $pendingSessions->status($data['claim_token']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCookies(Request $request, bool $withCode): array
    {
        return $request->validate([
            ...($withCode ? ['code' => ['required', 'string', 'max:64']] : []),
            'cookies' => ['required', 'array', 'min:1', 'max:8'],
            'cookies.*.name' => ['required', 'string', 'max:64'],
            'cookies.*.value' => ['required', 'string', 'max:16384'],
            'cookies.*.domain' => ['nullable', 'string', 'max:255'],
            'cookies.*.path' => ['nullable', 'string', 'max:255'],
            'cookies.*.secure' => ['nullable', 'boolean'],
            'cookies.*.http_only' => ['nullable', 'boolean'],
            'cookies.*.expires' => ['nullable', 'numeric'],
        ]);
    }

    /**
     * Kandidat sesi belum tersimpan: cookie hanya dipakai untuk memverifikasi
     * bahwa pengguna benar-benar sudah login di jendela resmi SIPLah.
     *
     * @param  array<int, mixed>  $cookies
     * @return array{account_name?: ?string, account_email?: ?string}|JsonResponse
     */
    private function verifyProfile(SiplahApiClient $api, array $cookies, int $userId): array|JsonResponse
    {
        $candidate = new SiplahSession;
        $candidate->forceFill([
            'user_id' => $userId,
            'cookies' => $cookies,
            'status' => SiplahSession::STATUS_CONNECTED,
        ]);

        try {
            return SiplahOrderNormalizer::normalizeProfile($api->profile($candidate));
        } catch (SiplahSessionExpiredException) {
            return response()->json([
                'ok' => false,
                'status' => 'not_authenticated',
                'message' => 'Belum masuk ke SIPLah. Selesaikan login di jendela resmi SIPLah.',
            ], 409);
        } catch (SiplahApiException) {
            return response()->json([
                'ok' => false,
                'status' => 'upstream_error',
                'message' => 'SIPLah belum dapat diverifikasi. Coba lagi.',
            ], 502);
        }
    }
}
