<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="RPD Pengajuan Pencairan"
            subtitle="Susun pengajuan pencairan dana BOSP ke dinas (format Rincian Penggunaan Dana) dengan memilih item RPD per triwulan yang masih bersisa — belum terealisasi di BKU dan belum diajukan pada dokumen lain — dengan jumlah penarikan yang dapat disesuaikan."
            kicker="PELAPORAN PERIODIK BOSP"
        />

        <div>
            <a href="{{ route('spj.periodic-reports.index') }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Kembali ke Laporan Periode</a>
        </div>

        <div id="wadah-toast">{!! flash_toast() !!}</div>
        {{-- Toast berhasil/galat memakai gaya + skrip paket tabel-form
             (window.tampilToast), sama seperti halaman Sub Kertas Kerja. --}}
        <link rel="stylesheet" href="{{ asset('vendor/tabel-form/tabel-form.css') }}">


        <section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4 sm:p-5">
            <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Buat Dokumen Baru</h3>
            <p class="mt-1 text-xs text-[var(--ui-fg-muted)]">Kebutuhan RKAS per bulan dibekukan otomatis dari data ARKAS saat dokumen dibuat; isinya dapat disunting dan disegarkan lagi di halaman kerja.</p>
            <form method="POST" action="{{ route('spj.periodic-reports.rpd.store') }}" class="mt-4 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                @csrf
                <x-ui.field label="Label Triwulan" name="quarter_label" hint="Sesuai jadwal pengajuan dinas, mis. III ( TIGA ).">
                    <x-ui.input name="quarter_label" required maxlength="40" placeholder="III ( TIGA )" list="label-triwulan" />
                    <datalist id="label-triwulan">
                        <option value="I ( SATU )"></option>
                        <option value="II ( DUA )"></option>
                        <option value="III ( TIGA )"></option>
                        <option value="IV ( EMPAT )"></option>
                    </datalist>
                </x-ui.field>
                <x-ui.field label="Bulan Awal Cakupan" name="start_month" hint="Dokumen mencakup tiga bulan berurutan dari bulan ini.">
                    <x-ui.select name="start_month" required>
                        @foreach([1, 4, 7, 10] as $bulanAwal)
                            <option value="{{ $bulanAwal }}">{{ $monthNames[$bulanAwal - 1] }} – {{ $monthNames[$bulanAwal + 1] }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Tempat Tanda Tangan" name="sign_place">
                    <x-ui.input name="sign_place" maxlength="120" value="{{ $defaultPlace }}" />
                </x-ui.field>
                <x-ui.field label="Tanggal Tanda Tangan" name="sign_date">
                    <x-ui.input type="date" name="sign_date" value="{{ now()->toDateString() }}" />
                </x-ui.field>
                <div class="md:col-span-2 xl:col-span-4">
                    <x-ui.button type="submit">Buat Dokumen</x-ui.button>
                </div>
            </form>
        </section>

        <section class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
            <div class="border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
                <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Dokumen pada Konteks Aktif</h3>
                <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">{{ $documents->count() }} dokumen · tahun anggaran dan sumber dana mengikuti konteks aktif di atas.</p>
            </div>
            @if($documents->isEmpty())
                <p class="px-4 py-6 text-sm text-[var(--ui-fg-muted)]">Belum ada dokumen. Buat dokumen pertama lewat formulir di atas.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-[var(--ui-line)] text-left text-xs uppercase tracking-wide text-[var(--ui-fg-muted)]">
                                <th class="px-4 py-2.5">Triwulan</th>
                                <th class="px-4 py-2.5">Bulan Cakupan</th>
                                <th class="px-4 py-2.5 text-right">RKAS</th>
                                <th class="px-4 py-2.5 text-right">Rencana Belanja</th>
                                <th class="px-4 py-2.5 text-right">Sisa</th>
                                <th class="px-4 py-2.5">Dibuat</th>
                                <th class="px-4 py-2.5">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--ui-line)]">
                            @foreach($documents as $document)
                                @php $rkasDokumen = array_sum($document->monthNeeds()); $rencanaDokumen = (float) $document->plans_sum_amount; @endphp
                                <tr>
                                    <td class="px-4 py-3 font-semibold text-[var(--ui-fg-strong)]">{{ $document->quarter_label }}</td>
                                    <td class="px-4 py-3">{{ $monthNames[$document->start_month - 1] }} – {{ $monthNames[$document->start_month + 1] }}</td>
                                    <td class="px-4 py-3 text-right">{{ number_format($rkasDokumen, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">{{ number_format($rencanaDokumen, 0, ',', '.') }}<span class="block text-xs font-normal text-[var(--ui-fg-muted)]">{{ $document->plans_count }} baris rencana</span></td>
                                    <td class="px-4 py-3 text-right">{{ number_format($rkasDokumen - $rencanaDokumen, 0, ',', '.') }}</td>
                                    <td class="px-4 py-3 text-[var(--ui-fg-muted)]">{{ $document->created_at?->format('d-m-Y H:i') }}</td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <a href="{{ route('spj.periodic-reports.rpd.show', $document->id) }}" class="font-semibold text-[var(--ui-accent)] hover:underline">Buka</a>
                                            <a href="{{ route('spj.periodic-reports.rpd.print', $document->id) }}" target="_blank" rel="noopener" class="font-semibold text-[var(--ui-accent)] hover:underline">Cetak</a>
                                            <a href="{{ route('spj.periodic-reports.rpd.excel', $document->id) }}" class="font-semibold text-[var(--ui-accent)] hover:underline">Excel</a>
                                            <form method="POST" action="{{ route('spj.periodic-reports.rpd.destroy', $document->id) }}" onsubmit="return confirm('Hapus dokumen RPD {{ $document->quarter_label }}? Item di dalamnya bebas diajukan lagi pada dokumen lain.')">
                                                @csrf
                                                <button type="submit" class="font-semibold text-red-600 hover:underline">Hapus</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

        @include('tabel-form::modal_konfirmasi')
</x-layouts.tailwind-app>
