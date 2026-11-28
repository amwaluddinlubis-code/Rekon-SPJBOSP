<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="{{ $plan ? 'Ubah Rencana Belanja' : 'Susun Rencana Belanja' }}"
            subtitle="Item terpilih di bawah ini menjadi satu baris rencana. Isi rincian belanjanya secara manual — satu pembelian dapat menggabungkan beberapa item anggaran — lalu lengkapi penerima dan cara bayar."
            kicker="RPD PENGAJUAN {{ $document->quarter_label }}"
        />

        <div>
            <a href="{{ route('spj.periodic-reports.rpd.show', $document->id) }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Kembali ke Dokumen RPD</a>
        </div>

        <div id="wadah-toast">{!! flash_toast() !!}</div>

        <form method="POST" action="{{ $plan ? route('spj.periodic-reports.rpd.plan-update', [$document->id, $plan->id]) : route('spj.periodic-reports.rpd.plan-store', $document->id) }}" class="space-y-6">
            @csrf

            <section class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
                <div class="border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
                    <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Item Terpilih</h3>
                    <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Kategori baris rencana: <strong>{{ $categories[$categoryKey]['no'] }} {{ $categories[$categoryKey]['name'] }}</strong> (ditentukan dari item terpilih; kategori campuran mengikuti item beralokasi terbesar).</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-[var(--ui-line)] text-left text-xs uppercase tracking-wide text-[var(--ui-fg-muted)]">
                                <th class="px-4 py-2.5">Item Anggaran</th>
                                <th class="px-4 py-2.5">Kategori</th>
                                <th class="px-4 py-2.5 text-right">Harga Satuan</th>
                                <th class="px-4 py-2.5 text-right">Jlh Rencana</th>
                                <th class="px-4 py-2.5 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--ui-line)]">
                            @foreach($stagedItems as $staged)
                                <tr>
                                    <td class="px-4 py-3">
                                        <p class="font-semibold text-[var(--ui-fg-strong)]">{{ $staged['description'] }}</p>
                                        <p class="text-xs text-[var(--ui-fg-muted)]">{{ $staged['account_code'] }} · {{ $staged['account_name'] }}</p>
                                        <input type="hidden" name="pilih[]" value="{{ $staged['source_rapbs_id'] }}">
                                        <input type="hidden" name="volume[{{ $staged['source_rapbs_id'] }}]" value="{{ $staged['volume'] }}">
                                        <input type="hidden" name="jumlah[{{ $staged['source_rapbs_id'] }}]" value="{{ (int) $staged['amount'] }}">
                                    </td>
                                    <td class="px-4 py-3">{{ $categories[$staged['category_key']]['name'] }}</td>
                                    <td class="px-4 py-3 text-right">{{ $staged['unit_price'] > 0 ? number_format($staged['unit_price'], 0, ',', '.') : '—' }}</td>
                                    <td class="px-4 py-3 text-right">{{ $staged['volume'] > 0 ? rtrim(rtrim(number_format($staged['volume'], 2, ',', '.'), '0'), ',') . ' ' . $staged['unit'] : '—' }}</td>
                                    <td class="px-4 py-3 text-right font-semibold">{{ number_format($staged['amount'], 0, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-[var(--ui-line)] bg-[var(--ui-surface-soft)]">
                                <td colspan="4" class="px-4 py-3 text-right font-bold">Jumlah (otomatis dari item terpilih)</td>
                                <td class="px-4 py-3 text-right font-bold">Rp {{ number_format(collect($stagedItems)->sum('amount'), 0, ',', '.') }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            <section class="rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)] p-4 sm:p-5">
                <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Isian Baris Rencana</h3>
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <x-ui.field label="Rincian Belanja" name="description" hint="Tulis uraian pembelian sebagaimana akan tercetak pada format dinas.">
                        <x-ui.input name="description" required maxlength="255" value="{{ $plan?->description }}" placeholder="Mis. Pembelian ATK dan Konsumsi Rapat" />
                    </x-ui.field>
                    <x-ui.field label="Cara Bayar" name="payment_type">
                        <x-ui.select name="payment_type">
                            <option value="non_tunai" @selected($defaultPayment === 'non_tunai')>Non Tunai</option>
                            <option value="tunai" @selected($defaultPayment === 'tunai')>Tunai</option>
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.field label="Nomor VA / Rekening Penerima" name="recipient_account_number" hint="Kolom oranye pada format dinas. Wajib untuk pembayaran Non Tunai.">
                        <x-ui.input name="recipient_account_number" class="isian-nomor-rekening" maxlength="80" value="{{ $plan?->recipient_account_number }}" />
                    </x-ui.field>
                    <x-ui.field label="Nama Rekening Penerima" name="recipient_account_name" hint="Kolom oranye pada format dinas. Nama yang pernah dipakai akan diingat nomor rekeningnya.">
                        <x-ui.input name="recipient_account_name" class="isian-nama-penerima" maxlength="255" value="{{ $plan?->recipient_account_name }}" list="daftar-penerima" />
                    </x-ui.field>
                </div>
                <datalist id="daftar-penerima">
                    @foreach($recipients as $recipient)
                        <option value="{{ $recipient->name }}" data-nomor="{{ $recipient->account_number }}"></option>
                    @endforeach
                </datalist>
                <div class="mt-5 flex flex-wrap gap-2">
                    <x-ui.button type="submit">Simpan</x-ui.button>
                    <x-ui.button variant="secondary" :href="route('spj.periodic-reports.rpd.show', $document->id)">Batal</x-ui.button>
                </div>
            </section>
        </form>
    </div>

    <script>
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
