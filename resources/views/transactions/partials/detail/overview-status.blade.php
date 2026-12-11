<section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] shadow-sm">
    <div class="grid gap-2 p-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
        <div>
            <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Status Paket SPJ</p>
            @if ($transaction->spjPackage)
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <x-ui.status-badge :status="$transaction->spjPackage->status" />
                    @if ($transaction->spj_category)
                        <x-ui.badge variant="theme">{{ \App\Support\SpjDisplay::typeLabel($transaction->spj_category) }}</x-ui.badge>
                    @endif
                    @if ($transaction->spjPackage->document_number)
                        <span class="font-mono text-sm font-bold text-[var(--ui-fg-strong)]">{{ $transaction->spjPackage->document_number }}</span>
                    @endif
                </div>
                <p class="mt-1 text-[13px] leading-5 text-[var(--ui-fg-muted)]">
                    Seluruh isian dokumen, kategori, penerima, vendor, perjalanan, honor, dan penomoran dikelola di halaman Paket SPJ.
                </p>
            @else
                <p class="mt-1 text-sm font-semibold text-[var(--ui-fg-strong)]">Belum ada paket SPJ.</p>
                <p class="text-[13px] leading-5 text-[var(--ui-fg-muted)]">
                    Detail transaksi hanya menyimpan data sumber dan uraian item. Buat draft untuk mulai melengkapi dokumen SPJ.
                </p>
            @endif
        </div>

        <div class="flex flex-col items-start gap-2 lg:items-end">
            <div class="text-[13px] font-semibold text-[var(--ui-fg)]">
                Uraian item SPJ: <strong class="text-[var(--ui-fg-strong)]">{{ $descriptionsFilled }}/{{ $transaction->items->count() }}</strong> lengkap
            </div>

            @if (! $descriptionsComplete)
                <p class="max-w-sm text-xs text-amber-700 lg:text-right">
                    Simpan seluruh Uraian Barang/Jasa untuk SPJ terlebih dahulu sebelum Paket SPJ dapat dibuka.
                </p>
                <a href="#rincian-transaksi" class="ui-btn ui-btn-secondary px-3 py-1.5 text-[13px]">
                    Lengkapi Uraian Item
                </a>
            @else
                <div x-show="spjDescriptionsDirty" x-cloak class="flex flex-col items-start gap-2 lg:items-end">
                    <p class="max-w-sm text-xs text-amber-700 lg:text-right">
                        Ada perubahan uraian item yang belum tersimpan. Simpan perubahan sebelum melihat Paket SPJ.
                    </p>
                    <a href="#rincian-transaksi" class="ui-btn ui-btn-secondary px-3 py-1.5 text-[13px]">
                        Simpan Perubahan Uraian
                    </a>
                </div>

                <div x-show="!spjDescriptionsDirty" class="flex flex-col items-start gap-2 lg:items-end">
                    @if ($transaction->spjPackage)
                        <a href="{{ route('transactions.prepare-spj', $transaction->id) }}"
                            class="ui-btn ui-btn-primary txn-primary-action px-3 py-1.5 text-[13px]">
                            Lihat Paket SPJ
                        </a>
                    @elseif($transaction->items->isNotEmpty())
                        <a href="{{ route('transactions.prepare-spj', $transaction->id) }}"
                            class="ui-btn ui-btn-primary txn-primary-action px-3 py-1.5 text-[13px]">
                            Siapkan Paket SPJ
                        </a>
                    @endif
                </div>
            @endif
        </div>
    </div>
</section>
