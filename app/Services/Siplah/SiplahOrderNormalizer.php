<?php

namespace App\Services\Siplah;

use Illuminate\Support\Carbon;

/**
 * Normalisasi payload SIPLah (list/detail/profil) menjadi struktur lokal yang stabil.
 * Semua metode murni; tidak melakukan request atau menyentuh database.
 */
final class SiplahOrderNormalizer
{
    public const STATUS_LABELS = [
        'nego' => 'Dalam Proses Negosiasi',
        'ready' => 'Menunggu diproses Penjual',
        'canceled' => 'Pesanan Dibatalkan',
        'processed' => 'Sedang diproses',
        'rejected' => 'Pesanan Ditolak',
        'updating' => 'Perubahan Menunggu diproses',
        'canceling' => 'Pembatalan sedang diproses',
        'canceling_approved' => 'Pembatalan disetujui',
        'proposed' => 'Menunggu dikirim',
        'delivery_cost' => 'Dikirim Penjual',
        'pickup' => 'Proses Pengiriman',
        'delivery' => 'Proses Pengiriman',
        'onroad' => 'Dalam Perjalanan',
        'delivered' => 'Pesanan Terkirim',
        'complained' => 'Transaksi dikomplain',
        'complaint_closed' => 'Komplain Selesai',
        'returning' => 'Pengajuan Tolak Rampung',
        'returned' => 'Pesanan dibatalkan (Tolak Rampung)',
        'bast_created' => 'BAST dibuat',
        'received' => 'Barang diterima',
        'bast_generated' => 'Dokumen BAST dibuat',
        'closing' => 'Pengajuan Penyelesaian Transaksi',
        'paid' => 'Dibayar',
        'payment_problem' => 'Pembayaran Bermasalah',
        'payment_verified' => 'Pembayaran diverifikasi',
        'payment_forwarded' => 'Pembayaran diteruskan',
        'order_rated' => 'Pesanan Selesai',
        'closed' => 'Ditutup Admin',
    ];

    /** Dokumen yang dibentuk SIPLah dari nomor pesanan (allowlist slug). */
    public const GENERATED_DOCUMENTS = [
        'nego' => 'Dokumen Hasil Negosiasi',
        'draft-po' => 'Draf Surat Pesanan (SP)',
        'po' => 'Surat Pesanan (SP)',
        'compare' => 'Dokumen Perbandingan',
        'bast' => 'Dokumen BAST',
        'bast-image' => 'Gambar BAST',
        'shp' => 'Surat Hasil Pemeriksaan',
        'proforma-invoice' => 'Proforma Invoice',
        'invoice' => 'Invoice',
        'kuitansi' => 'Kuitansi',
        'close' => 'Dokumen Penyelesaian Transaksi',
    ];

    /** Dokumen unggahan yang URL-nya berasal dari detail pesanan (tetap allowlist). */
    public const DETAIL_DOCUMENTS = [
        'bast-upload' => 'Unggahan BAST',
        'payment-proof' => 'Bukti Pembayaran',
        'tax-invoice' => 'Faktur Pajak',
    ];

    /** @return array<string, string> */
    public static function documentCatalog(): array
    {
        return self::GENERATED_DOCUMENTS + self::DETAIL_DOCUMENTS;
    }

    /** @return array<string, string> */
    public static function statusOptions(): array
    {
        return self::STATUS_LABELS;
    }

