<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="RPD Pengajuan {{ $document->quarter_label }}"
            subtitle="Bulan cakupan: {{ $monthNames[$document->start_month - 1] }}, {{ $monthNames[$document->start_month] }}, {{ $monthNames[$document->start_month + 1] }}. Susun Rencana Belanja: klik Tambah, pilih item belanja yang masih bersisa, masukkan ke rencana, lalu isi rincian belanjanya."
            kicker="RPD PENGAJUAN PENCAIRAN"
        />

        <div class="flex flex-wrap items-center gap-4">
            <a href="{{ route('spj.periodic-reports.rpd.index') }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Daftar Dokumen RPD</a>
            <a href="{{ route('spj.periodic-reports.rpd.print', $document->id) }}" target="_blank" rel="noopener" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">Cetak Format Dinas</a>
            <a href="{{ route('spj.periodic-reports.rpd.excel', $document->id) }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">Unduh Excel (Softcopy Dinas)</a>
        </div>

        <div id="wadah-toast">{!! flash_toast() !!}</div>
        {{-- Toast berhasil/galat memakai gaya + skrip paket tabel-form
             (window.tampilToast), sama seperti halaman Sub Kertas Kerja. --}}
        <link rel="stylesheet" href="{{ asset('vendor/tabel-form/tabel-form.css') }}">


        {{-- Kepala dokumen: kebutuhan beku per bulan + tanda tangan.
             Panel lipat: terlipat secara bawaan agar halaman ringkas;
             otomatis terbuka bila ada galat validasi pada isian kepala. --}}
        <x-ui.form-section
            title="Kepala Dokumen"
            description="Kebutuhan RKAS per bulan dibekukan dari ARKAS saat dokumen dibuat. Sunting bila RKAS dinas berbeda, atau segarkan dari data ARKAS terbaru."
            collapsible
            :open="session()->has('errors')"
            panel-id="kepala-dokumen-rpd"
        >
            <x-slot name="actions">
                <form method="POST" action="{{ route('spj.periodic-reports.rpd.refresh', $document->id) }}">
                    @csrf
                    <x-ui.button type="submit" variant="secondary">Segarkan Kebutuhan dari ARKAS</x-ui.button>
                </form>
            </x-slot>
            <form method="POST" action="{{ route('spj.periodic-reports.rpd.header', $document->id) }}" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @csrf
                <x-ui.field label="Label Triwulan" name="quarter_label">
                    <x-ui.input name="quarter_label" required maxlength="40" value="{{ $document->quarter_label }}" />
                </x-ui.field>
                @foreach($document->months() as $i => $month)
                    <x-ui.field label="RKAS Bulan {{ $monthNames[$month - 1] }}" name="need_month_{{ $i + 1 }}">
                        {{-- Isian uang berpola ribuan (1.000.000); nilai yang
                             terkirim tetap angka murni (skrip pemformat di
                             bawah + normalisasi server). --}}
                        <x-ui.input type="text" inputmode="numeric" data-uang-ribuan name="need_month_{{ $i + 1 }}" value="{{ number_format((int) $document->monthNeeds()[$i], 0, ',', '.') }}" class="text-right font-mono" />
                    </x-ui.field>
                @endforeach
                <x-ui.field label="Tempat Tanda Tangan" name="sign_place">
                    <x-ui.input name="sign_place" maxlength="120" value="{{ $document->sign_place }}" />
                </x-ui.field>
                <x-ui.field label="Tanggal Tanda Tangan" name="sign_date">
                    <x-ui.input type="date" name="sign_date" value="{{ $document->sign_date?->toDateString() }}" />
                </x-ui.field>
                <div class="flex items-end">
                    <x-ui.button type="submit">Simpan Kepala Dokumen</x-ui.button>
                </div>
            </form>
        </x-ui.form-section>

        {{-- Info RKAS vs Rencana Belanja. --}}
        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">RKAS Triwulan</p>
                <p class="mt-1 text-xl font-bold text-[var(--ui-fg-strong)]">Rp {{ number_format($rkasTotal, 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Total kebutuhan tiga bulan cakupan.</p>
            </div>
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Rencana Belanja</p>
                <p class="mt-1 text-xl font-bold text-[var(--ui-fg-strong)]">Rp {{ number_format($recap['grand'], 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">{{ $document->plans->count() }} baris rencana tersimpan.</p>
            </div>
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Sisa Belum Direncanakan</p>
                <p class="mt-1 text-xl font-bold {{ $unplanned < 0 ? 'text-red-600' : 'text-[var(--ui-fg-strong)]' }}">Rp {{ number_format($unplanned, 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">RKAS − Rencana Belanja.</p>
            </div>
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Tunai / Non Tunai</p>
                <p class="mt-1 text-sm font-bold text-[var(--ui-fg-strong)]">Tunai Rp {{ number_format($recap['cash'], 0, ',', '.') }}</p>
                <p class="text-sm font-bold text-[var(--ui-fg-strong)]">Non Tunai Rp {{ number_format($recap['non_cash'], 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Baris Non Tunai wajib punya nomor rekening + nama penerima.</p>
            </div>
        </section>

        {{-- Tabel rencana belanja. --}}
        <section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4 sm:p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0 flex-1">
                    <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Tabel Rencana Belanja @if(($validation['different_count'] ?? 0) > 0)<x-ui.badge variant="warning" class="ml-1 align-middle">{{ $validation['different_count'] }} item berbeda dari ARKAS</x-ui.badge>@endif</h3>
                    <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Satu baris rencana dapat menggabungkan beberapa item anggaran. Klik rincian item untuk melihat alokasi di baliknya. Seret pegangan ⠿ pada baris untuk mengubah urutannya dalam grup — urutan tersimpan otomatis dan terbawa ke cetak dinas serta Excel.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.action-menu label="Cetak">
                        <div class="ui-action-menu-label">Tabel Rencana Belanja</div>
                        <a class="ui-action-menu-item" href="{{ route('spj.periodic-reports.rpd.plans-print', $document->id) }}" target="_blank" rel="noopener">Print (HTML)</a>
                        <a class="ui-action-menu-item" href="{{ route('spj.periodic-reports.rpd.plans-excel', $document->id) }}">Excel</a>
                    </x-ui.action-menu>
                    <x-ui.button type="button" id="tombol-tambah-rencana">Tambah</x-ui.button>
                </div>
            </div>

            @if($document->plans->isEmpty())
                <p class="mt-4 text-sm text-[var(--ui-fg-muted)]">Belum ada rencana belanja. Klik <strong>Tambah</strong> untuk memilih item belanja pertama.</p>
            @endif

            @foreach($recap['categories'] as $key => $group)
                @if($group['plans'] !== [])
                    <div class="mt-5">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 rounded-lg bg-[var(--ui-surface-soft)] px-3 py-2">
                            <h4 class="text-sm font-bold text-[var(--ui-fg-strong)]">{{ $categories[$key]['no'] }} {{ $group['label'] }}</h4>
                            <p class="text-sm font-semibold">Subtotal: Rp {{ number_format($group['total'], 0, ',', '.') }}</p>
                        </div>
                        <div class="grup-rencana divide-y divide-[var(--ui-line)]" data-kategori="{{ $key }}">
                            @foreach($group['plans'] as $plan)
                                @php $itemBerbedaIds = $plan->items->filter(fn ($i) => ($validation['items'][$i->id]['status'] ?? 'ok') !== 'ok')->pluck('id')->all(); @endphp
                                <div class="baris-rencana py-1" data-rencana-id="{{ $plan->id }}">
                                    <div class="flex flex-wrap items-start justify-between gap-2">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="pegangan-seret cursor-grab select-none text-base leading-none text-[var(--ui-fg-muted)]" title="Seret untuk mengubah urutan" aria-hidden="true">⠿</span>
                                            <button type="button" class="tombol-rincian ui-btn ui-btn-secondary !min-h-0 !px-2.5 !py-1 text-xs" aria-expanded="false">Rincian <span class="panah-rincian inline-block transition-transform" aria-hidden="true">▾</span></button>
                                            <p class="text-sm font-semibold text-[var(--ui-fg-strong)]"><span class="nomor-urut-rencana font-bold text-[var(--ui-fg-muted)]">{{ $loop->iteration }}.</span> {{ $plan->description }} <span class="text-xs font-normal text-[var(--ui-fg-muted)]">· {{ $plan->items->count() }} item anggaran · {{ $plan->isCash() ? 'Tunai' : 'Non Tunai' }}@if($plan->recipient_account_name) · {{ $plan->recipient_account_name }}@endif@if($plan->recipient_account_number) · {{ $plan->recipient_account_number }}@endif</span></p>
                                        </div>
                                        <div class="flex items-center gap-3">
                                            <p class="text-sm font-bold">Rp {{ number_format($plan->amount, 0, ',', '.') }}</p>
                                            @if($itemBerbedaIds !== [])
                                                <button type="button" class="tombol-validasi inline-flex items-center rounded-full p-1 text-[var(--text-comfort-warning)] hover:bg-[var(--ui-surface-soft)]" data-judul="{{ $plan->description }}" data-item-ids="{{ implode(',', $itemBerbedaIds) }}" title="Lihat perbedaan dari ARKAS" aria-label="Lihat perbedaan dari ARKAS untuk rencana {{ $plan->description }}"><x-ui.icon name="warning" size="sm" /></button>
                                            @endif
                                            <a href="{{ route('spj.periodic-reports.rpd.plan-edit', [$document->id, $plan->id]) }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">Ubah</a>
                                            <form method="POST" action="{{ route('spj.periodic-reports.rpd.plan-destroy', [$document->id, $plan->id]) }}" onsubmit="return confirm('Hapus rencana belanja ini? Alokasi itemnya bebas dipakai lagi.')">
                                                @csrf
                                                <button type="submit" class="text-sm font-semibold text-red-600 hover:underline">Hapus</button>
                                            </form>
                                        </div>
                                    </div>
                                    <div class="panel-rincian mt-2 hidden">
                                        <div class="overflow-x-auto">
                                            <table class="w-full text-xs">
                                                <thead>
                                                    <tr class="text-left text-[var(--ui-fg-muted)]">
                                                        <th class="py-1 pr-3">Item Anggaran</th>
                                                        <th class="py-1 pr-3">Kategori</th>
                                                        <th class="py-1 pr-3 text-right">Harga Satuan</th>
                                                        <th class="py-1 pr-3 text-right">Jlh Rencana</th>
                                                        <th class="py-1 text-right">Total</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach($plan->items as $allocation)
                                                        <tr class="border-t border-[var(--ui-line)]">
                                                            <td class="py-1.5 pr-3">
                                                                {{ $allocation->description }}@if(($validation['items'][$allocation->id]['status'] ?? 'ok') !== 'ok')<button type="button" class="tombol-validasi ml-1 inline-flex items-center rounded-full p-0.5 align-middle text-[var(--text-comfort-warning)] hover:bg-[var(--ui-surface-soft)]" data-judul="{{ $allocation->description }}" data-item-ids="{{ $allocation->id }}" title="Lihat perbedaan dari ARKAS" aria-label="Lihat perbedaan dari ARKAS untuk item {{ $allocation->description }}"><x-ui.icon name="warning" size="xs" /></button>@endif<span class="block text-[var(--ui-fg-muted)]">{{ $allocation->account_code }}</span>
                                                            </td>
                                                            <td class="py-1.5 pr-3">{{ $categories[$allocation->category_key]['name'] ?? $allocation->category_key }}</td>
                                                            <td class="py-1.5 pr-3 text-right">{{ $allocation->unit_price > 0 ? number_format($allocation->unit_price, 0, ',', '.') : '—' }}</td>
                                                            <td class="py-1.5 pr-3 text-right">{{ $allocation->volume > 0 ? rtrim(rtrim(number_format($allocation->volume, 2, ',', '.'), '0'), ',') . ' ' . $allocation->unit : '—' }}</td>
                                                            <td class="py-1.5 text-right font-semibold">{{ number_format($allocation->requested_amount, 0, ',', '.') }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach
        </section>
    </div>

    {{-- Modal rincian perbedaan item rencana vs ARKAS (dibuka dari icon button peringatan). --}}
    @if(($validation['different_count'] ?? 0) > 0)
        <div id="modal-validasi" class="fixed inset-0 z-50 hidden items-start justify-center overflow-y-auto bg-black/50 p-4 sm:p-8">
            <div class="w-full max-w-xl rounded-xl bg-[var(--ui-surface-base)] shadow-xl">
                <div class="flex items-start justify-between gap-3 border-b border-[var(--ui-line)] px-5 py-4">
                    <div>
                        <h3 class="text-base font-bold text-[var(--ui-fg-strong)]">Perbedaan dari ARKAS</h3>
                        <p id="judul-validasi" class="mt-0.5 text-xs text-[var(--ui-fg-muted)]"></p>
                    </div>
                    <button type="button" id="tutup-validasi" class="text-xl leading-none text-[var(--ui-fg-muted)] hover:text-[var(--ui-fg-strong)]" aria-label="Tutup">×</button>
                </div>
                <div id="isi-validasi" class="max-h-[60vh] overflow-y-auto px-5 py-4"></div>
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] px-5 py-4">
                    <p class="text-xs text-[var(--ui-fg-muted)]">Perbedaan ini hanya peringatan dan tidak menghalangi penyimpanan, perubahan, maupun cetak.</p>
                    <x-ui.button type="button" variant="secondary" id="tutup-validasi-bawah">Tutup</x-ui.button>
                </div>
            </div>
        </div>
    @endif

    {{-- Pemilih item belanja (modal Tambah). --}}
    <div id="modal-pemilih" class="fixed inset-0 z-50 hidden items-start justify-center overflow-y-auto bg-black/50 p-4 sm:p-8">
        <div class="w-full max-w-6xl rounded-xl bg-[var(--ui-surface-base)] shadow-xl">
            <div class="flex items-start justify-between gap-3 border-b border-[var(--ui-line)] px-5 py-4">
                <div>
                    <h3 class="text-base font-bold text-[var(--ui-fg-strong)]">Pilih Item Belanja</h3>
                    <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Sisa adalah sisa JUMLAH item: volume rencana triwulan dikurangi yang sudah terealisasi di BKU dan sudah dialokasikan rencana lain (dihitung dari sisa rupiah ÷ harga satuan). Isi Jlh Rencana; Total terhitung dari harga satuan dan tidak boleh melebihi sisa.</p>
                </div>
                <button type="button" id="tutup-pemilih" class="text-xl leading-none text-[var(--ui-fg-muted)] hover:text-[var(--ui-fg-strong)]" aria-label="Tutup">×</button>
            </div>
            @if($candidates === [])
                <p class="px-5 py-6 text-sm text-[var(--ui-fg-muted)]">Tidak ada item anggaran pada bulan cakupan dokumen ini di data ARKAS. Pastikan sinkronisasi ARKAS sudah berjalan untuk tahun dan sumber dana aktif.</p>
            @else
                <form method="POST" action="{{ route('spj.periodic-reports.rpd.plan-form', $document->id) }}">
                    @csrf
                    <div class="border-b border-[var(--ui-line)] px-5 py-3">
                        <input type="search" id="cari-item-pemilih" placeholder="Cari item… ketik nama barang, kode rekening, atau kegiatan" class="w-full rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2 text-sm" autocomplete="off">
                        <p id="info-cari-pemilih" class="mt-1.5 hidden text-xs text-[var(--ui-fg-muted)]"></p>
                    </div>
                    <div class="max-h-[60vh] overflow-y-auto">
                        <table class="w-full text-sm" data-pagination="none">
                            <thead class="sticky top-0 bg-[var(--ui-surface-soft)]">
                                <tr class="border-b border-[var(--ui-line)] text-left text-xs uppercase tracking-wide text-[var(--ui-fg-muted)]">
                                    <th class="px-4 py-2.5">Item Anggaran</th>
                                    <th class="px-4 py-2.5">Kategori</th>
                                    <th class="px-4 py-2.5 text-right">Sisa</th>
                                    <th class="px-4 py-2.5 text-right">Harga Satuan</th>
                                    <th class="px-4 py-2.5 text-right">Jlh Rencana</th>
                                    <th class="px-4 py-2.5 text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[var(--ui-line)]">
                                @foreach($candidates as $candidate)
                                    @php $habis = $candidate['available'] <= 0; @endphp
                                    <tr class="{{ $habis ? 'opacity-50' : '' }}" data-harga="{{ (int) $candidate['unit_price'] }}" data-sisa="{{ (int) max(0, $candidate['available']) }}" data-sisa-item="{{ $candidate['available_qty'] !== null ? rtrim(rtrim(number_format(max(0, $candidate['available_qty']), 2, '.', ''), '0'), '.') : '' }}">
                                        <td class="px-4 py-3">
                                            <label class="flex items-start gap-2">
                                                @unless($habis)
                                                    <input type="checkbox" name="pilih[]" value="{{ $candidate['source_rapbs_id'] }}" class="kotak-pilih-item mt-0.5 h-4 w-4 shrink-0">
                                                @endunless
                                                <span>
                                                    <span class="block font-semibold text-[var(--ui-fg-strong)]">{{ $candidate['description'] }}</span>
                                                    <span class="block text-xs text-[var(--ui-fg-muted)]">{{ $candidate['account_code'] }} · {{ $candidate['account_name'] }}@if($candidate['activity_name']) · {{ $candidate['activity_name'] }}@endif</span>
                                                </span>
                                            </label>
                                        </td>
                                        <td class="px-4 py-3">{{ $categories[$candidate['category_key']]['name'] }}</td>
                                        <td class="px-4 py-3 text-right font-semibold">@if($candidate['available_qty'] !== null){{ rtrim(rtrim(number_format(max(0, $candidate['available_qty']), 2, ',', '.'), '0'), ',') }}@if($candidate['unit'])<span class="block text-xs font-normal text-[var(--ui-fg-muted)]">{{ $candidate['unit'] }}</span>@endif@else—@endif@if($habis)<span class="block text-xs font-normal text-[var(--ui-fg-muted)]">Habis / sudah terpakai</span>@endif</td>
                                        <td class="px-4 py-3 text-right">{{ $candidate['unit_price'] > 0 ? number_format($candidate['unit_price'], 0, ',', '.') : '—' }}</td>
                                        <td class="px-4 py-3 text-right">
                                            @unless($habis)
                                                @if($candidate['unit_price'] > 0)
                                                    <input type="number" name="volume[{{ $candidate['source_rapbs_id'] }}]" value="0" min="0" step="any" class="isian-volume-item w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                                    <span class="block text-xs text-[var(--ui-fg-muted)]">{{ $candidate['unit'] }}</span>
                                                    <span class="peringatan-sisa-item block text-xs font-semibold text-red-600 hidden"></span>
                                                @else
                                                    <span class="text-xs text-[var(--ui-fg-muted)]">Isi total di kanan</span>
                                                @endif
                                            @endunless
                                        </td>
                                        <td class="px-4 py-3 text-right">
                                            @unless($habis)
                                                @if($candidate['unit_price'] > 0)
                                                    <span class="total-item font-semibold">0</span>
                                                @else
                                                    <input type="number" name="jumlah[{{ $candidate['source_rapbs_id'] }}]" value="0" min="0" step="1" class="isian-jumlah-item w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                                @endif
                                            @endunless
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p id="pesan-cari-kosong-pemilih" class="hidden px-5 py-6 text-sm text-[var(--ui-fg-muted)]">Tidak ada item yang cocok dengan pencarian.</p>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] px-5 py-4">
                        <p class="text-sm">Total pilihan: <strong id="total-pilihan">Rp 0</strong></p>
                        <div class="flex gap-2">
                            <x-ui.button type="button" variant="secondary" id="batal-pemilih">Batal</x-ui.button>
                            <x-ui.button type="submit">Masukkan ke Rencana</x-ui.button>
                        </div>
                    </div>
                </form>
            @endif
        </div>
    </div>

    <script>
        var modal = document.getElementById('modal-pemilih');
        function bukaPemilih() { modal.classList.remove('hidden'); modal.classList.add('flex'); }
        function tutupPemilih() { modal.classList.add('hidden'); modal.classList.remove('flex'); }
        document.getElementById('tombol-tambah-rencana').addEventListener('click', bukaPemilih);
        document.getElementById('tutup-pemilih').addEventListener('click', tutupPemilih);
        var batal = document.getElementById('batal-pemilih');
        if (batal) { batal.addEventListener('click', tutupPemilih); }
        modal.addEventListener('click', function (e) { if (e.target === modal) { tutupPemilih(); } });

        function formatRupiah(n) { return 'Rp ' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function segarkanBaris(row) {
            var harga = Number(row.dataset.harga || 0);
            var volumeInput = row.querySelector('.isian-volume-item');
            var jumlahInput = row.querySelector('.isian-jumlah-item');
            var totalEl = row.querySelector('.total-item');
            var total = 0;
            if (harga > 0 && volumeInput) {
                total = Number(volumeInput.value || 0) * harga;
                if (totalEl) { totalEl.textContent = Math.round(total).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
                var peringatan = row.querySelector('.peringatan-sisa-item');
                if (peringatan) {
                    var sisaItem = row.dataset.sisaItem === '' || row.dataset.sisaItem === undefined ? null : Number(row.dataset.sisaItem);
                    var melebihiItem = sisaItem !== null && Number(volumeInput.value || 0) > sisaItem + 0.000001;
                    peringatan.classList.toggle('hidden', !melebihiItem);
                    if (melebihiItem) {
                        peringatan.textContent = 'Melebihi sisa item (' + sisaItem.toLocaleString('id-ID', { maximumFractionDigits: 2 }) + ')';
                    }
                }
            } else if (jumlahInput) {
                total = Number(jumlahInput.value || 0);
            }
            return total;
        }
        function segarkanTotal() {
            var grand = 0;
            document.querySelectorAll('#modal-pemilih tbody tr').forEach(function (row) { grand += segarkanBaris(row); });
            var el = document.getElementById('total-pilihan');
            if (el) { el.textContent = formatRupiah(grand); }
        }
        // Centang mengikuti isian HANYA saat pengguna mengetik jumlah;
        // klik centang manual tidak boleh dibatalkan oleh hitung ulang.
        document.querySelectorAll('.isian-volume-item, .isian-jumlah-item').forEach(function (input) {
            input.addEventListener('input', function () {
                var row = input.closest('tr');
                if (row) {
                    var box = row.querySelector('.kotak-pilih-item');
                    if (box) { box.checked = segarkanBaris(row) > 0; }
                }
                segarkanTotal();
            });
        });
        document.querySelectorAll('.kotak-pilih-item').forEach(function (box) {
            box.addEventListener('change', function () {
                var row = box.closest('tr');
                var v = row.querySelector('.isian-volume-item');
                var j = row.querySelector('.isian-jumlah-item');
                if (box.checked) {
                    // Centang = Jlh Rencana terisi otomatis seluruh sisa item
                    // (volume bagi item berharga satuan; jumlah rupiah bagi
                    // item tanpa harga satuan).
                    if (v && row.dataset.sisaItem) { v.value = row.dataset.sisaItem; }
                    if (j) { j.value = row.dataset.sisa || 0; }
                } else {
                    // Lepas centang = Jlh Rencana kembali 0.
                    if (v) { v.value = 0; }
                    if (j) { j.value = 0; }
                }
                segarkanTotal();
            });
        });

        // Pencarian item pada modal pemilih: saring baris menurut
        // nama/kode/kegiatan tanpa memuat ulang halaman.
        var cariPemilih = document.getElementById('cari-item-pemilih');
        if (cariPemilih) {
            cariPemilih.addEventListener('input', function () {
                var kata = cariPemilih.value.trim().toLowerCase();
                var baris = document.querySelectorAll('#modal-pemilih tbody tr');
                var tampil = 0;
                baris.forEach(function (row) {
                    var cocok = kata === '' || row.textContent.toLowerCase().includes(kata);
                    row.style.display = cocok ? '' : 'none';
                    if (cocok) { tampil += 1; }
                });
                var info = document.getElementById('info-cari-pemilih');
                if (info) {
                    info.classList.toggle('hidden', kata === '');
                    info.textContent = 'Menampilkan ' + tampil + ' dari ' + baris.length + ' item';
                }
                var kosong = document.getElementById('pesan-cari-kosong-pemilih');
                if (kosong) { kosong.classList.toggle('hidden', tampil !== 0); }
            });
        }
    </script>

    @if(($validation['different_count'] ?? 0) > 0)
        @php
            $dataValidasi = [];
            foreach ($document->plans as $plan) {
                foreach ($plan->items as $allocation) {
                    $issuesValidasi = $validation['items'][$allocation->id]['issues'] ?? [];
                    if ($issuesValidasi !== []) {
                        $dataValidasi[$allocation->id] = [
                            'description' => $allocation->description,
                            'account_code' => $allocation->account_code,
                            'issues' => $issuesValidasi,
                        ];
                    }
                }
            }
        @endphp
        <script>
            var dataValidasi = @json($dataValidasi);
            var labelValidasi = {
                missing: 'Tidak ditemukan di ARKAS',
                account_code: 'Kode rekening berubah',
                unit_price: 'Harga satuan berubah',
                plan: 'Rencana ARKAS berubah',
                exceeds: 'Melebihi rencana ARKAS'
            };
            var modalValidasi = document.getElementById('modal-validasi');
            function escValidasi(s) { var d = document.createElement('div'); d.textContent = String(s ?? ''); return d.innerHTML; }
            function bukaValidasi(judul, ids) {
                document.getElementById('judul-validasi').textContent = judul;
                var html = '';
                ids.forEach(function (id) {
                    var item = dataValidasi[id];
                    if (!item) { return; }
                    html += '<div class="mb-4 last:mb-0"><p class="text-sm font-semibold text-[var(--ui-fg-strong)]">' + escValidasi(item.description) + '</p>';
                    html += '<p class="text-xs text-[var(--ui-fg-muted)]">' + escValidasi(item.account_code) + '</p><ul class="mt-1.5 space-y-1.5">';
                    item.issues.forEach(function (issue) {
                        var pesan = String(issue.message || '');
                        ['Kode rekening berubah: ', 'Harga satuan berubah: ', 'Rencana ARKAS berubah: ', 'Jumlah rencana ARKAS berubah: '].forEach(function (awalan) {
                            if (pesan.startsWith(awalan)) { pesan = pesan.slice(awalan.length); }
                        });
                        html += '<li class="text-sm"><span class="font-semibold text-[var(--text-comfort-warning)]">' + escValidasi(labelValidasi[issue.type] || 'Perbedaan') + ':</span> ' + escValidasi(pesan) + '</li>';
                    });
                    html += '</ul></div>';
                });
                document.getElementById('isi-validasi').innerHTML = html;
                modalValidasi.classList.remove('hidden');
                modalValidasi.classList.add('flex');
            }
            function tutupValidasi() { modalValidasi.classList.add('hidden'); modalValidasi.classList.remove('flex'); }
            document.querySelectorAll('.tombol-validasi').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    bukaValidasi(btn.dataset.judul || '', (btn.dataset.itemIds || '').split(',').filter(Boolean));
                });
            });
            document.getElementById('tutup-validasi').addEventListener('click', tutupValidasi);
            document.getElementById('tutup-validasi-bawah').addEventListener('click', tutupValidasi);
            modalValidasi.addEventListener('click', function (e) { if (e.target === modalValidasi) { tutupValidasi(); } });
        </script>
    @endif

    <script>
        // Seret & letakkan baris rencana belanja di dalam grup
        // kategorinya: urutan DOM baru dikirim ke server dan
        // disimpan sebagai sort_order, sehingga cetak dinas dan
        // Excel mengikuti urutan yang sama. Hasil simpan dilaporkan
        // sebagai toast berhasil/galat (window.tampilToast dari
        // partial tabel-form::modal_konfirmasi).
        (function () {
            var tokenInput = document.querySelector('input[name="_token"]');
            var dragged = null;

            function renumber(group) {
                group.querySelectorAll('.baris-rencana').forEach(function (row, i) {
                    var no = row.querySelector('.nomor-urut-rencana');
                    if (no) { no.textContent = (i + 1) + '.'; }
                });
            }

            function gagal(pesan) {
                if (window.tampilToast) { window.tampilToast(pesan, 'galat'); }
                // Beri waktu toast terbaca, lalu muat ulang agar
                // urutan yang tampil kembali sama dengan server.
                setTimeout(function () { window.location.reload(); }, 1600);
            }

            function saveOrder(group) {
                var ids = Array.prototype.map.call(group.querySelectorAll('.baris-rencana'), function (row) {
                    return Number(row.dataset.rencanaId);
                });
                fetch('{{ route('spj.periodic-reports.rpd.plan-reorder', $document->id) }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': tokenInput ? tokenInput.value : '',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: JSON.stringify({ kategori: group.dataset.kategori, urutan: ids })
                }).then(function (res) {
                    return res.json().catch(function () { return {}; }).then(function (data) {
                        return { ok: res.ok && !!data.ok, pesan: data.pesan };
                    });
                }).then(function (hasil) {
                    if (hasil.ok) {
                        if (window.tampilToast) { window.tampilToast('Urutan rencana belanja tersimpan.', 'sukses'); }
                    } else {
                        gagal(hasil.pesan || 'Urutan gagal disimpan.');
                    }
                }).catch(function () {
                    gagal('Urutan gagal disimpan.');
                });
            }

            document.querySelectorAll('.grup-rencana').forEach(function (group) {
                group.querySelectorAll('.baris-rencana').forEach(function (row) {
                    var handle = row.querySelector('.pegangan-seret');
                    if (!handle) { return; }
                    // Baris hanya bisa diseret lewat pegangannya, agar
                    // klik Ubah/Hapus dan lipatan rincian tidak terganggu.
                    handle.addEventListener('mousedown', function () { row.draggable = true; });
                    handle.addEventListener('mouseup', function () { if (!dragged) { row.draggable = false; } });
                    row.addEventListener('dragstart', function (e) {
                        dragged = row;
                        e.dataTransfer.effectAllowed = 'move';
                        e.dataTransfer.setData('text/plain', row.dataset.rencanaId);
                        row.classList.add('opacity-50');
                    });
                    row.addEventListener('dragend', function () {
                        row.classList.remove('opacity-50');
                        row.draggable = false;
                        if (dragged) { renumber(group); saveOrder(group); }
                        dragged = null;
                    });
                    row.addEventListener('dragover', function (e) {
                        if (!dragged || dragged === row || dragged.parentElement !== group) { return; }
                        e.preventDefault();
                        var rect = row.getBoundingClientRect();
                        var after = (e.clientY - rect.top) > rect.height / 2;
                        group.insertBefore(dragged, after ? row.nextSibling : row);
                    });
                });
            });
        })();
    </script>

    <script>
        // Tombol Rincian di samping pegangan seret: membuka/menutup
        // panel rincian item anggaran pada baris rencana itu.
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.tombol-rincian');
            if (!btn) { return; }
            var row = btn.closest('.baris-rencana');
            var panel = row ? row.querySelector('.panel-rincian') : null;
            if (!panel) { return; }
            var terbuka = panel.classList.toggle('hidden') === false;
            btn.setAttribute('aria-expanded', terbuka ? 'true' : 'false');
            var panah = btn.querySelector('.panah-rincian');
            if (panah) { panah.classList.toggle('rotate-180', terbuka); }
        });
    </script>

    <script>
        // Isian uang berpola ribuan pada panel Kepala Dokumen:
        // tampil "1.000.000" (Intl id-ID, pola accounting() halaman
        // SPJ), terkirim sebagai angka murni (pola parseAccounting()).
        (function () {
            var formatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
            function parse(value) {
                var digits = String(value ?? '').replace(/[^0-9]/g, '');
                return digits === '' ? 0 : Number(digits);
            }
            document.querySelectorAll('[data-uang-ribuan]').forEach(function (input) {
                input.addEventListener('input', function () {
                    var caret = input.selectionStart ?? input.value.length;
                    var digitsBeforeCaret = input.value.slice(0, caret).replace(/[^0-9]/g, '').length;
                    input.value = formatter.format(parse(input.value));
                    var pos = 0, seen = 0;
                    while (pos < input.value.length && seen < digitsBeforeCaret) {
                        if (/[0-9]/.test(input.value[pos])) { seen++; }
                        pos++;
                    }
                    input.setSelectionRange(pos, pos);
                });
                input.addEventListener('blur', function () {
                    input.value = formatter.format(parse(input.value));
                });
                var form = input.closest('form');
                if (form) {
                    form.addEventListener('submit', function () {
                        input.value = String(parse(input.value));
                    });
                }
            });
        })();
    </script>

        @include('tabel-form::modal_konfirmasi')
</x-layouts.tailwind-app>
