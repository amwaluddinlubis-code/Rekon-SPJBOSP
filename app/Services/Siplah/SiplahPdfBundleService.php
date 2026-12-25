<?php

namespace App\Services\Siplah;

use App\Models\SiplahOrder;
use App\Models\SiplahSession;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Throwable;

/**
 * Menggabungkan dokumen PDF utama pesanan SIPLah menjadi satu berkas paket.
 *
 * Dokumen diambil dari cache privat lebih dulu; bila sesi pengguna masih
 * terhubung, dokumen yang belum tersimpan diambil lewat SiplahDocumentService
 * yang tetap tunduk pada allowlist URL dan validasi MIME/magic bytes.
 */
class SiplahPdfBundleService
{
    /** Urutan dokumen dalam paket PDF gabungan. @var array<string, string> */
    public const PACKAGE_DOCUMENTS = [
        'kuitansi' => 'Kuitansi',
        'invoice' => 'Invoice',
        'bast' => 'BAST',
        'bast-image' => 'Gambar BAST',
        'shp' => 'Surat Hasil Pemeriksaan',
        'po' => 'Surat Pesanan',
    ];

    private const MAX_BUNDLE_BYTES = 52_428_800; // 50 MB

    public function __construct(private readonly SiplahDocumentService $documents) {}

    /**
     * @return array{
     *     contents: ?string,
     *     included: array<int, array{slug: string, label: string, pages: int}>,
     *     skipped: array<int, array{slug: string, label: string, reason: string}>,
     *     pages: int,
     *     filename: string
     * }
     */
    public function build(SiplahOrder $order, ?SiplahSession $session): array
    {
        $pdf = new Fpdi;
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);

        $included = [];
        $skipped = [];
        $pageTotal = 0;
        $byteTotal = 0;
        $sessionExpired = false;

        foreach (self::PACKAGE_DOCUMENTS as $slug => $label) {
            $activeSession = (! $sessionExpired && $session !== null && $session->isConnected()) ? $session : null;

            try {
                $document = $this->documents->ensureCached($order, $slug, $activeSession);
            } catch (SiplahSessionExpiredException) {
                $sessionExpired = true;
                $skipped[] = [
                    'slug' => $slug,
                    'label' => $label,
                    'reason' => 'belum tersimpan offline dan sesi SIPLah tidak terhubung',
                ];

                continue;
            } catch (SiplahApiException $exception) {
                $skipped[] = [
                    'slug' => $slug,
                    'label' => $label,
                    'reason' => 'gagal diambil dari SIPLah: '.$exception->getMessage(),
                ];

                continue;
            }

            if (strtolower(trim((string) $document->mime_type)) !== 'application/pdf') {
                $skipped[] = ['slug' => $slug, 'label' => $label, 'reason' => 'dokumen bukan PDF'];

                continue;
            }

            $filePath = (string) $document->file_path;
            if ($filePath === '' || ! Storage::disk('local')->exists($filePath)) {
                $skipped[] = ['slug' => $slug, 'label' => $label, 'reason' => 'berkas lokal tidak ditemukan'];

                continue;
            }

            $fileSize = (int) Storage::disk('local')->size($filePath);
            if ($fileSize <= 0) {
                $skipped[] = ['slug' => $slug, 'label' => $label, 'reason' => 'berkas kosong'];

                continue;
            }
            if ($byteTotal + $fileSize > self::MAX_BUNDLE_BYTES) {
                $skipped[] = ['slug' => $slug, 'label' => $label, 'reason' => 'melebihi batas ukuran paket 50 MB'];

                continue;
            }

            $absolutePath = Storage::disk('local')->path($filePath);
            $addedPages = 0;

            try {
                $pageCount = $pdf->setSourceFile($absolutePath);
                for ($page = 1; $page <= $pageCount; $page++) {
                    $templateId = $pdf->importPage($page);
                    $size = $pdf->getTemplateSize($templateId);
                    if (! is_array($size) || $size['width'] <= 0 || $size['height'] <= 0) {
                        throw new SiplahApiException('Ukuran halaman PDF tidak valid.');
                    }

                    $orientation = $size['width'] > $size['height'] ? 'L' : 'P';
                    $pdf->AddPage($orientation, [$size['width'], $size['height']]);
                    $pdf->useTemplate($templateId, 0, 0, $size['width'], $size['height']);
                    $addedPages++;
                }

                if ($addedPages === 0) {
                    $skipped[] = ['slug' => $slug, 'label' => $label, 'reason' => 'PDF tidak memiliki halaman'];

                    continue;
                }
            } catch (Throwable) {
                $skipped[] = ['slug' => $slug, 'label' => $label, 'reason' => 'PDF tidak dapat dibaca'];

                continue;
            }

            $included[] = ['slug' => $slug, 'label' => $label, 'pages' => $addedPages];
            $pageTotal += $addedPages;
            $byteTotal += $fileSize;
        }

        $contents = null;
        if ($included !== []) {
            try {
                $output = $pdf->Output('S');
            } catch (Throwable) {
                throw new SiplahApiException('Paket PDF SIPLah gagal disusun.');
            }

            if (! is_string($output) || ! str_starts_with($output, '%PDF-')) {
                throw new SiplahApiException('Paket PDF SIPLah gagal disusun.');
            }

            $contents = $output;
        }

        return [
            'contents' => $contents,
            'included' => $included,
            'skipped' => $skipped,
            'pages' => $pageTotal,
            'filename' => $this->filename($order),
        ];
    }

    public function filename(SiplahOrder $order): string
    {
        $orderNo = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $order->order_no) ?? '';
        $orderNo = trim(preg_replace('/-+/', '-', $orderNo) ?? '', '-');
        $orderNo = substr($orderNo !== '' ? $orderNo : 'pesanan-'.$order->id, 0, 100);

        return 'SIPLah-'.$orderNo.'-paket-dokumen.pdf';
    }
}
