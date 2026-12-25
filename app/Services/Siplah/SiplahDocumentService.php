<?php

namespace App\Services\Siplah;

use App\Models\SiplahDocument;
use App\Models\SiplahOrder;
use App\Models\SiplahSession;
use Illuminate\Support\Facades\Storage;

class SiplahDocumentService
{
    private const MIME_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const MAX_DOCUMENT_BYTES = 26_214_400; // 25 MB

    public function __construct(private readonly SiplahApiClient $api) {}

    /**
     * URL dokumen hasil konstruksi allowlist; tidak pernah menerima URL bebas dari user.
     */
    public function resolveSourceUrl(SiplahOrder $order, string $slug): ?string
    {
        if (! array_key_exists($slug, SiplahOrderNormalizer::documentCatalog())) {
            return null;
        }

        if (array_key_exists($slug, SiplahOrderNormalizer::GENERATED_DOCUMENTS)) {
            $orderNo = trim((string) $order->order_no);
            $segments = array_values(array_filter(explode('/', trim($orderNo, '/')), static fn (string $segment): bool => $segment !== ''));
            if ($segments === []) {
                return null;
            }

            $path = implode('/', array_map('rawurlencode', $segments));

            return rtrim((string) config('spj.siplah.document_base'), '/').'/document/'.$path.'/'.$slug.'?user=buyer';
        }

        $detail = is_array($order->detail) ? $order->detail : [];
        $value = data_get($detail, 'documents.'.$slug);
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '' || preg_match('/[\x00-\x1F\x7F\s]/', $value) === 1) {
            return null;
        }

        if (preg_match('#^https?://#i', $value) === 1) {
            $parts = parse_url($value);
            $allowedHosts = array_map(
                static fn (string $host): string => strtolower($host),
                (array) config('spj.siplah.allowed_document_hosts', ['api-siplah.tokoladang.co.id'])
            );

            if (! is_array($parts)
                || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
                || empty($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])
                || (isset($parts['port']) && (int) $parts['port'] !== 443)
                || ! in_array(strtolower((string) $parts['host']), $allowedHosts, true)) {
                return null;
            }

            return $value;
        }

        return rtrim((string) config('spj.siplah.document_base'), '/').'/'.ltrim($value, '/');
    }

    /**
     * @return array<int, array{slug: string, label: string, kind: string, available: bool, cached: bool}>
     */
    public function catalog(SiplahOrder $order): array
    {
        $cached = SiplahDocument::query()
            ->where('order_id', $order->id)
            ->where('status', 'CACHED')
            ->get()
            ->keyBy('slug');

        $entries = [];

        foreach (SiplahOrderNormalizer::documentCatalog() as $slug => $label) {
            $kind = array_key_exists($slug, SiplahOrderNormalizer::DETAIL_DOCUMENTS) ? 'detail' : 'generated';
            $available = $kind === 'generated' || $this->resolveSourceUrl($order, $slug) !== null;
            $document = $cached->get($slug);
            $isCached = $document !== null
                && filled($document->file_path)
                && Storage::disk('local')->exists((string) $document->file_path);

            $entries[] = [
                'slug' => $slug,
                'label' => $label,
                'kind' => $kind,
                'available' => $available,
                'cached' => $isCached,
            ];
        }

        return $entries;
    }

    public function ensureCached(SiplahOrder $order, string $slug, ?SiplahSession $session): SiplahDocument
    {
        if (! array_key_exists($slug, SiplahOrderNormalizer::documentCatalog())) {
            throw new SiplahApiException('Jenis dokumen SIPLah tidak diizinkan.', 404);
        }

        $existing = SiplahDocument::query()
            ->where('order_id', $order->id)
            ->where('slug', $slug)
            ->first();

        if ($existing !== null
            && $existing->status === 'CACHED'
            && filled($existing->file_path)
            && Storage::disk('local')->exists((string) $existing->file_path)) {
            return $existing;
        }

        $url = $this->resolveSourceUrl($order, $slug);
        if ($url === null) {
            throw new SiplahApiException('Dokumen tidak tersedia pada data pesanan ini.', 404);
        }

        if ($session === null || ! $session->isConnected()) {
            throw new SiplahSessionExpiredException('Dokumen belum tersimpan offline. Hubungkan ulang akun SiPLah untuk mengunduhnya.');
        }

        $download = $this->api->downloadDocument($session, $url);
        $body = $download['body'];
        $mime = strtolower(trim($download['content_type']));
        $extension = self::MIME_EXTENSIONS[$mime] ?? null;

        if ($extension === null
            || $body === ''
            || strlen($body) > self::MAX_DOCUMENT_BYTES
            || ! $this->bodyMatchesMime($body, $mime)) {
            throw new SiplahApiException('Dokumen SIPLah tidak dapat disimpan karena format atau ukuran tidak didukung.');
        }

        $path = 'siplah/'.$order->school_id.'/'.$order->id.'/'.$slug.'.'.$extension;
        if (! Storage::disk('local')->put($path, $body)) {
            throw new SiplahApiException('Dokumen SIPLah gagal disimpan ke penyimpanan lokal.');
        }

        return SiplahDocument::query()->updateOrCreate(
            ['order_id' => $order->id, 'slug' => $slug],
            [
                'status' => 'CACHED',
                'file_path' => $path,
                'mime_type' => $mime,
                'file_size' => strlen($body),
                'fetched_at' => now(),
            ]
        );
    }

    /**
     * Pastikan isi berkas benar-benar keluarga PDF/gambar yang diklaim upstream,
     * bukan HTML (halaman login/error) yang menyamar dengan Content-Type lain.
     */
    private function bodyMatchesMime(string $body, string $mime): bool
    {
        return match ($mime) {
            'application/pdf' => str_starts_with($body, '%PDF-'),
            'image/png' => str_starts_with($body, "\x89PNG\r\n\x1A\n"),
            'image/jpeg', 'image/jpg' => str_starts_with($body, "\xFF\xD8\xFF"),
            'image/webp' => strlen($body) >= 12
                && substr($body, 0, 4) === 'RIFF'
                && substr($body, 8, 4) === 'WEBP',
            default => false,
        };
    }

    public function downloadFilename(SiplahOrder $order, SiplahDocument $document): string
    {
        $orderNo = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $order->order_no) ?? '';
        $orderNo = trim(preg_replace('/-+/', '-', $orderNo) ?? '', '-');
        $orderNo = substr($orderNo !== '' ? $orderNo : 'pesanan-'.$order->id, 0, 100);
        $extension = pathinfo((string) $document->file_path, PATHINFO_EXTENSION) ?: 'bin';

        return 'SIPLah-'.$orderNo.'-'.$document->slug.'.'.$extension;
    }
}
