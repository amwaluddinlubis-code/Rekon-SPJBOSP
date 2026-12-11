                            <div class="flex items-center justify-between border-b border-[var(--ui-line)] px-4 py-3">
                                <div>
                                    <h2 class="text-base font-bold text-[var(--ui-fg-strong)]">Rincian Paket</h2>
                                    <p class="mt-0.5 text-xs font-semibold text-[var(--ui-fg)]">
                                        {{ $transaction->items->count() }} item yang akan dipakai dokumen SPJ.</p>
                                </div>
                                <span
                                    class="hidden sm:inline-flex rounded-lg bg-[var(--ui-surface-muted)] px-3 py-1.5 text-sm font-bold text-[var(--ui-fg-strong)]">Total {{ \App\Support\SpjDisplay::rupiah($transaction->items->sum(fn ($item) => (float) $item->sourceValue('amount'))) }}</span>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[720px] text-sm">
                                    <thead class="bg-[var(--ui-surface-soft)]">
                                        <tr>
                                            <th class="w-12 px-4 py-2 text-center text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">No</th>
                                            <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Nama</th>
                                            <th class="w-24 px-3 py-2 text-right text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Volume</th>
                                            <th class="w-24 px-3 py-2 text-center text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Satuan</th>
                                            <th class="w-36 px-3 py-2 text-right text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Harga</th>
                                            <th class="w-44 px-3 py-2 text-left text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Rek</th>
                                            <th class="w-40 px-4 py-2 text-right text-xs font-bold uppercase tracking-wide text-[var(--ui-fg)]">Jumlah</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-[var(--ui-line)]">
                                        @forelse($transaction->items as $index => $item)
                                            @php
                                                $spjDescription = $item->item_description ?: ($transaction->is_siplah ? ($item->siplah_item_name ?: $item->sourceValue('description')) : $item->sourceValue('description'));
                                            @endphp
                                            <tr class="odd:bg-[var(--ui-surface-soft)]">
                                                <td class="px-4 py-2 text-center font-bold text-[var(--ui-fg)]">{{ $index + 1 }}</td>
                                                <td class="px-3 py-2 font-medium text-[var(--ui-fg-strong)]" title="{{ $spjDescription }}">{{ $spjDescription }}</td>
                                                <td class="px-3 py-2 text-right tabular-nums text-[var(--ui-fg)]">{{ $item->sourceValue('quantity') }}</td>
                                                <td class="px-3 py-2 text-center text-[var(--ui-fg)]">{{ $item->sourceValue('unit') ?: '—' }}</td>
                                                <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-[var(--ui-fg)]">{{ \App\Support\SpjDisplay::rupiah($item->sourceValue('unit_price')) }}</td>
                                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-[var(--ui-fg)]">{{ $item->sourceValue('account_code') ?: $transaction->sourceValue('account_code') ?: '—' }}</td>
                                                <td class="whitespace-nowrap px-4 py-2 text-right font-bold tabular-nums text-[var(--ui-fg-strong)]">{{ \App\Support\SpjDisplay::rupiah($item->sourceValue('amount')) }}</td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="7" class="px-4 py-8 text-center text-base text-[var(--ui-fg)]">Tidak ada rincian barang/jasa.</td></tr>
                                        @endforelse
                                    </tbody>
                                    @if($transaction->items->isNotEmpty())
                                        <tfoot class="border-t border-[var(--ui-line)] bg-[var(--ui-surface-soft)]">
                                            <tr>
                                                <td colspan="6" class="px-4 py-2.5 text-right font-bold uppercase tracking-wide text-[var(--ui-fg)]">Total</td>
                                                <td class="whitespace-nowrap px-4 py-2.5 text-right font-black tabular-nums text-[var(--ui-fg-strong)]">{{ \App\Support\SpjDisplay::rupiah($transaction->items->sum(fn ($item) => (float) $item->sourceValue('amount'))) }}</td>
                                            </tr>
                                        </tfoot>
                                    @endif
                                </table>
                            </div>
