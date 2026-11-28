<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="RPD Pengajuan {{ $document->quarter_label }}"
            subtitle="Bulan cakupan: {{ $monthNames[$document->start_month - 1] }}, {{ $monthNames[$document->start_month] }}, {{ $monthNames[$document->start_month + 1] }}. Pilih item yang masih bersisa dari RPD triwulan, sesuaikan jumlah penarikannya, lalu lengkapi nomor rekening penerima (kolom oranye pada format dinas)."
            kicker="RPD PENGAJUAN PENCAIRAN"
        />

        <div class="flex flex-wrap items-center gap-4">
            <a href="{{ route('spj.periodic-reports.rpd.index') }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Daftar Dokumen RPD</a>
            <a href="{{ route('spj.periodic-reports.rpd.print', $document->id) }}" target="_blank" rel="noopener" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">Cetak Format Dinas</a>
            <a href="{{ route('spj.periodic-reports.rpd.excel', $document->id) }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">Unduh Excel (Softcopy Dinas)</a>
        </div>

        <div id="wadah-toast">{!! flash_toast() !!}</div>

        {{-- Kepala dokumen: kebutuhan beku per bulan + tanda tangan. --}}
        <section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4 sm:p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Kepala Dokumen</h3>
                    <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Kebutuhan RKAS per bulan dibekukan dari ARKAS saat dokumen dibuat. Sunting bila RKAS dinas berbeda, atau segarkan dari data ARKAS terbaru.</p>
                </div>
                <form method="POST" action="{{ route('spj.periodic-reports.rpd.refresh', $document->id) }}">
                    @csrf
                    <x-ui.button type="submit" variant="secondary">Segarkan Kebutuhan dari ARKAS</x-ui.button>
                </form>
            </div>
            <form method="POST" action="{{ route('spj.periodic-reports.rpd.header', $document->id) }}" class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @csrf
                <x-ui.field label="Label Triwulan" name="quarter_label">
                    <x-ui.input name="quarter_label" required maxlength="40" value="{{ $document->quarter_label }}" />
                </x-ui.field>
                @foreach($document->months() as $i => $month)
                    <x-ui.field label="RKAS Bulan {{ $monthNames[$month - 1] }}" name="need_month_{{ $i + 1 }}">
                        <x-ui.input type="number" name="need_month_{{ $i + 1 }}" min="0" step="1" value="{{ (int) $document->monthNeeds()[$i] }}" />
                    </x-ui.field>
                @endforeach
                <x-ui.field label="Tempat Tanda Tangan" name="sign_place">
                    <x-ui.input name="sign_place" maxlength="120" value="{{ $document->sign_place }}" />
                </x-ui.field>
                <x-ui.field label="Tanggal Tanda Tangan" name="sign_date">
                    <x-ui.input type="date" name="sign_date" value="{{ $document->sign_date?->toDateString() }}" />
                </x-ui.field>
                <div class="flex items-end gap-3">
                    <x-ui.button type="submit">Simpan Kepala Dokumen</x-ui.button>
                    <p class="pb-2 text-xs text-[var(--ui-fg-muted)]">Total kebutuhan: <strong class="text-[var(--ui-fg-strong)]">Rp {{ number_format(array_sum($document->monthNeeds()), 0, ',', '.') }}</strong></p>
                </div>
            </form>
        </section>

        {{-- Rekap berjalan. --}}
        <section class="grid gap-4 sm:grid-cols-3">
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Total Pengajuan</p>
                <p class="mt-1 text-xl font-bold text-[var(--ui-fg-strong)]">Rp {{ number_format($recap['grand'], 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">{{ $document->items->count() }} item terpilih</p>
            </div>
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Tunai</p>
                <p class="mt-1 text-xl font-bold text-[var(--ui-fg-strong)]">Rp {{ number_format($recap['cash'], 0, ',', '.') }}</p>
            </div>
            <div class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4">
                <p class="text-xs font-bold uppercase tracking-wide text-[var(--ui-fg-muted)]">Non Tunai</p>
                <p class="mt-1 text-xl font-bold text-[var(--ui-fg-strong)]">Rp {{ number_format($recap['non_cash'], 0, ',', '.') }}</p>
                <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Baris Non Tunai wajib punya nomor rekening + nama penerima sebelum diserahkan.</p>
            </div>
        </section>

        {{-- Item terpilih per kategori dinas. --}}
        <section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4 sm:p-5">
            <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Item Terpilih</h3>
            <datalist id="daftar-penerima">
                @foreach($recipients as $recipient)
                    <option value="{{ $recipient->name }}" data-nomor="{{ $recipient->account_number }}"></option>
                @endforeach
            </datalist>
            @if($document->items->isEmpty())
                <p class="mt-3 text-sm text-[var(--ui-fg-muted)]">Belum ada item. Pilih dari daftar kandidat di bawah — hanya item yang masih bersisa yang dapat ditambahkan.</p>
            @endif
            @foreach($recap['categories'] as $key => $group)
                @if($group['items'] !== [])
                    <div class="mt-5">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-[var(--ui-line)] pb-2">
                            <h4 class="text-sm font-bold text-[var(--ui-fg-strong)]">{{ $categories[$key]['no'] }} {{ $group['label'] }}</h4>
                            <p class="text-sm font-semibold">Subtotal: Rp {{ number_format($group['total'], 0, ',', '.') }}</p>
                        </div>
                        <div class="divide-y divide-[var(--ui-line)]">
                            @foreach($group['items'] as $item)
                                <div class="py-3">
                                    <div class="flex flex-wrap items-start justify-between gap-2">
                                        <div>
                                            <p class="text-sm font-semibold text-[var(--ui-fg-strong)]">{{ $item->description }}</p>
                                            <p class="text-xs text-[var(--ui-fg-muted)]">{{ $item->account_code }} · {{ $item->account_name }} · Rencana Rp {{ number_format($item->plan_amount, 0, ',', '.') }} · Sudah BKU Rp {{ number_format($item->realized_amount, 0, ',', '.') }}</p>
                                        </div>
                                        <form method="POST" action="{{ route('spj.periodic-reports.rpd.remove-item', [$document->id, $item->id]) }}" onsubmit="return confirm('Hapus item ini dari dokumen?')">
                                            @csrf
                                            <button type="submit" class="text-sm font-semibold text-red-600 hover:underline">Hapus</button>
                                        </form>
                                    </div>
                                    <form method="POST" action="{{ route('spj.periodic-reports.rpd.update-item', [$document->id, $item->id]) }}" class="mt-2 grid gap-3 md:grid-cols-2 xl:grid-cols-6">
                                        @csrf
                                        <x-ui.field label="Jumlah Penarikan (Rp)" name="requested_amount_{{ $item->id }}">
                                            <x-ui.input type="number" name="requested_amount" min="0" step="1" value="{{ (int) $item->requested_amount }}" required />
                                        </x-ui.field>
                                        <x-ui.field label="Kategori Dinas" name="category_key_{{ $item->id }}">
                                            <x-ui.select name="category_key">
                                                @foreach($categories as $categoryKey => $category)
                                                    <option value="{{ $categoryKey }}" @selected($item->category_key === $categoryKey)>{{ $category['no'] }} {{ $category['name'] }}</option>
                                                @endforeach
                                            </x-ui.select>
                                        </x-ui.field>
                                        <x-ui.field label="Cara Bayar" name="payment_type_{{ $item->id }}">
                                            <x-ui.select name="payment_type">
                                                <option value="non_tunai" @selected($item->payment_type === 'non_tunai')>Non Tunai</option>
                                                <option value="tunai" @selected($item->payment_type === 'tunai')>Tunai</option>
                                            </x-ui.select>
                                        </x-ui.field>
                                        <x-ui.field label="Nomor VA / Rekening Penerima" name="recipient_account_number_{{ $item->id }}">
                                            <x-ui.input name="recipient_account_number" class="isian-nomor-rekening" maxlength="80" value="{{ $item->recipient_account_number }}" placeholder="Kolom oranye" />
                                        </x-ui.field>
                                        <x-ui.field label="Nama Rekening Penerima" name="recipient_account_name_{{ $item->id }}">
                                            <x-ui.input name="recipient_account_name" class="isian-nama-penerima" maxlength="255" value="{{ $item->recipient_account_name }}" list="daftar-penerima" placeholder="Kolom oranye" />
                                        </x-ui.field>
                                        <div class="flex items-end">
                                            <x-ui.button type="submit" variant="secondary">Simpan Item</x-ui.button>
                                        </div>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            @endforeach
        </section>

        {{-- Kandidat: item RPD triwulan dari cermin ARKAS. --}}
        <section class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
            <div class="border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
                <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Pilih Item dari RPD Triwulan</h3>
                <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Tersedia = Rencana triwulan − Sudah terealisasi di BKU − Sudah diajukan pada dokumen RPD lain. Item yang habis tidak dapat dipilih. Jumlah boleh dikecilkan dari sisa tersedia.</p>
            </div>
            @if($candidates->isEmpty())
                <p class="px-4 py-6 text-sm text-[var(--ui-fg-muted)]">Tidak ada item anggaran pada bulan cakupan dokumen ini di data ARKAS. Pastikan sinkronisasi ARKAS sudah berjalan untuk tahun dan sumber dana aktif.</p>
            @else
                <form method="POST" action="{{ route('spj.periodic-reports.rpd.add-items', $document->id) }}">
                    @csrf
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-[var(--ui-line)] text-left text-xs uppercase tracking-wide text-[var(--ui-fg-muted)]">
                                    <th class="px-4 py-2.5">Pilih</th>
                                    <th class="px-4 py-2.5">Item Anggaran</th>
                                    <th class="px-4 py-2.5">Kategori</th>
                                    <th class="px-4 py-2.5 text-right">Rencana</th>
                                    <th class="px-4 py-2.5 text-right">Sudah BKU</th>
                                    <th class="px-4 py-2.5 text-right">Diajukan Lain</th>
                                    <th class="px-4 py-2.5 text-right">Tersedia</th>
                                    <th class="px-4 py-2.5 text-right">Jumlah Diajukan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[var(--ui-line)]">
                                @foreach($candidates as $candidate)
                                    @php $habis = $candidate['available'] <= 0; @endphp
                                    <tr class="{{ $habis ? 'opacity-50' : '' }}">
                                        <td class="px-4 py-3">
                                            @unless($habis)
                                                <input type="checkbox" name="pilih[]" value="{{ $candidate['source_rapbs_id'] }}" class="h-4 w-4 kotak-pilih-item">
                                            @endunless
                                        </td>
                                        <td class="px-4 py-3">
                                            <p class="font-semibold text-[var(--ui-fg-strong)]">{{ $candidate['description'] }}</p>
                                            <p class="text-xs text-[var(--ui-fg-muted)]">{{ $candidate['account_code'] }} · {{ $candidate['account_name'] }}@if($candidate['activity_name']) · {{ $candidate['activity_name'] }}@endif</p>
                                        </td>
                                        <td class="px-4 py-3">{{ $categories[$candidate['category_key']]['name'] }}</td>
                                        <td class="px-4 py-3 text-right">{{ number_format($candidate['plan'], 0, ',', '.') }}</td>
                                        <td class="px-4 py-3 text-right">{{ number_format($candidate['realized'], 0, ',', '.') }}</td>
                                        <td class="px-4 py-3 text-right">{{ number_format($candidate['claimed'], 0, ',', '.') }}</td>
                                        <td class="px-4 py-3 text-right font-semibold">{{ number_format(max(0, $candidate['available']), 0, ',', '.') }}</td>
                                        <td class="px-4 py-3 text-right">
                                            @if($habis)
                                                <span class="text-xs font-semibold text-[var(--ui-fg-muted)]">Habis / sudah terpakai</span>
                                            @else
                                                <input type="number" name="jumlah[{{ $candidate['source_rapbs_id'] }}]" value="{{ (int) $candidate['available'] }}" min="0" max="{{ (int) $candidate['available'] }}" step="1" class="isian-jumlah-item w-36 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="border-t border-[var(--ui-line)] px-4 py-3">
                        <x-ui.button type="submit">Tambahkan Item Terpilih</x-ui.button>
                    </div>
                </form>
            @endif
        </section>
    </div>

    <script>
        // Mengisi jumlah pada baris kandidat ikut mencentang itemnya.
        document.querySelectorAll('.isian-jumlah-item').forEach(function (input) {
            input.addEventListener('input', function () {
                var row = input.closest('tr');
                var box = row ? row.querySelector('.kotak-pilih-item') : null;
                if (box) { box.checked = Number(input.value) > 0; }
            });
        });
        // Memilih nama penerima yang sudah dikenal mengisi nomor rekeningnya.
        document.querySelectorAll('.isian-nama-penerima').forEach(function (input) {
            input.addEventListener('change', function () {
                var option = document.querySelector('#daftar-penerima option[value="' + CSS.escape(input.value) + '"]');
                if (!option) { return; }
                var form = input.closest('form');
                var nomor = form ? form.querySelector('.isian-nomor-rekening') : null;
                if (nomor && !nomor.value) { nomor.value = option.dataset.nomor || ''; }
            });
        });
    </script>
</x-layouts.tailwind-app>
