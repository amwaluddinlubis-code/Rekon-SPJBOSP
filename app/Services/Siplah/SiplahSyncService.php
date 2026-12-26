<?php

namespace App\Services\Siplah;

use App\Models\SiplahDocument;
use App\Models\SiplahOrder;
use App\Models\SiplahSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SiplahSyncService
{
    public function __construct(private readonly SiplahApiClient $api) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{orders: int, pages: int, detail_filled: int, detail_failed: int, detail_remaining: int}
     */
    public function pull(int $schoolId, int $userId, SiplahSession $session, array $filters = []): array
    {
        if (! $session->isConnected()) {
            throw new SiplahSessionExpiredException('Akun SiPLah belum terhubung. Hubungkan ulang akun SIPLah terlebih dahulu.');
        }

        $maxPages = max(1, (int) config('spj.siplah.max_pull_pages', 10));
        $pulled = 0;
        $pages = 0;
        $missingMerchant = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $pageData = $this->api->ordersPage($session, $filters, $page);
            $rawOrders = $pageData['orders'];
            $pages++;

            if ($rawOrders === []) {
                break;
            }

            foreach ($rawOrders as $raw) {
                $normalized = SiplahOrderNormalizer::normalizeListOrder($raw);
                if ($normalized === null) {
                    continue;
                }

                $order = SiplahOrder::query()->firstOrNew([
                    'school_id' => $schoolId,
                    'siplah_order_id' => $normalized['siplah_order_id'],
                ]);

                $attributes = [
                    'user_id' => $userId,
                    'order_no' => $normalized['order_no'],
                    'total_price' => $normalized['total_price'],
                    'tax_price' => $normalized['tax_price'],
                    'shipping_cost' => $normalized['shipping_cost'],
                    'summary' => $normalized['summary'],
                    'last_synced_at' => now(),
                ];

                foreach ([
                    'order_date',
                    'status_key',
                    'status_label',
                    'merchant_name',
                    'merchant_address',
                    'merchant_npwp',
                    'marketplace_name',
                ] as $field) {
                    if (filled($normalized[$field] ?? null)) {
                        $attributes[$field] = $normalized[$field];
                    }
                }

                $order->forceFill($attributes)->save();
                $pulled++;

                if (blank($order->merchant_name)) {
                    $missingMerchant[$order->id] = $order;
                }
            }

            $lastPage = $pageData['last_page'];
            if ($lastPage !== null) {
                if ($page >= $lastPage) {
                    break;
                }

                continue;
            }

            $perPage = $pageData['per_page'] ?? 10;
            if (count($rawOrders) < $perPage) {
                break;
            }
        }

        // Respons daftar SiPLah nyata sering tidak menyertakan merchant;
        // nama penyedia baru ada di detail pesanan. Lengkapi pesanan yang
        // penyedianya masih kosong lewat detail, terbatas dan toleran gagal:
        // satu detail gagal tidak menggagalkan penarikan daftar yang berhasil.
        $detailFilled = 0;
        $detailFailed = 0;
        $detailLimit = max(0, (int) config('spj.siplah.detail_fill_limit', 200));

        $detailDelayMs = max(0, (int) config('spj.siplah.detail_fill_delay_ms', 250));
        $firstDetail = true;
        // Anggaran waktu pelengkapan: tarikan besar (mis. sesudah data
        // lokal dihapus) tidak boleh menabrak batas eksekusi PHP.
        // Sisanya dilengkapi pada tarikan berikutnya.
        $detailDeadline = microtime(true) + max(0, (int) config('spj.siplah.detail_fill_budget_seconds', 18));
        $detailRemaining = 0;

        $detailQueue = array_slice($missingMerchant, 0, $detailLimit, true);

        $queuePosition = 0;

        foreach ($detailQueue as $order) {
            if (microtime(true) >= $detailDeadline) {
                $detailRemaining = count($detailQueue) - $queuePosition;
                break;
            }
            $queuePosition++;
            // Jeda antarpermintaan detail: tarikan besar yang menembak
            // detail beruntun tanpa jeda memicu penolakan 403 upstream.
            if (! $firstDetail && $detailDelayMs > 0) {
                usleep($detailDelayMs * 1000);
            }
            $firstDetail = false;

            try {
                $refreshed = $this->refreshDetail($order, $session);
                if (filled($refreshed->merchant_name)) {
                    $detailFilled++;
                } else {
                    $detailFailed++;
                }
            } catch (SiplahSessionExpiredException) {
                $detailFailed++;
                break;
            } catch (SiplahApiException $exception) {
                $detailFailed++;

                // 403/429 berarti upstream menolak laju permintaan;
                // berhenti melengkapi sisanya daripada memperparah
                // penolakan. Penarikan berikutnya melanjutkan yang
                // masih kosong.
                if (in_array($exception->upstreamStatus(), [403, 429], true)) {
                    break;
                }
            }
        }

        return [
            'orders' => $pulled,
            'pages' => $pages,
            'detail_filled' => $detailFilled,
            'detail_failed' => $detailFailed,
            'detail_remaining' => $detailRemaining,
        ];
    }

    public function refreshDetail(SiplahOrder $order, SiplahSession $session): SiplahOrder
    {
        if (! $session->isConnected()) {
            throw new SiplahSessionExpiredException('Akun SiPLah belum terhubung. Hubungkan ulang akun SIPLah terlebih dahulu.');
        }

        $raw = $this->api->orderDetail($session, $order->siplah_order_id);
        $detail = SiplahOrderNormalizer::normalizeDetail($raw);

        $attributes = [
            'detail' => $detail,
            'detail_synced_at' => now(),
        ];

        foreach ([
            'order_no' => $detail['order_no'] ?? null,
            'order_date' => $detail['order_date'] ?? null,
            'status_key' => $detail['status_key'] ?? null,
            'status_label' => $detail['status_label'] ?? null,
            'marketplace_name' => $detail['marketplace_name'] ?? null,
            'merchant_name' => data_get($detail, 'merchant.name'),
            'merchant_address' => data_get($detail, 'merchant.address'),
            'merchant_npwp' => data_get($detail, 'merchant.npwp'),
            'total_price' => $detail['total_price'] ?? null,
            'tax_price' => $detail['tax_price'] ?? null,
            'shipping_cost' => $detail['shipping_cost'] ?? null,
        ] as $field => $value) {
            if (filled($value)) {
                $attributes[$field] = $value;
            }
        }

        $order->forceFill($attributes)->save();

        return $order->refresh();
    }

    /**
     * Hapus salinan lokal hasil tarikan SiPLah untuk satu sekolah:
     * pesanan beserta dokumen ter-cache (baris + berkas). Pesanan yang
     * sudah tertaut ke transaksi SPJ TIDAK dihapus agar overlay
     * transaksi tidak kehilangan sumbernya; jumlahnya dilaporkan.
     * Koneksi akun SiPLah tidak disentuh.
     *
     * @return array{deleted_orders: int, deleted_documents: int, skipped_linked: int}
     */
    public function deletePulledData(int $schoolId): array
    {
        $orders = SiplahOrder::query()
            ->where('school_id', $schoolId)
            ->whereNull('linked_transaction_id')
            ->get();
        $skippedLinked = SiplahOrder::query()
            ->where('school_id', $schoolId)
            ->whereNotNull('linked_transaction_id')
            ->count();

        $deletedDocuments = 0;

        DB::transaction(function () use ($orders, &$deletedDocuments): void {
            foreach ($orders as $order) {
                $deletedDocuments += $this->deleteOrderDocuments($order);
                $order->delete();
            }
        });

        return [
            'deleted_orders' => $orders->count(),
            'deleted_documents' => $deletedDocuments,
            'skipped_linked' => $skippedLinked,
        ];
    }

    /**
     * Hapus satu pesanan hasil tarikan beserta dokumen ter-cache-nya.
     * Mengembalikan false bila pesanan sudah tertaut ke transaksi.
     */
    public function deletePulledOrder(SiplahOrder $order): bool
    {
        if ($order->linked_transaction_id !== null) {
            return false;
        }

        DB::transaction(function () use ($order): void {
            $this->deleteOrderDocuments($order);
            $order->delete();
        });

        return true;
    }

    private function deleteOrderDocuments(SiplahOrder $order): int
    {
        $documents = SiplahDocument::query()->where('order_id', $order->id)->get();

        foreach ($documents as $document) {
            if (filled($document->file_path)) {
                Storage::disk('local')->delete((string) $document->file_path);
            }
            $document->delete();
        }

        return $documents->count();
    }
}
