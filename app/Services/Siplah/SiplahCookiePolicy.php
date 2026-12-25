<?php

namespace App\Services\Siplah;

final class SiplahCookiePolicy
{
    /** Hanya cookie sesi SIPLah yang dibutuhkan aplikasi; cookie lain tidak pernah disimpan. */
    public const ALLOWED_NAMES = ['api_siplah_session', 'XSRF-TOKEN'];

    public const REQUIRED_SESSION_COOKIE = 'api_siplah_session';

    public static function isAllowedName(mixed $name): bool
    {
        return is_string($name) && in_array($name, self::ALLOWED_NAMES, true);
    }

    public static function isAllowedDomain(?string $domain): bool
    {
        $domain = strtolower(ltrim(trim((string) $domain), '.'));

        return $domain === 'tokoladang.co.id' || str_ends_with($domain, '.tokoladang.co.id');
    }

    /**
     * Validasi dan normalisasi cookie dari helper sebelum disimpan terenkripsi.
     *
     * @param  array<int, mixed>  $cookies
     * @return array<int, array{name:string,value:string,domain:?string,path:?string,secure:bool,http_only:bool,expires:?int}>
     */
    public static function sanitize(array $cookies): array
    {
        $normalized = [];

        foreach ($cookies as $cookie) {
            if (! is_array($cookie)) {
                throw new SiplahPairingException('Format cookie SIPLah tidak valid.');
            }

            $name = $cookie['name'] ?? null;
            $value = $cookie['value'] ?? null;
            $domain = $cookie['domain'] ?? null;

            if (! self::isAllowedName($name) || ! is_string($value) || trim($value) === '' || strlen($value) > 16384) {
                throw new SiplahPairingException('Cookie SIPLah tidak valid atau tidak diizinkan.');
            }

            if (filled($domain) && ! self::isAllowedDomain((string) $domain)) {
                throw new SiplahPairingException('Domain cookie SIPLah tidak diizinkan.');
            }

            $expires = $cookie['expires'] ?? null;
            if ($expires !== null && ! is_numeric($expires)) {
                $expires = null;
            }

            $normalized[$name] = [
                'name' => $name,
                'value' => $value,
                'domain' => filled($domain) ? strtolower((string) $domain) : null,
                'path' => filled($cookie['path'] ?? null) ? (string) $cookie['path'] : '/',
                'secure' => (bool) ($cookie['secure'] ?? true),
                'http_only' => (bool) ($cookie['http_only'] ?? ($name === self::REQUIRED_SESSION_COOKIE)),
                'expires' => $expires === null ? null : (int) $expires,
            ];
        }

        if (! isset($normalized[self::REQUIRED_SESSION_COOKIE])) {
            throw new SiplahPairingException('Cookie sesi SIPLah tidak ditemukan.');
        }

        return array_values($normalized);
    }
}
