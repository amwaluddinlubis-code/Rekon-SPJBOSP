<x-layouts.tailwind-app>
    @php
        $canManage = auth()->user()->isOperatorOrAdministrator();
        $detail = is_array($order->detail) ? $order->detail : [];
        $hasDetail = $detail !== [];
        $merchant = is_array($detail['merchant'] ?? null) ? $detail['merchant'] : [];
        $items = collect($detail['items'] ?? [])
            ->filter(fn ($item) => is_array($item))
            ->values();
        $linkedId = $order->linked_transaction_id;
    @endphp

    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-2xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-4 py-3 shadow">
            <div class="min-w-0">
                <h1 class="text-base font-bold leading-tight text-[var(--ui-fg-strong)]">Pesanan {{ $order->order_no }}</h1>
                <p class="text-xs text-[var(--ui-fg-muted)]">{{ $order->status_label ?: $order->status_key }} · {{ $order->order_date?->translatedFormat('d F Y') ?: '-' }} · Rp {{ number_format((float) $order->total_price, 0, ',', '.') }} (pajak Rp {{ number_format((float) $order->tax_price, 0, ',', '.') }}, ongkir Rp {{ number_format((float) $order->shipping_cost, 0, ',', '.') }})</p>
            </div>
            <dl class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs">
                <div><dt class="inline text-[var(--ui-fg-muted)]">Tautan</dt> <dd class="inline font-bold {{ $linkedId ? 'text-emerald-700' : 'text-amber-700' }}">@if ($linkedId)<a href="{{ route('transactions.show', $linkedId) }}" class="underline decoration-emerald-300 underline-offset-2">Transaksi #{{ $linkedId }} ↗</a>@else Belum ditautkan @endif</dd></div>
                <div><dt class="inline text-[var(--ui-fg-muted)]">Detail tersimpan</dt> <dd class="inline font-bold text-[var(--ui-fg-strong)]">{{ $order->detail_synced_at ? $order->detail_synced_at->translatedFormat('d M Y H:i') : 'Belum ada' }}</dd></div>
            </dl>
            <div class="ml-auto flex flex-wrap gap-2">
                <x-ui.button variant="secondary" :href="route('siplah.index')">Kembali ke Daftar</x-ui.button>
                @if ($canManage && $connected)
                    <form method="POST" action="{{ route('siplah.refresh', ['orderId' => $order->id]) }}">
                        @csrf
                        <x-ui.button type="submit" variant="secondary" icon="refresh">Segarkan Detail</x-ui.button>
                    </form>
                @endif
            </div>
        </div>

        @if ($warning)
            <x-ui.alert type="warning" title="Sebagian data belum dapat disegarkan">{{ $warning }}</x-ui.alert>
        @endif

        @if (! $hasDetail)
            <x-ui.alert type="warning" title="Detail pesanan belum tersimpan">
                <p>Salinan lokal baru memuat ringkasan daftar pesanan. {{ $connected && $canManage ? 'Klik Segarkan Detail untuk mengambil rincian barang dan tautan dokumen dari SiPLah.' : 'Operator atau administrator perlu menyegarkan detail saat akun SiPLah terhubung.' }}</p>
            </x-ui.alert>
        @endif

        <section class="grid gap-3 lg:grid-cols-[1.15fr_.85fr] lg:items-start">
            <x-ui.form-section title="Informasi Pesanan">
                <dl class="grid gap-2 text-sm sm:grid-cols-3">
                    @foreach ([
                        'Nomor Pesanan' => $order->order_no,
                        'Tanggal Pesanan' => $order->order_date?->translatedFormat('d F Y'),
                        'Status' => $order->status_label ?: $order->status_key,
                        'Marketplace' => $detail['marketplace_name'] ?? $order->marketplace_name,
                        'Penyedia' => $merchant['name'] ?? $order->merchant_name,
                        'NPWP Penyedia' => $merchant['npwp'] ?? $order->merchant_npwp,
                        'Nomor Invoice' => $detail['invoice_number'] ?? null,
                        'Tanggal Invoice' => filled($detail['invoice_date'] ?? null) ? \Illuminate\Support\Carbon::parse((string) $detail['invoice_date'])->translatedFormat('d F Y') : null,
                        'Status Invoice' => $detail['invoice_status'] ?? null,
                        'Referensi Pembayaran' => $detail['payment_reference'] ?? null,
                        'Tanggal Pembayaran' => filled($detail['payment_date'] ?? null) ? \Illuminate\Support\Carbon::parse((string) $detail['payment_date'])->translatedFormat('d F Y H:i') : null,
                    ] as $label => $value)
                        @if (filled($value))
                        <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-3 py-2">
                            <dt class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">{{ $label }}</dt>
                            <dd class="mt-0.5 break-words font-semibold text-[var(--ui-fg-strong)]">{{ $value }}</dd>
                        </div>
                        @endif
                    @endforeach
                    @if (filled($merchant['owner'] ?? null))
                        <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-3 py-2">
                            <dt class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Pemilik Penyedia</dt>
                            <dd class="mt-0.5 break-words font-semibold text-[var(--ui-fg-strong)]">{{ $merchant['owner'] }}</dd>
                        </div>
                    @endif
                    @if (filled($merchant['address'] ?? $order->merchant_address))
                        <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-3 py-2 sm:col-span-3">
                            <dt class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Alamat Penyedia</dt>
                            <dd class="mt-0.5 break-words font-semibold text-[var(--ui-fg-strong)]">{{ $merchant['address'] ?? $order->merchant_address }}</dd>
                        </div>
                    @endif
                </dl>
            </x-ui.form-section>

            <x-ui.form-section title="Tautkan ke Transaksi" description="Transaksi kategori Barang pada tahun anggaran dan sumber dana aktif.">
                @if (! $canManage)
                    <x-ui.alert type="info">Peran Anda hanya dapat melihat rincian. Penautan transaksi membutuhkan peran operator atau administrator.</x-ui.alert>
                @else
                    @if ($linkedId)
                        <x-ui.alert type="success" title="Sudah tertaut">
                            <p>Pesanan ini tertaut ke <a href="{{ route('transactions.show', $linkedId) }}" class="font-bold underline">transaksi #{{ $linkedId }} ↗</a>{{ $order->linked_by ? ' oleh pengguna #' . $order->linked_by : '' }}. Memilih transaksi lain akan memperbarui tautan dan overlay SiPLah pada transaksi tersebut.</p>
                        </x-ui.alert>
                    @endif

                    @if ($transactions->isEmpty())
                        <x-ui.alert type="warning">Belum ada transaksi kategori Barang pada tahun anggaran dan sumber dana aktif yang dapat ditautkan.</x-ui.alert>
                    @else
                        <form method="POST" action="{{ route('siplah.link', ['orderId' => $order->id]) }}" class="space-y-3"
                            data-confirm="Tautkan pesanan ini ke transaksi terpilih? Kolom SiPLah pada transaksi dan rinciannya akan diisi dari data pesanan; baris BKU/ARKAS tidak dibuat atau diubah.">
                            @csrf
                            <x-ui.field label="Transaksi tujuan" for="link-transaction-id" hint="Hanya transaksi pada tahun anggaran dan sumber dana aktif yang ditampilkan." required>
                                <x-ui.select id="link-transaction-id" name="transaction_id" required>
                                    <option value="">Pilih transaksi</option>
                                    @foreach ($transactions as $transaction)
                                        <option value="{{ $transaction['id'] }}" @selected((int) old('transaction_id', $linkedId) === (int) $transaction['id'])>
                                            #{{ $transaction['id'] }} · {{ $transaction['no_bukti'] }} · {{ \Illuminate\Support\Str::limit($transaction['description'], 60) }} · Rp {{ number_format($transaction['amount'], 0, ',', '.') }}
                                        </option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                            <p class="text-xs leading-5 text-[var(--ui-fg-muted)]">Penautan mengisi kolom overlay SiPLah pada transaksi (metode pembayaran, nomor pesanan, penyedia, invoice, metadata) dan memetakan barang yang namanya cocok ke kolom <code class="font-mono">siplah_*</code> pada rincian transaksi.</p>
                            <div class="ui-form-actions">
                                <x-ui.button type="submit" icon="external-link">{{ $linkedId ? 'Perbarui Tautan Transaksi' : 'Tautkan ke Transaksi' }}</x-ui.button>
                            </div>
                        </form>
                    @endif
                @endif
            </x-ui.form-section>
        </section>

        <x-ui.form-section title="Rincian Barang" :description="$items->isEmpty() ? 'Belum ada rincian barang pada salinan lokal.' : 'Sebanyak ' . $items->count() . ' barang tercatat pada pesanan SiPLah ini.'">
            <div class="[&_td]:!py-1.5 [&_th]:!py-2"><x-ui.table min-width="820px">
                <thead>
                    <tr>
                        <th class="w-12 text-center">No</th>
                        <th>Nama Barang</th>
                        <th class="whitespace-nowrap text-right">Volume</th>
                        <th class="whitespace-nowrap text-right">Diterima</th>
                        <th class="whitespace-nowrap text-right">Harga Satuan</th>
                        <th class="whitespace-nowrap text-right">DPP</th>
                        <th class="whitespace-nowrap text-right">PPN</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $index => $item)
                        <tr>
                            <td class="text-center text-xs font-semibold text-[var(--ui-fg-muted)]">{{ $index + 1 }}</td>
                            <td class="align-top">
                                <span class="font-medium">{{ filled($item['name'] ?? null) ? $item['name'] : 'Tanpa nama' }}</span>
                                @if (filled($item['mpid'] ?? null))
                                    <span class="mt-0.5 block font-mono text-xs text-[var(--ui-fg-muted)]">MPID {{ $item['mpid'] }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap text-right align-top tabular-nums">{{ is_numeric($item['quantity'] ?? null) ? rtrim(rtrim(number_format((float) $item['quantity'], 2, ',', '.'), '0'), ',') : '-' }}</td>
                            <td class="whitespace-nowrap text-right align-top tabular-nums">{{ is_numeric($item['received_quantity'] ?? null) ? rtrim(rtrim(number_format((float) $item['received_quantity'], 2, ',', '.'), '0'), ',') : '-' }}</td>
                            <td class="whitespace-nowrap text-right align-top tabular-nums">{{ is_numeric($item['unit_price'] ?? null) ? 'Rp ' . number_format((float) $item['unit_price'], 0, ',', '.') : '-' }}</td>
                            <td class="whitespace-nowrap text-right align-top tabular-nums">{{ is_numeric($item['dpp'] ?? null) ? 'Rp ' . number_format((float) $item['dpp'], 0, ',', '.') : '-' }}</td>
                            <td class="whitespace-nowrap text-right align-top tabular-nums">{{ is_numeric($item['ppn'] ?? null) ? 'Rp ' . number_format((float) $item['ppn'], 0, ',', '.') : '-' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty-cell">
                                <p class="font-semibold text-[var(--ui-fg-strong)]">Belum ada rincian barang tersimpan.</p>
                                <p class="mt-1 text-base text-[var(--ui-fg-muted)]">Segarkan detail pesanan saat akun SiPLah terhubung untuk mengambil daftar barang.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-ui.table></div>
        </x-ui.form-section>

        <x-ui.form-section title="Dokumen SiPLah" description="Tersimpan privat di server; yang sudah tersimpan tetap dapat dibuka saat sesi berakhir.">
            <x-slot:actions>
                <x-ui.button variant="secondary" icon="download" :href="route('siplah.documents.bundle', ['orderId' => $order->id])">Unduh Paket PDF</x-ui.button>
            </x-slot:actions>
            <p class="mb-2 text-xs leading-5 text-[var(--ui-fg-muted)]">Paket PDF menggabungkan Kuitansi, Invoice, BAST, Gambar BAST, Surat Hasil Pemeriksaan, lalu Surat Pesanan.</p>
            <div class="[&_td]:!py-1.5 [&_th]:!py-2"><x-ui.table min-width="760px">
                <thead>
                    <tr>
                        <th>Jenis Dokumen</th>
                        <th class="whitespace-nowrap">Sumber</th>
                        <th class="whitespace-nowrap">Status</th>
                        <th class="w-44 whitespace-nowrap text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($documents as $document)
                        <tr>
                            <td class="align-top">
                                <span class="font-medium">{{ $document['label'] }}</span>
                                <span class="ml-1 font-mono text-[11px] text-[var(--ui-fg-muted)]">{{ $document['slug'] }}</span>
                            </td>
                            <td class="align-top text-sm">
                                {{ $document['kind'] === 'generated' ? 'Dokumen marketplace' : 'Unggahan pembeli' }}
                            </td>
                            <td class="whitespace-nowrap align-top text-xs">
                                @if ($document['cached'])
                                    <span class="inline-flex rounded-full bg-emerald-100 px-2.5 py-1 font-bold text-emerald-800">Tersimpan offline</span>
                                @elseif ($document['available'])
                                    <span class="inline-flex rounded-full bg-sky-100 px-2.5 py-1 font-bold text-sky-800">Tersedia di SiPLah</span>
                                @else
                                    <span class="inline-flex rounded-full bg-[var(--ui-surface-soft)] px-2.5 py-1 font-semibold text-[var(--ui-fg-muted)]">Tidak tersedia</span>
                                @endif
                            </td>
                            <td class="align-top text-center">
                                @if ($document['cached'])
                                    <x-ui.button variant="secondary" :href="route('siplah.documents.show', ['orderId' => $order->id, 'slug' => $document['slug']])" target="_blank" rel="noopener">Buka Dokumen</x-ui.button>
                                @elseif ($document['available'] && $canManage)
                                    <x-ui.button variant="secondary" :href="route('siplah.documents.show', ['orderId' => $order->id, 'slug' => $document['slug']])" target="_blank" rel="noopener">{{ $connected ? 'Ambil & Simpan' : 'Perlu Koneksi' }}</x-ui.button>
                                @else
                                    <span class="text-xs text-[var(--ui-fg-muted)]">-</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-ui.table></div>
        </x-ui.form-section>
    </div>
</x-layouts.tailwind-app>
