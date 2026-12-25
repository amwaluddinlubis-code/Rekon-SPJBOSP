<?php

namespace App\Services\Siplah;

use App\Models\SiplahOrder;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menautkan pesanan SIPLah ke transaksi BKU/ARKAS yang sudah ada.
 * Hanya menulis overlay operator (Transaction/TransactionItem); tidak membuat
 * baris sumber ARKAS/BKU baru dan tidak mengubah identitas sumber.
 */
class SiplahOverlayService
{
    public function __construct() {}

    /**
     * @return array{items_mapped: int, items_total: int, transaction_id: int}
     */
    public function link(SiplahOrder $order, Transaction $transaction, int $actorId): array
    {
        $category = strtoupper(trim((string) $transaction->spj_category));
        if ($category !== '' && $category !== 'BARANG') {
            throw new SiplahLinkException('SiPLah hanya dapat ditautkan ke transaksi kategori Barang.');
        }

        $detail = is_array($order->detail) ? $order->detail : [];
        if ($detail === []) {
            throw new SiplahLinkException('Detail pesanan SiPLah belum tersedia. Segarkan detail pesanan terlebih dahulu.');
        }

        $merchant = is_array($detail['merchant'] ?? null) ? $detail['merchant'] : [];
        $orderItems = is_array($detail['items'] ?? null) ? array_values(array_filter($detail['items'], 'is_array')) : [];

        return DB::connection('school')->transaction(function () use ($order, $transaction, $actorId, $detail, $merchant, $orderItems, $category): array {
            $transaction->loadMissing('items');
            $pairs = $this->matchItems($transaction, $orderItems);
            $now = now();

            $metadata = is_array($transaction->siplah_metadata) ? $transaction->siplah_metadata : [];
            $existingResponse = is_array($metadata['siplahResponse'] ?? null) ? $metadata['siplahResponse'] : [];

            $freshResponse = array_filter([
                'transaction_id' => filled($detail['siplah_order_id'] ?? null) ? (string) $detail['siplah_order_id'] : $order->siplah_order_id,
                'marketplace_displayname' => $detail['marketplace_name'] ?? $order->marketplace_name,
                'merchant' => $merchant['name'] ?? $order->merchant_name,
                'merchant_address' => $merchant['address'] ?? $order->merchant_address,
                'merchant_npwp' => $merchant['npwp'] ?? $order->merchant_npwp,
                'invoice_number' => $detail['invoice_number'] ?? null,
                'invoice_date' => $detail['invoice_date'] ?? null,
                'payment_date' => $detail['payment_date'] ?? null,
                'is_dq_passed' => $detail['is_dq_passed'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');

            $metadata['siplahResponse'] = array_replace($existingResponse, $freshResponse);
            $metadata['siplahOrderLink'] = [
                'order_id' => $order->siplah_order_id,
                'order_no' => $order->order_no,
                'order_date' => $order->order_date?->format('Y-m-d'),
                'status_key' => $order->status_key,
                'status_label' => $order->status_label,
                'total_price' => (float) $order->total_price,
                'tax_price' => (float) $order->tax_price,
                'shipping_cost' => (float) $order->shipping_cost,
                'merchant_name' => $merchant['name'] ?? $order->merchant_name,
                'items_mapped' => count($pairs),
                'items_total' => count($orderItems),
                'detail_synced_at' => $order->detail_synced_at?->toIso8601String(),
                'linked_at' => $now->toIso8601String(),
                'linked_by' => $actorId,
            ];

            $attributes = [
                'spj_category' => $category !== '' ? $category : 'BARANG',
                'is_siplah' => true,
                'payment_method' => 'siplah',
                'siplah_order_number' => $order->order_no,
                'siplah_transaction_id' => filled($detail['siplah_order_id'] ?? null) ? (string) $detail['siplah_order_id'] : $order->siplah_order_id,
                'siplah_metadata' => $metadata,
            ];

            $marketplace = $detail['marketplace_name'] ?? $order->marketplace_name;
            if (filled($marketplace)) {
                $attributes['siplah_marketplace'] = $marketplace;
            }

            $address = $merchant['address'] ?? $order->merchant_address;
            if (filled($address)) {
                $attributes['siplah_merchant_address'] = $address;
            }

            if (filled($merchant['name'] ?? $order->merchant_name)) {
                $attributes['vendor_name'] = $merchant['name'] ?? $order->merchant_name;
            }

            if (filled($merchant['npwp'] ?? $order->merchant_npwp)) {
                $attributes['vendor_npwp'] = $merchant['npwp'] ?? $order->merchant_npwp;
            }

            if (filled($merchant['owner'] ?? null)) {
                $attributes['vendor_owner'] = $merchant['owner'];
            }

            if (filled($detail['payment_date'] ?? null)) {
                try {
                    $attributes['siplah_payment_date'] = Carbon::parse((string) $detail['payment_date'])->format('Y-m-d H:i:s');
                } catch (\Throwable) {
                    // Tanggal tidak valid dari upstream tidak ditulis sebagai tanggal palsu.
                }
            }

            if (isset($detail['is_dq_passed']) && is_bool($detail['is_dq_passed'])) {
                $attributes['siplah_dq_passed'] = $detail['is_dq_passed'];
            }

            foreach ([
                'invoice_number',
                'invoice_date',
                'invoice_status',
                'payment_reference',
            ] as $invoiceField) {
                if (filled($detail[$invoiceField] ?? null)) {
                    $attributes[$invoiceField] = $detail[$invoiceField];
                }
            }

            $transaction->forceFill($attributes)->save();

            foreach ($pairs as [$item, $orderItem]) {
                $item->forceFill($this->itemOverlay($item, $orderItem))->save();
            }

            $order->forceFill([
                'linked_transaction_id' => $transaction->id,
                'linked_at' => $now,
                'linked_by' => $actorId,
            ])->save();

            return [
                'items_mapped' => count($pairs),
                'items_total' => count($orderItems),
                'transaction_id' => $transaction->id,
            ];
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $orderItems
     * @return array<int, array{0: TransactionItem, 1: array<string, mixed>}>
     */
    private function matchItems(Transaction $transaction, array $orderItems): array
    {
        $items = $transaction->items->values();
        if ($items->isEmpty() || $orderItems === []) {
            return [];
        }

        if ($items->count() === 1 && count($orderItems) === 1) {
            return [[$items->first(), $orderItems[0]]];
        }

        $pairs = [];
        $usedOrderIndexes = [];

        foreach ($items as $item) {
            $itemName = $this->nameKey(
                $item->siplah_item_name
                ?: $item->item_description
                ?: $item->sourceValue('description')
            );
            if ($itemName === '') {
                continue;
            }

            foreach ($orderItems as $index => $orderItem) {
                if (isset($usedOrderIndexes[$index])) {
                    continue;
                }

                if ($this->nameKey($orderItem['name'] ?? '') === $itemName) {
                    $pairs[] = [$item, $orderItem];
                    $usedOrderIndexes[$index] = true;
                    break;
                }
            }
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $orderItem
     * @return array<string, mixed>
     */
    private function itemOverlay(TransactionItem $item, array $orderItem): array
    {
        $name = trim((string) ($orderItem['name'] ?? ''));
        $data = [
            'siplah_item_metadata' => $orderItem,
        ];

        if ($name !== '') {
            $data['siplah_item_name'] = $name;
        }
        if (filled($orderItem['mpid'] ?? null)) {
            $data['siplah_item_mpid'] = (string) $orderItem['mpid'];
        }

        foreach ([
            'siplah_mapped_quantity' => 'quantity',
            'siplah_quantity_received' => 'received_quantity',
            'siplah_unit_price' => 'unit_price',
            'siplah_unit_dpp' => 'dpp',
            'siplah_unit_ppn' => 'ppn',
            'siplah_unit_insurance_cost' => 'insurance_cost',
            'siplah_unit_packaging_cost' => 'packaging_cost',
        ] as $column => $sourceKey) {
            if (array_key_exists($sourceKey, $orderItem) && $orderItem[$sourceKey] !== null && $orderItem[$sourceKey] !== '') {
                $data[$column] = $orderItem[$sourceKey];
            }
        }

        if (blank($item->item_description) && $name !== '') {
            $data['item_description'] = $name;
        }

        return $data;
    }

    private function nameKey(mixed $value): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim((string) $value)) ?? '';

        return function_exists('mb_strtolower') ? mb_strtolower($normalized) : strtolower($normalized);
    }
}