    public static function labelForStatus(?string $statusKey): ?string
    {
        $key = strtolower(trim((string) $statusKey));
        if ($key === '') {
            return null;
        }

        return self::STATUS_LABELS[$key] ?? ucwords(str_replace(['_', '-'], ' ', $key));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    public static function normalizeListOrder(array $raw): ?array
    {
        $id = self::text($raw['id'] ?? $raw['order_id'] ?? null);
        if ($id === null) {
            return null;
        }

        $orderNo = self::firstText($raw, ['order_no', 'order_number', 'no_order', 'orderNo']);
        if ($orderNo === null) {
            return null;
        }

        $statusKey = self::text($raw['purchase_status'] ?? $raw['status'] ?? null);
        $statusKey = $statusKey !== null ? strtolower($statusKey) : null;

        return [
            'siplah_order_id' => $id,
            'order_no' => $orderNo,
            'order_date' => self::dateOnly($raw['order_date'] ?? $raw['tanggal_order'] ?? null),
            'status_key' => $statusKey,
            'status_label' => self::labelForStatus($statusKey),
            'merchant_name' => self::merchantName($raw),
            'merchant_address' => self::merchantAddress($raw),
            'merchant_npwp' => self::merchantNpwp($raw),
            'marketplace_name' => self::marketplaceName($raw),
            'total_price' => self::money($raw['total_price'] ?? $raw['gross_amount'] ?? null) ?? 0.0,
            'tax_price' => self::money($raw['tax_price'] ?? $raw['total_tax'] ?? null) ?? 0.0,
            'shipping_cost' => self::money($raw['shipping_cost'] ?? $raw['shipping_price'] ?? null) ?? 0.0,
            'summary' => $raw,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function normalizeDetail(array $payload): array
    {
        $raw = self::unwrapDetail($payload);

        $statusKey = self::text($raw['purchase_status'] ?? $raw['status'] ?? null);
        $statusKey = $statusKey !== null ? strtolower($statusKey) : null;

        $items = [];
        $rawItems = $raw['customer_order_items'] ?? $raw['order_items'] ?? $raw['items'] ?? [];
        if (is_array($rawItems)) {
            foreach ($rawItems as $rawItem) {
                if (is_array($rawItem)) {
                    $items[] = self::normalizeDetailItem($rawItem);
                }
            }
        }

        return [
            'siplah_order_id' => self::text($raw['id'] ?? $raw['order_id'] ?? null),
            'order_no' => self::firstText($raw, ['order_no', 'order_number', 'no_order']),
            'order_date' => self::dateOnly($raw['order_date'] ?? $raw['tanggal_order'] ?? null),
            'status_key' => $statusKey,
            'status_label' => self::labelForStatus($statusKey),
            'total_price' => self::money($raw['total_price'] ?? $raw['gross_amount'] ?? null),
            'tax_price' => self::money($raw['tax_price'] ?? $raw['total_tax'] ?? null),
            'shipping_cost' => self::money($raw['shipping_cost'] ?? $raw['shipping_price'] ?? null),
            'marketplace_name' => self::marketplaceName($raw),
            'merchant' => [
                'name' => self::merchantName($raw),
                'address' => self::merchantAddress($raw),
                'npwp' => self::merchantNpwp($raw),
                'owner' => self::merchantOwner($raw),
            ],
            'invoice_number' => self::firstText($raw, ['invoice_number', 'invoice_no', 'no_invoice', 'nomor_invoice']),
            'invoice_date' => self::dateOnly($raw['invoice_date'] ?? $raw['tanggal_invoice'] ?? null),
            'invoice_status' => self::firstText($raw, ['invoice_status', 'status_invoice']),
            'payment_reference' => self::firstText($raw, ['payment_reference', 'payment_ref', 'reference_number', 'no_referensi']),
            'payment_date' => self::dateTime($raw['payment_date'] ?? $raw['paid_at'] ?? $raw['tanggal_bayar'] ?? null),
            'is_dq_passed' => self::nullableBool($raw['is_dq_passed'] ?? $raw['dq_passed'] ?? null),
            'items' => $items,
            'documents' => [
                'bast-upload' => self::text($raw['invoice_file'] ?? $raw['bast_upload_file'] ?? null),
                'payment-proof' => self::text($raw['paymentFile'] ?? $raw['payment_file'] ?? null),
                'tax-invoice' => self::text($raw['tax_invoice_file'] ?? $raw['tax_invoice'] ?? null),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function normalizeDetailItem(array $item): array
    {
        $product = is_array($item['product_info'] ?? null) ? $item['product_info'] : [];
        $bast = is_array($item['bast'] ?? null) ? $item['bast'] : null;

        $name = self::firstText($product, ['name', 'product_name'])
            ?? self::firstText($item, ['product_name', 'item_name', 'name']);
        if ($name === null && is_array($item['product'] ?? null)) {
            $name = self::firstText($item['product'], ['name', 'product_name']);
        }

        $receivedQuantity = null;
        if ($bast !== null && array_key_exists('quantity', $bast)) {
            $receivedQuantity = self::money($bast['quantity']);
        }
        $receivedQuantity ??= self::money($item['quantity_received'] ?? $item['received_quantity'] ?? null);

        $id = self::text($item['id'] ?? $item['item_id'] ?? null);

        return [
            'upstream_item_id' => $id,
            'name' => $name,
            'quantity' => self::money($item['quantity'] ?? $item['qty'] ?? null),
            'received_quantity' => $receivedQuantity,
            'unit_price' => self::money($item['unit_item_price'] ?? $item['unit_price'] ?? $item['price'] ?? null),
            'tax_price' => self::money($item['tax_price'] ?? null),
            'mpid' => self::firstText($item, ['mpid', 'item_mpid', 'product_mpid'])
                ?? self::firstText($product, ['mpid', 'product_mpid']),
            'dpp' => self::money($item['unit_item_dpp'] ?? $item['unit_dpp'] ?? null),
            'ppn' => self::money($item['unit_item_ppn'] ?? $item['unit_ppn'] ?? null),
            'insurance_cost' => self::money($item['unit_insurance_cost'] ?? $item['insurance_cost'] ?? null),
            'packaging_cost' => self::money($item['unit_packaging_cost'] ?? $item['packaging_cost'] ?? null),
            'product_image' => self::text($item['product_image'] ?? $product['image'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{account_name:?string,account_email:?string}
     */
    public static function normalizeProfile(array $raw): array
    {
        $data = is_array($raw['data'] ?? null) ? $raw['data'] : $raw;
        if (is_array($data['user'] ?? null)) {
            $data = $data['user'];
        } elseif (is_array($data['profile'] ?? null)) {
            $data = $data['profile'];
        }

        return [
            'account_name' => self::firstText($data, ['name', 'full_name', 'nama', 'username', 'merchant_name', 'school_name']),
            'account_email' => self::firstText($data, ['email', 'email_address']),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function unwrapDetail(array $payload): array
    {
        $candidate = $payload;

        for ($depth = 0; $depth < 3; $depth++) {
            if (isset($candidate['data']) && is_array($candidate['data']) && ! array_is_list($candidate['data'])) {
                $candidate = $candidate['data'];

                continue;
            }

            if (isset($candidate['order']) && is_array($candidate['order'])
                && ! array_key_exists('order_no', $candidate)
                && ! array_key_exists('customer_order_items', $candidate)) {
                $candidate = $candidate['order'];

                continue;
            }

            break;
        }

        return $candidate;
    }

    /** @param array<string, mixed> $raw */
    private static function merchantName(array $raw): ?string
    {
        $merchant = $raw['merchant'] ?? null;
        if (is_array($merchant)) {
            $name = self::firstText($merchant, ['name', 'merchant_name', 'store_name', 'nama']);
            if ($name !== null) {
                return $name;
            }
        } elseif (is_string($merchant) && trim($merchant) !== '') {
            return trim($merchant);
        }

        return self::firstText($raw, ['merchant_name', 'store_name', 'vendor_name']);
    }

    /** @param array<string, mixed> $raw */
    private static function merchantAddress(array $raw): ?string
    {
        $merchant = $raw['merchant'] ?? null;
        if (is_array($merchant)) {
            $address = self::firstText($merchant, ['address', 'full_address', 'merchant_address', 'address_detail']);
            if ($address !== null) {
                return $address;
            }
        }

        return self::firstText($raw, ['merchant_address', 'store_address']);
    }

    /** @param array<string, mixed> $raw */
    private static function merchantNpwp(array $raw): ?string
    {
        $merchant = $raw['merchant'] ?? null;
        if (is_array($merchant)) {
            $npwp = self::firstText($merchant, ['npwp', 'merchant_npwp', 'tax_id']);
            if ($npwp !== null) {
                return $npwp;
            }
        }

        return self::firstText($raw, ['merchant_npwp', 'vendor_npwp']);
    }

    /** @param array<string, mixed> $raw */
    private static function merchantOwner(array $raw): ?string
    {
        $merchant = $raw['merchant'] ?? null;
        if (is_array($merchant)) {
            $owner = self::firstText($merchant, ['owner', 'owner_name', 'pic_name', 'nama_pemilik']);
            if ($owner !== null) {
                return $owner;
            }
        }

        return self::firstText($raw, ['merchant_owner', 'owner_name']);
    }

    /** @param array<string, mixed> $raw */
    private static function marketplaceName(array $raw): ?string
    {
        $marketplace = $raw['marketplace'] ?? null;
        if (is_array($marketplace)) {
            $name = self::firstText($marketplace, ['displayname', 'name']);
            if ($name !== null) {
                return $name;
            }
        } elseif (is_string($marketplace) && trim($marketplace) !== '') {
            return trim($marketplace);
        }

        return self::firstText($raw, ['marketplace_displayname', 'marketplace_name']);
    }

    /** @param array<string, mixed> $data */
    private static function firstText(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_string($key) && str_contains($key, '.')) {
                if (data_get($data, $key) !== null) {
                    $value = self::text(data_get($data, $key));
                    if ($value !== null) {
                        return $value;
                    }
                }

                continue;
            }

            if (array_key_exists($key, $data)) {
                $value = self::text($data[$key]);
                if ($value !== null) {
                    return $value;
                }
            }
        }

        return null;
    }

    private static function text(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function money(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        $cleaned = preg_replace('/[^0-9.\-]/', '', $value);

        return is_string($cleaned) && is_numeric($cleaned) ? (float) $cleaned : null;
    }

    private static function dateOnly(mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof \DateTimeInterface) {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function dateTime(mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof \DateTimeInterface) {
            return null;
        }

        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private static function nullableBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }

        if (is_string($value)) {
            $value = strtolower(trim($value));
            if (in_array($value, ['1', 'true', 'yes', 'ya'], true)) {
                return true;
            }
            if (in_array($value, ['0', 'false', 'no', 'tidak'], true)) {
                return false;
            }
        }

        return null;
    }
}
