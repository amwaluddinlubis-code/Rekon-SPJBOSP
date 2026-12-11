<section id="rincian-transaksi"
    class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] shadow">
    <div class="flex flex-col gap-1 border-b border-[var(--ui-line)] px-3 py-2 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <h2 class="text-sm font-bold text-[var(--ui-fg-strong)]">Uraian Pembayaran dan Rincian Barang/Jasa</h2>
            <p class="text-xs text-[var(--ui-fg-muted)]">Koreksi uraian yang dipakai pada dokumen SPJ tanpa mengubah data sumber ARKAS/BKU maupun nilai transaksi.</p>
        </div><span
            class="rounded-md bg-[var(--ui-surface-soft)] px-2 py-1 text-xs font-bold text-[var(--theme-content-accent)]">{{ $transaction->items->count() }}
            baris detail</span>
    </div>
    @php
        $siplahItems = collect(data_get($transaction->siplah_metadata, 'siplahResponse.items', []))
            ->merge(data_get($transaction->siplah_metadata, 'siplahResponse.transaction_items', []))
            ->merge(collect(data_get($transaction->siplah_metadata, 'siplahResponse.activities', []))->flatMap(fn ($activity) => $activity['items'] ?? []));
        $normalizeItemName = fn ($value) => preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $value)));
        $siplahNameForItem = function ($item) use ($siplahItems, $normalizeItemName) {
            $rkasName = $normalizeItemName($item->sourceValue('description'));
            $metadataItem = $siplahItems->first(fn ($candidate) => is_array($candidate)
                && $normalizeItemName($candidate['rkas_item_name'] ?? null) === $rkasName);

            return is_array($metadataItem) && filled($metadataItem['siplah_item_name'] ?? null)
                ? $metadataItem['siplah_item_name']
                : null;
        };
        $isNumberedPackage = $transaction->spjPackage?->status === 'NUMBERED';
        $spjDescriptionsEditable = ! $transaction->spjPackage
            || $transaction->spjPackage->isEditable()
            || $isNumberedPackage;
    @endphp
    @if($isNumberedPackage)
        <div class="px-3 pt-2">
            <x-ui.alert type="info" title="Koreksi uraian tetap diperbolehkan">
                Uraian pembayaran dan nama/uraian barang atau jasa masih dapat diperbaiki. Nomor SPJ, status paket, tanggal transaksi, nilai bruto, pajak, netto, dan urutan penomoran tidak berubah.
            </x-ui.alert>
        </div>
    @endif
    <form wire:submit="saveDescriptions" @submit="spjDescriptionsDirty = false">
        <fieldset @disabled(! $spjDescriptionsEditable) class="disabled:cursor-not-allowed disabled:opacity-60">
            @if($isNumberedPackage)
            <div class="border-b border-[var(--ui-line)] px-3 py-3">
                <div class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(18rem,0.7fr)]">
                    <x-ui.field label="Uraian pembayaran untuk SPJ" hint="Boleh dikoreksi oleh operator. Dipakai untuk kuitansi dan dokumen SPJ; tidak mengubah data sumber ARKAS/BKU.">
                        <x-ui.textarea
                            name="payment_description"
                            wire:model="paymentDescription"
                            rows="2"
                            maxlength="4000"
                            @input="spjDescriptionsDirty = true"
                            placeholder="Contoh: Pembayaran pembelian alat tulis kantor sesuai rincian belanja."
                        >{{ old('payment_description', $transaction->payment_description ?: $transaction->description) }}</x-ui.textarea>
                    </x-ui.field>
                    <div class="rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-soft)] p-3">
                        <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Uraian sumber ARKAS/BKU — read-only</p>
                        <p class="mt-1 whitespace-pre-line text-[13px] leading-5 text-[var(--ui-fg)]">{{ $transaction->description ?: 'Tidak ada uraian sumber.' }}</p>
                        <p class="mt-2 text-xs leading-4 text-[var(--ui-fg-muted)]">Nilai ini tetap dipertahankan sebagai data sumber dan tidak ditimpa ketika operator menyimpan koreksi uraian SPJ.</p>
                    </div>
                </div>
            </div>
            @endif
            <div class="overflow-x-auto">
                <x-ui.table pagination="none">
                    <thead class="bg-[var(--ui-surface-soft)]">
                        <tr>
                            <th class="w-12 px-2 py-1 text-center text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">No</th>
                            <th class="min-w-[320px] px-2 py-1 text-left text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">Uraian Barang/Jasa untuk SPJ</th>
                            <th class="min-w-[132px] px-2 py-1 text-left text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">Rekening</th>
                            <th class="px-2 py-1 text-right text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">Volume</th>
                            <th class="px-2 py-1 text-center text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">Satuan</th>
                            <th class="px-2 py-1 text-right text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">Harga Satuan</th>
                            <th class="px-3 py-1 text-right text-[11px] font-bold uppercase tracking-wide text-[var(--ui-fg)]">Nilai</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--ui-line)] bg-[var(--ui-surface-base)]">
                        @forelse($transaction->items as $index => $item)
                            <tr class="transition odd:bg-[var(--ui-surface-soft)] hover:bg-[var(--ui-surface-muted)]">
                                <td class="w-12 px-1 py-0.5 text-center text-xs font-semibold text-[var(--ui-fg-muted)]">
                                    <div class="flex items-center gap-1">
                                        <button type="button" title="Naikkan" wire:click="moveItem({{ $item->id }}, 'up')" class="rounded border border-[var(--ui-line)] px-0.5 py-0 text-[10px] leading-none hover:bg-[var(--ui-surface-soft)]">▲</button>
                                        <span>{{ $index + 1 }}</span>
                                        <button type="button" title="Turunkan" wire:click="moveItem({{ $item->id }}, 'down')" class="rounded border border-[var(--ui-line)] px-0.5 py-0 text-[10px] leading-none hover:bg-[var(--ui-surface-soft)]">▼</button>
                                    </div>
                                </td>
                                <td class="max-w-xl px-2 py-0.5">
                                    <p class="truncate text-[11px] leading-4 text-[var(--ui-fg-muted)]" title="{{ $item->sourceValue('description') }}">{{ $transaction->is_siplah ? 'ARKAS: '.$item->sourceValue('description') : 'Asli: '.$item->sourceValue('description') }}
                                        <button type="button" title="Salin uraian sumber ke kolom koreksi" @click="$wire.set('itemDescriptions.{{ $item->id }}', @js($item->item_description ?: $item->sourceValue('description') ?: ''))" class="ml-1 inline-flex items-center gap-0.5 rounded border border-[var(--ui-line)] px-1 py-0 align-middle text-[10px] leading-4 font-semibold text-[var(--ui-fg)] hover:bg-[var(--ui-surface-soft)]"><x-ui.icon name="refresh" size="xs" />Salin</button>
                                    </p>
                                    <input type="hidden" name="items[{{ $index }}][id]" value="{{ $item->id }}">
                                    <div>
                                        <textarea name="items[{{ $index }}][item_description]" rows="1" title="{{ $item->item_description ?: $item->sourceValue('description') }}" onfocus="this.rows=3" onblur="this.rows=1"
                                            wire:model="itemDescriptions.{{ $item->id }}"
                                            @input="spjDescriptionsDirty = true"
                                            class="ui-input h-8 w-full resize-y px-2 py-1 text-[13px] leading-5" placeholder="{{ $transaction->is_siplah ? 'Nama barang dari SiPLah' : 'Contoh: Buku tulis' }}">{{ $item->item_description ?: ($transaction->is_siplah ? ($item->siplah_item_name ?: $siplahNameForItem($item) ?: $item->sourceValue('description')) : $item->sourceValue('description')) }}</textarea>
                                    </div>
                                </td>
                                <td class="min-w-[132px] px-2 py-0.5 font-mono text-xs leading-4 text-[var(--theme-content-accent)]">
                                    {{ $item->sourceValue('account_code') ?: $transaction->sourceValue('account_code') ?: '—' }}
                                    <div class="font-mono text-[10px] font-semibold leading-3 text-[var(--ui-fg)]">ID {{ $item->source_item_id ?: '—' }}</div>
                                </td>
                                <td class="px-2 py-0.5 text-right text-[13px] font-medium tabular-nums text-[var(--ui-fg)]">{{ rtrim(rtrim(number_format((float) $item->sourceValue('quantity'), 2, ',', '.'), '0'), ',') }}</td>
                                <td class="px-2 py-0.5 text-center text-[13px] text-[var(--ui-fg)]">{{ $item->sourceValue('unit') ?: '—' }}</td>
                                <td class="whitespace-nowrap px-2 py-0.5 text-right text-[13px] tabular-nums text-[var(--ui-fg)]">{{ $rupiah($item->sourceValue('unit_price')) }}</td>
                                <td class="whitespace-nowrap px-3 py-0.5 text-right text-[13px] font-bold tabular-nums text-[var(--ui-fg-strong)]">{{ $rupiah($item->sourceValue('amount')) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-3 py-3 text-center">
                                    <p class="font-semibold text-[var(--ui-fg-strong)]">Rincian transaksi belum tersedia.</p>
                                    <p class="mt-1 text-sm text-[var(--ui-fg-muted)]">Uraian pembayaran SPJ di atas tetap dapat diperbaiki. Periksa sinkronisasi BKU bila rincian barang/jasa seharusnya tersedia.</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($transaction->items->isNotEmpty())
                        <tfoot class="border-t border-[var(--ui-line)] bg-[var(--ui-surface-soft)]">
                            <tr>
                                <td colspan="6" class="px-3 py-1.5 text-right text-sm font-bold uppercase tracking-wide text-[var(--ui-fg)]">Total rincian</td>
                                <td class="px-3 py-1.5 text-right text-sm font-bold tabular-nums text-[var(--theme-content-accent)]">{{ $rupiah($totalItems) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </x-ui.table>
            </div>
            <div class="flex flex-col gap-2 border-t border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-3 py-2 sm:flex-row sm:items-center sm:justify-end">
                <p x-show="spjDescriptionsDirty" x-cloak class="text-xs font-semibold text-amber-700">
                    Ada perubahan uraian SPJ yang belum tersimpan.
                </p>
                <button class="ui-btn ui-btn-primary txn-primary-action px-4 py-1.5 text-[13px]">Simpan Koreksi Uraian</button>
            </div>
        </fieldset>
    </form>
</section>
