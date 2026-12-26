<?php

namespace App\Services\Siplah;

use App\Models\SiplahSession;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Klien HTTP server-side untuk API pembeli SIPLah.
 *
 * Cookie jar (api_siplah_session + XSRF-TOKEN) hanya hidup di server,
 * disimpan terenkripsi pada SiplahSession dan tidak pernah dikirim ke browser.
 */
class SiplahApiClient
{
    /**
     * Origin portal SIPLah. API pembeli bersifat stateful dan mengabaikan cookie
     * sesi (HTTP 401) bila request tidak menyertakan Origin/Referer portal resmi.
     */
    private const PORTAL_ORIGIN = 'https://siplah.tokoladang.co.id';

    public function profile(SiplahSession $session): array
    {
        return $this->json($session, 'GET', $this->apiUrl('/buyer/profile'));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{orders: array<int, array<string, mixed>>, last_page: ?int, per_page: ?int}
     */
    public function ordersPage(SiplahSession $session, array $filters, int $page): array
    {
        $query = array_filter([
            'q' => $filters['q'] ?? null,
            'status' => $filters['status'] ?? null,
            'page' => $page,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $raw = $this->json($session, 'GET', $this->apiUrl('/buyer/orders'), ['query' => $query]);

        return $this->parseOrdersPage($raw);
    }

    /** @return array<string, mixed> */
    public function orderDetail(SiplahSession $session, string $orderId): array
    {
        return $this->json($session, 'GET', $this->apiUrl('/buyer/orders/'.rawurlencode($orderId).'/details'));
    }

    /**
     * @return array{body: string, content_type: string, content_disposition: ?string}
     */
    public function downloadDocument(SiplahSession $session, string $url): array
    {
        $response = $this->request($session, 'GET', $url);

        if ($response->status() !== 200) {
            throw new SiplahApiException(
                'Dokumen SIPLah tidak tersedia (HTTP '.$response->status().').',
                $response->status()
            );
        }

        $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0] ?? ''));
        $disposition = $response->header('Content-Disposition');

        return [
            'body' => $response->body(),
            'content_type' => $contentType,
            'content_disposition' => filled($disposition) ? (string) $disposition : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function json(SiplahSession $session, string $method, string $url, array $options = []): array
    {
        $response = $this->request($session, $method, $url, $options);

        if ($response->status() >= 400) {
            throw new SiplahApiException(
                'Permintaan SIPLah gagal (HTTP '.$response->status().').',
                $response->status()
            );
        }

        $decoded = json_decode($response->body(), true);

        if (! is_array($decoded)) {
            throw new SiplahApiException('Respons SIPLah tidak dapat dibaca.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function request(SiplahSession $session, string $method, string $url, array $options = [], bool $retryOn419 = true): Response
    {
        $cookies = $this->currentCookies($session);
        if ($this->cookieValue($cookies, SiplahCookiePolicy::REQUIRED_SESSION_COOKIE) === null) {
            $this->markExpired($session);
            throw new SiplahSessionExpiredException('Sesi SIPLah berakhir atau tidak valid. Hubungkan ulang akun SIPLah.');
        }

        if ($this->cookieValue($cookies, 'XSRF-TOKEN') === null) {
            $this->refreshCsrf($session);
            $cookies = $this->currentCookies($session);
        }

        $response = $this->sendRaw($cookies, $method, $url, $options);
        $this->mergeResponseCookies($session, $response);

        if ($response->status() === 419 && $retryOn419) {
            $this->refreshCsrf($session);

            return $this->request($session, $method, $url, $options, false);
        }

        $this->touch($session);

        if ($this->isSessionFailure($response)) {
            $this->markExpired($session);
            throw new SiplahSessionExpiredException('Sesi SIPLah berakhir atau tidak valid. Hubungkan ulang akun SIPLah.');
        }

        return $response;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cookies
     * @param  array<string, mixed>  $options
     */
    private function sendRaw(array $cookies, string $method, string $url, array $options = []): Response
    {
        try {
            return Http::withHeaders($this->headers($cookies))
                ->timeout(max(3, (int) config('spj.siplah.timeout', 20)))
                ->withOptions(['allow_redirects' => false])
                ->send($method, $url, $options);
        } catch (ConnectionException $exception) {
            throw new SiplahApiException(
                'Tidak dapat terhubung ke SIPLah. Periksa koneksi internet server.',
                0,
                $exception
            );
        }
    }

    private function refreshCsrf(SiplahSession $session): void
    {
        $cookies = $this->currentCookies($session);
        $headers = $this->headers($cookies, withXsrf: false);

        try {
            $response = Http::withHeaders($headers)
                ->timeout(max(3, (int) config('spj.siplah.timeout', 20)))
                ->withOptions(['allow_redirects' => false])
                ->get($this->apiUrl('/public/csrf-cookie'));
        } catch (ConnectionException $exception) {
            throw new SiplahApiException(
                'Tidak dapat terhubung ke SIPLah. Periksa koneksi internet server.',
                0,
                $exception
            );
        }

        $this->mergeResponseCookies($session, $response);

        if ($this->isSessionFailure($response)) {
            $this->markExpired($session);
            throw new SiplahSessionExpiredException('Sesi SIPLah berakhir atau tidak valid. Hubungkan ulang akun SIPLah.');
        }

        if ($response->status() >= 400) {
            throw new SiplahApiException(
                'Gagal menyegarkan token sesi SIPLah (HTTP '.$response->status().').',
                $response->status()
            );
        }
    }

    /** @param array<int, array<string, mixed>> $cookies */
    private function headers(array $cookies, bool $withXsrf = true): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            'User-Agent' => 'SPJ-BOSP-SiPLah/1.0',
            'Origin' => self::PORTAL_ORIGIN,
            'Referer' => self::PORTAL_ORIGIN.'/',
        ];

        if ($withXsrf) {
            $xsrf = $this->cookieValue($cookies, 'XSRF-TOKEN');
            if ($xsrf !== null) {
                $headers['X-XSRF-TOKEN'] = urldecode($xsrf);
            }
        }

        $headers['Cookie'] = implode('; ', array_map(
            static fn (array $cookie): string => $cookie['name'].'='.$cookie['value'],
            $cookies
        ));

        return $headers;
    }

    private function mergeResponseCookies(SiplahSession $session, Response $response): void
    {
        $setCookies = [];
        foreach ($response->headers() as $headerName => $headerValues) {
            if (strcasecmp((string) $headerName, 'Set-Cookie') === 0) {
                $setCookies = array_merge($setCookies, is_array($headerValues) ? $headerValues : [$headerValues]);
            }
        }

        if ($setCookies === []) {
            return;
        }

        $cookies = $this->currentCookies($session);
        $byName = [];
        foreach ($cookies as $index => $cookie) {
            $byName[$cookie['name']] = $index;
        }

        $changed = false;

        foreach ($setCookies as $line) {
            if (! is_string($line) || ! str_contains($line, '=')) {
                continue;
            }

            [$pair, $attributes] = array_pad(explode(';', $line, 2), 2, '');
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = trim($name);
            $value = trim($value);

            if (! SiplahCookiePolicy::isAllowedName($name) || $value === '') {
                continue;
            }

            $domain = null;
            $path = '/';
            $secure = true;
            $httpOnly = $name === SiplahCookiePolicy::REQUIRED_SESSION_COOKIE;

            foreach (explode(';', (string) $attributes) as $attribute) {
                $attribute = trim($attribute);
                if ($attribute === '') {
                    continue;
                }

                [$attrName, $attrValue] = array_pad(explode('=', $attribute, 2), 2, '');
                $attrName = strtolower(trim($attrName));

                if ($attrName === 'domain') {
                    $domain = strtolower(ltrim(trim($attrValue), '.'));
                } elseif ($attrName === 'path') {
                    $path = trim($attrValue) ?: '/';
                } elseif ($attrName === 'secure') {
                    $secure = true;
                } elseif ($attrName === 'httponly') {
                    $httpOnly = true;
                }
            }

            if ($domain !== null && ! SiplahCookiePolicy::isAllowedDomain($domain)) {
                continue;
            }

            $existingIndex = $byName[$name] ?? null;
            if ($existingIndex !== null) {
                $existing = $cookies[$existingIndex];
                if ($existing['value'] === $value) {
                    continue;
                }

                $cookies[$existingIndex] = array_merge($existing, [
                    'value' => $value,
                    'domain' => $domain ?? $existing['domain'],
                    'path' => $path,
                    'secure' => $secure,
                    'http_only' => $httpOnly,
                ]);
            } else {
                $byName[$name] = count($cookies);
                $cookies[] = [
                    'name' => $name,
                    'value' => $value,
                    'domain' => $domain,
                    'path' => $path,
                    'secure' => $secure,
                    'http_only' => $httpOnly,
                    'expires' => null,
                ];
            }

            $changed = true;
        }

        if ($changed) {
            $session->forceFill(['cookies' => array_values($cookies)]);
            if ($session->exists) {
                $session->saveQuietly();
            }
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function currentCookies(SiplahSession $session): array
    {
        $stored = is_array($session->cookies) ? $session->cookies : [];
        $cookies = [];

        foreach ($stored as $cookie) {
            if (! is_array($cookie)) {
                continue;
            }

            $name = $cookie['name'] ?? null;
            $value = $cookie['value'] ?? null;

            if (! SiplahCookiePolicy::isAllowedName($name) || ! is_string($value) || $value === '') {
                continue;
            }

            $cookies[] = [
                'name' => $name,
                'value' => $value,
                'domain' => $cookie['domain'] ?? null,
                'path' => $cookie['path'] ?? '/',
                'secure' => (bool) ($cookie['secure'] ?? true),
                'http_only' => (bool) ($cookie['http_only'] ?? ($name === SiplahCookiePolicy::REQUIRED_SESSION_COOKIE)),
                'expires' => $cookie['expires'] ?? null,
            ];
        }

        return $cookies;
    }

    /** @param array<int, array<string, mixed>> $cookies */
    private function cookieValue(array $cookies, string $name): ?string
    {
        foreach ($cookies as $cookie) {
            if ($cookie['name'] === $name && filled($cookie['value'] ?? null)) {
                return (string) $cookie['value'];
            }
        }

        return null;
    }

    private function isSessionFailure(Response $response): bool
    {
        $status = $response->status();

        return $status === 401 || $status === 419 || ($status >= 300 && $status < 400);
    }

    private function markExpired(SiplahSession $session): void
    {
        $session->forceFill([
            'status' => SiplahSession::STATUS_EXPIRED,
            'cookies' => null,
            'last_error' => 'Sesi SIPLah berakhir. Hubungkan ulang akun SIPLah.',
        ]);

        if ($session->exists) {
            $session->saveQuietly();
        }
    }

    private function touch(SiplahSession $session): void
    {
        if (! $session->exists) {
            return;
        }

        if ($session->last_used_at !== null && $session->last_used_at->gt(now()->subMinute())) {
            return;
        }

        $session->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    private function apiUrl(string $path): string
    {
        return rtrim((string) config('spj.siplah.api_base'), '/').'/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{orders: array<int, array<string, mixed>>, last_page: ?int, per_page: ?int}
     */
    private function parseOrdersPage(array $raw): array
    {
        $orders = [];
        $meta = [];

        if (array_is_list($raw)) {
            $orders = $raw;
        } elseif (isset($raw['data']) && is_array($raw['data'])) {
            $data = $raw['data'];
            if (array_is_list($data)) {
                $orders = $data;
                $meta = $raw;
            } else {
                $meta = $raw + $data;
                if (isset($data['data']) && is_array($data['data'])) {
                    $orders = $data['data'];
                }
                if (isset($data['meta']) && is_array($data['meta'])) {
                    $meta = array_merge($meta, $data['meta']);
                }
            }
            if (isset($raw['meta']) && is_array($raw['meta'])) {
                $meta = array_merge($meta, $raw['meta']);
            }
        } else {
            foreach (['orders', 'items', 'results'] as $key) {
                if (isset($raw[$key]) && is_array($raw[$key])) {
                    $orders = $raw[$key];
                    $meta = $raw;
                    break;
                }
            }
        }

        $orders = array_values(array_filter($orders, 'is_array'));
        $lastPage = $meta['last_page'] ?? null;
        $perPage = $meta['per_page'] ?? null;

        return [
            'orders' => $orders,
            'last_page' => is_numeric($lastPage) ? max(1, (int) $lastPage) : null,
            'per_page' => is_numeric($perPage) ? max(1, (int) $perPage) : null,
        ];
    }
}
