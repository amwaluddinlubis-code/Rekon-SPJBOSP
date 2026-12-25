<?php

namespace App\Http\Controllers;

use App\Models\SiplahSession;
use App\Services\Siplah\SiplahApiClient;
use App\Services\Siplah\SiplahApiException;
use App\Services\Siplah\SiplahCookiePolicy;
use App\Services\Siplah\SiplahOrderNormalizer;
use App\Services\Siplah\SiplahPairingException;
use App\Services\Siplah\SiplahPairingService;
use App\Services\Siplah\SiplahSessionExpiredException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint penerima cookie dari helper WebView2 lokal (SiplahLoginHelper).
 * Diautentikasi oleh pairing code sekali pakai; bukan route sesi pengguna.
 */
class SiplahHelperController
{
    public function store(
        Request $request,
        SiplahPairingService $pairing,
        SiplahApiClient $api
    ): JsonResponse {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'cookies' => ['required', 'array', 'min:1', 'max:8'],
            'cookies.*.name' => ['required', 'string', 'max:64'],
            'cookies.*.value' => ['required', 'string', 'max:16384'],
            'cookies.*.domain' => ['nullable', 'string', 'max:255'],
            'cookies.*.path' => ['nullable', 'string', 'max:255'],
            'cookies.*.secure' => ['nullable', 'boolean'],
            'cookies.*.http_only' => ['nullable', 'boolean'],
            'cookies.*.expires' => ['nullable', 'numeric'],
        ]);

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

        // Kandidat sesi belum tersimpan: cookie hanya dipakai untuk memverifikasi
        // bahwa pengguna benar-benar sudah login di jendela resmi SIPLah.
        $candidate = new SiplahSession;
        $candidate->forceFill([
            'user_id' => $pairingCode->user_id,
            'cookies' => $cookies,
            'status' => SiplahSession::STATUS_CONNECTED,
        ]);

        try {
            $profile = SiplahOrderNormalizer::normalizeProfile($api->profile($candidate));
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

        try {
            $pairing->consume(
                $pairingCode,
                is_array($candidate->cookies) ? $candidate->cookies : $cookies,
                $profile
            );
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
}
