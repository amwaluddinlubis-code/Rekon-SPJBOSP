<x-layouts.tailwind-app>
    <div class="space-y-6">
        <x-page-header
            title="{{ $plan ? 'Ubah Rencana Belanja' : 'Susun Rencana Belanja' }}"
            subtitle="Item di bawah ini menjadi satu baris rencana. Jumlah tiap item dapat diubah, item dapat dihapus, dan item lain dapat ditambahkan lewat tombol + Tambah Item di atas tabel — item tambahan masuk ke tabel yang sama dan berperilaku sama seperti item utama. Isi rincian belanjanya secara manual, lalu lengkapi penerima dan cara bayar."
            kicker="RPD PENGAJUAN {{ $document->quarter_label }}"
        />

        <div>
            <a href="{{ route('spj.periodic-reports.rpd.show', $document->id) }}" class="text-sm font-semibold text-[var(--ui-accent)] hover:underline">← Kembali ke Dokumen RPD</a>
        </div>

        <div id="wadah-toast">{!! flash_toast() !!}</div>
        {{-- Toast berhasil/galat memakai gaya + skrip paket tabel-form
             (window.tampilToast), sama seperti halaman Sub Kertas Kerja. --}}
        <link rel="stylesheet" href="{{ asset('vendor/tabel-form/tabel-form.css') }}">


        <form method="POST" action="{{ $plan ? route('spj.periodic-reports.rpd.plan-update', [$document->id, $plan->id]) : route('spj.periodic-reports.rpd.plan-store', $document->id) }}" class="space-y-6">
            @csrf

            <section class="overflow-hidden rounded-xl border border-[var(--ui-line)] bg-[var(--ui-surface-base)]">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--ui-line)] bg-[var(--ui-surface-soft)] px-4 py-3">
                    <div>
                        <h3 class="text-sm font-bold text-[var(--ui-fg-strong)]">Item Terpilih</h3>
                        <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Kategori baris rencana: <strong>{{ $categories[$categoryKey]['no'] }} {{ $categories[$categoryKey]['name'] }}</strong> (ditentukan ulang dari item terpilih saat disimpan; kategori campuran mengikuti item beralokasi terbesar). Jlh Rencana tidak boleh melebihi Sisa item.</p>
                    </div>
                    <x-ui.button type="button" variant="secondary" id="tombol-tambah-item">+ Tambah Item</x-ui.button>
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
                                <th class="px-4 py-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="badan-item-terpilih" class="divide-y divide-[var(--ui-line)]">
                            <tr id="baris-kosong" class="{{ $stagedItems === [] ? '' : 'hidden' }}">
                                <td colspan="6" class="px-4 py-6 text-center text-sm text-[var(--ui-fg-muted)]">Belum ada item terpilih. Klik + Tambah Item untuk memilih item belanja.</td>
                            </tr>
                            @foreach($stagedItems as $staged)
                                <tr class="baris-item" data-harga="{{ (int) $staged['unit_price'] }}" data-sisa-item="{{ $staged['available_qty'] !== null ? rtrim(rtrim(number_format(max(0, $staged['available_qty']), 2, '.', ''), '0'), '.') : '' }}" data-rapbs="{{ $staged['source_rapbs_id'] }}" data-deskripsi="{{ $staged['description'] }}" data-kode="{{ $staged['account_code'] }}" data-rekening="{{ $staged['account_name'] }}" data-kegiatan="{{ $staged['activity_name'] }}" data-kategori="{{ $categories[$staged['category_key']]['name'] }}" data-satuan="{{ $staged['unit'] }}" data-sisa-rp="{{ (int) max(0, $staged['available']) }}">
                                    <td class="px-4 py-3">
                                        <p class="font-semibold text-[var(--ui-fg-strong)]">{{ $staged['description'] }}</p>
                                        <p class="text-xs text-[var(--ui-fg-muted)]">{{ $staged['account_code'] }} · {{ $staged['account_name'] }}</p>
                                        <p class="text-xs text-[var(--ui-fg-muted)]">Sisa: @if($staged['available_qty'] !== null){{ rtrim(rtrim(number_format(max(0, $staged['available_qty']), 2, ',', '.'), '0'), ',') }} {{ $staged['unit'] }}@else Rp {{ number_format(max(0, $staged['available']), 0, ',', '.') }}@endif</p>
                                        <input type="hidden" name="pilih[]" value="{{ $staged['source_rapbs_id'] }}">
                                    </td>
                                    <td class="px-4 py-3">{{ $categories[$staged['category_key']]['name'] }}</td>
                                    <td class="px-4 py-3 text-right">{{ $staged['unit_price'] > 0 ? number_format($staged['unit_price'], 0, ',', '.') : '—' }}</td>
                                    <td class="px-4 py-3 text-right">
                                        @if($staged['unit_price'] > 0)
                                            <input type="number" name="volume[{{ $staged['source_rapbs_id'] }}]" value="{{ rtrim(rtrim(number_format($staged['volume'], 2, '.', ''), '0'), '.') }}" min="0" step="any" class="isian-volume w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                            <span class="block text-xs text-[var(--ui-fg-muted)]">{{ $staged['unit'] }}</span>
                                            <span class="peringatan-sisa-item block text-xs font-semibold text-red-600 hidden"></span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        @if($staged['unit_price'] > 0)
                                            <span class="total-baris font-semibold">{{ number_format($staged['amount'], 0, ',', '.') }}</span>
                                        @else
                                            <input type="number" name="jumlah[{{ $staged['source_rapbs_id'] }}]" value="{{ (int) $staged['amount'] }}" min="0" step="1" class="isian-jumlah w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <button type="button" class="tombol-hapus-baris text-sm font-semibold text-red-600 hover:underline">Hapus</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-[var(--ui-line)] bg-[var(--ui-surface-soft)]">
                                <td colspan="4" class="px-4 py-3 text-right font-bold">Jumlah (otomatis dari item terpilih)</td>
                                <td class="px-4 py-3 text-right font-bold" id="jumlah-otomatis">Rp {{ number_format(collect($stagedItems)->sum('amount'), 0, ',', '.') }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            {{-- Pemilih tambah item (modal, sama seperti pemilih Tambah utama).
                 Item yang dipilih di sini dipindahkan ke tabel Item Terpilih
                 dan sejak itu berperilaku sama seperti item utama. --}}
            <div id="modal-tambah-item" class="fixed inset-0 z-50 hidden items-start justify-center overflow-y-auto bg-black/50 p-4 sm:p-8">
                <div class="w-full max-w-6xl rounded-xl bg-[var(--ui-surface-base)] shadow-xl">
                    <div class="flex items-start justify-between gap-3 border-b border-[var(--ui-line)] px-5 py-4">
                        <div>
                            <h3 class="text-base font-bold text-[var(--ui-fg-strong)]">Pilih Item Belanja</h3>
                            <p class="mt-0.5 text-xs text-[var(--ui-fg-muted)]">Sisa adalah sisa JUMLAH item: volume rencana triwulan dikurangi yang sudah terealisasi di BKU dan sudah dialokasikan rencana lain (dihitung dari sisa rupiah ÷ harga satuan). Isi Jlh Rencana; Total terhitung dari harga satuan dan tidak boleh melebihi sisa. Klik Selesai untuk memindahkan item terpilih ke tabel Item Terpilih.</p>
                        </div>
                        <button type="button" id="tutup-tambah-item" class="text-xl leading-none text-[var(--ui-fg-muted)] hover:text-[var(--ui-fg-strong)]" aria-label="Tutup">×</button>
                    </div>
                    <div class="border-b border-[var(--ui-line)] px-5 py-3">
                        <input type="search" id="cari-item-tambah" placeholder="Cari item… ketik nama barang, kode rekening, atau kegiatan" class="w-full rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-3 py-2 text-sm" autocomplete="off">
                        <p id="info-cari-tambah" class="mt-1.5 hidden text-xs text-[var(--ui-fg-muted)]"></p>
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
                            <tbody id="badan-item-tambah" class="divide-y divide-[var(--ui-line)]">
                                @foreach($moreCandidates as $candidate)
                                    @php($habis = $candidate['available'] <= 0)
                                    <tr class="baris-tambah {{ $habis ? 'opacity-50' : '' }}" data-harga="{{ (int) $candidate['unit_price'] }}" data-sisa-item="{{ $candidate['available_qty'] !== null ? rtrim(rtrim(number_format(max(0, $candidate['available_qty']), 2, '.', ''), '0'), '.') : '' }}" data-rapbs="{{ $candidate['source_rapbs_id'] }}" data-deskripsi="{{ $candidate['description'] }}" data-kode="{{ $candidate['account_code'] }}" data-rekening="{{ $candidate['account_name'] }}" data-kegiatan="{{ $candidate['activity_name'] }}" data-kategori="{{ $categories[$candidate['category_key']]['name'] }}" data-satuan="{{ $candidate['unit'] }}" data-sisa-rp="{{ (int) max(0, $candidate['available']) }}">
                                        <td class="px-4 py-3">
                                            <label class="flex items-start gap-2">
                                                @unless($habis)
                                                    <input type="checkbox" name="pilih_tambah[]" value="{{ $candidate['source_rapbs_id'] }}" class="kotak-tambah mt-0.5 h-4 w-4 shrink-0">
                                                @endunless
                                                <span>
                                                    <span class="nama-item-tambah block font-semibold text-[var(--ui-fg-strong)]">{{ $candidate['description'] }}</span>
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
                                                    <input type="number" name="volume_tambah[{{ $candidate['source_rapbs_id'] }}]" value="0" min="0" step="any" class="isian-volume w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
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
                                                    <span class="total-baris font-semibold">0</span>
                                                @else
                                                    <input type="number" name="jumlah_tambah[{{ $candidate['source_rapbs_id'] }}]" value="0" min="0" step="1" class="isian-jumlah w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right">
                                                @endif
                                            @endunless
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p id="pesan-cari-kosong-tambah" class="hidden px-5 py-6 text-sm text-[var(--ui-fg-muted)]">Tidak ada item yang cocok dengan pencarian.</p>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ui-line)] px-5 py-4">
                        <p class="text-sm">Total tambahan: <strong id="total-tambahan">Rp 0</strong></p>
                        <div class="flex gap-2">
                            <x-ui.button type="button" variant="secondary" id="batal-tambah-item">Batal</x-ui.button>
                            <x-ui.button type="button" id="selesai-tambah-item">Masukkan ke Tabel</x-ui.button>
                        </div>
                    </div>
                </div>
            </div>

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
        function formatAngka(n) { return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.'); }
        function formatJumlah(n) { return Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 }); }
        function hitungBaris(row) {
            var harga = Number(row.dataset.harga || 0);
            var volumeInput = row.querySelector('.isian-volume');
            var jumlahInput = row.querySelector('.isian-jumlah');
            var totalEl = row.querySelector('.total-baris');
            var total = 0;
            if (harga > 0 && volumeInput) {
                total = Number(volumeInput.value || 0) * harga;
                if (totalEl) { totalEl.textContent = formatAngka(total); }
                var peringatan = row.querySelector('.peringatan-sisa-item');
                if (peringatan) {
                    var sisaItem = row.dataset.sisaItem === '' || row.dataset.sisaItem === undefined ? null : Number(row.dataset.sisaItem);
                    var melebihiItem = sisaItem !== null && Number(volumeInput.value || 0) > sisaItem + 0.000001;
                    peringatan.classList.toggle('hidden', !melebihiItem);
                    if (melebihiItem) {
                        peringatan.textContent = 'Melebihi sisa item (' + formatJumlah(sisaItem) + ')';
                    }
                }
            } else if (jumlahInput) {
                total = Number(jumlahInput.value || 0);
            }
            return total;
        }
        function segarkanJumlah() {
            var grand = 0;
            document.querySelectorAll('.baris-item').forEach(function (row) { grand += hitungBaris(row); });
            var el = document.getElementById('jumlah-otomatis');
            if (el) { el.textContent = 'Rp ' + formatAngka(grand); }
            var tambahan = 0;
            document.querySelectorAll('.baris-tambah').forEach(function (row) {
                var box = row.querySelector('.kotak-tambah');
                if (box && box.checked) { tambahan += hitungBaris(row); }
            });
            var totalTambahan = document.getElementById('total-tambahan');
            if (totalTambahan) { totalTambahan.textContent = 'Rp ' + formatAngka(tambahan); }
            var kosong = document.getElementById('baris-kosong');
            if (kosong) { kosong.classList.toggle('hidden', document.querySelectorAll('.baris-item').length !== 0); }
        }
        function dataDariBaris(row) {
            return {
                rapbs: row.dataset.rapbs || '',
                deskripsi: row.dataset.deskripsi || '',
                kode: row.dataset.kode || '',
                rekening: row.dataset.rekening || '',
                kegiatan: row.dataset.kegiatan || '',
                kategori: row.dataset.kategori || '',
                satuan: row.dataset.satuan || '',
                harga: Number(row.dataset.harga || 0),
                sisaItem: row.dataset.sisaItem === '' || row.dataset.sisaItem === undefined ? null : Number(row.dataset.sisaItem),
                sisaRp: Number(row.dataset.sisaRp || 0),
            };
        }
        function selTeks(teks, kelas) {
            var td = document.createElement('td');
            td.className = kelas;
            td.textContent = teks;
            return td;
        }
        function buatBarisTerpilih(d, volume, jumlah) {
            var tr = document.createElement('tr');
            tr.className = 'baris-item';
            tr.dataset.harga = String(d.harga);
            tr.dataset.sisaItem = d.sisaItem === null ? '' : String(d.sisaItem);
            tr.dataset.rapbs = d.rapbs;
            tr.dataset.deskripsi = d.deskripsi;
            tr.dataset.kode = d.kode;
            tr.dataset.rekening = d.rekening;
            tr.dataset.kegiatan = d.kegiatan;
            tr.dataset.kategori = d.kategori;
            tr.dataset.satuan = d.satuan;
            tr.dataset.sisaRp = String(d.sisaRp);

            var tdItem = document.createElement('td');
            tdItem.className = 'px-4 py-3';
            var pNama = document.createElement('p');
            pNama.className = 'font-semibold text-[var(--ui-fg-strong)]';
            pNama.textContent = d.deskripsi;
            var pKode = document.createElement('p');
            pKode.className = 'text-xs text-[var(--ui-fg-muted)]';
            pKode.textContent = d.kode + ' · ' + d.rekening;
            var pSisa = document.createElement('p');
            pSisa.className = 'text-xs text-[var(--ui-fg-muted)]';
            pSisa.textContent = 'Sisa: ' + (d.sisaItem !== null ? formatJumlah(Math.max(0, d.sisaItem)) + ' ' + d.satuan : 'Rp ' + formatAngka(Math.max(0, d.sisaRp)));
            var sembunyi = document.createElement('input');
            sembunyi.type = 'hidden';
            sembunyi.name = 'pilih[]';
            sembunyi.value = d.rapbs;
            tdItem.append(pNama, pKode, pSisa, sembunyi);
            tr.appendChild(tdItem);

            tr.appendChild(selTeks(d.kategori, 'px-4 py-3'));
            tr.appendChild(selTeks(d.harga > 0 ? formatAngka(d.harga) : '—', 'px-4 py-3 text-right'));

            var tdJlh = document.createElement('td');
            tdJlh.className = 'px-4 py-3 text-right';
            var tdTotal = document.createElement('td');
            tdTotal.className = 'px-4 py-3 text-right';
            if (d.harga > 0) {
                var inputVol = document.createElement('input');
                inputVol.type = 'number';
                inputVol.name = 'volume[' + d.rapbs + ']';
                inputVol.value = String(volume);
                inputVol.min = '0';
                inputVol.step = 'any';
                inputVol.className = 'isian-volume w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right';
                var spanSatuan = document.createElement('span');
                spanSatuan.className = 'block text-xs text-[var(--ui-fg-muted)]';
                spanSatuan.textContent = d.satuan;
                var spanIngat = document.createElement('span');
                spanIngat.className = 'peringatan-sisa-item block text-xs font-semibold text-red-600 hidden';
                tdJlh.append(inputVol, spanSatuan, spanIngat);
                var spanTotal = document.createElement('span');
                spanTotal.className = 'total-baris font-semibold';
                spanTotal.textContent = formatAngka(volume * d.harga);
                tdTotal.appendChild(spanTotal);
            } else {
                tdJlh.textContent = '—';
                var inputJml = document.createElement('input');
                inputJml.type = 'number';
                inputJml.name = 'jumlah[' + d.rapbs + ']';
                inputJml.value = String(Math.round(jumlah));
                inputJml.min = '0';
                inputJml.step = '1';
                inputJml.className = 'isian-jumlah w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right';
                tdTotal.appendChild(inputJml);
            }
            tr.appendChild(tdJlh);
            tr.appendChild(tdTotal);

            var tdAksi = document.createElement('td');
            tdAksi.className = 'px-4 py-3 text-right';
            var tombolHapus = document.createElement('button');
            tombolHapus.type = 'button';
            tombolHapus.className = 'tombol-hapus-baris text-sm font-semibold text-red-600 hover:underline';
            tombolHapus.textContent = 'Hapus';
            tdAksi.appendChild(tombolHapus);
            tr.appendChild(tdAksi);
            return tr;
        }
        function buatBarisTambah(d) {
            var habis = d.sisaRp <= 0;
            var tr = document.createElement('tr');
            tr.className = 'baris-tambah' + (habis ? ' opacity-50' : '');
            tr.dataset.harga = String(d.harga);
            tr.dataset.sisaItem = d.sisaItem === null ? '' : String(d.sisaItem);
            tr.dataset.rapbs = d.rapbs;
            tr.dataset.deskripsi = d.deskripsi;
            tr.dataset.kode = d.kode;
            tr.dataset.rekening = d.rekening;
            tr.dataset.kegiatan = d.kegiatan;
            tr.dataset.kategori = d.kategori;
            tr.dataset.satuan = d.satuan;
            tr.dataset.sisaRp = String(d.sisaRp);

            var tdItem = document.createElement('td');
            tdItem.className = 'px-4 py-3';
            var label = document.createElement('label');
            label.className = 'flex items-start gap-2';
            if (!habis) {
                var box = document.createElement('input');
                box.type = 'checkbox';
                box.name = 'pilih_tambah[]';
                box.value = d.rapbs;
                box.className = 'kotak-tambah mt-0.5 h-4 w-4 shrink-0';
                label.appendChild(box);
            }
            var spanLuar = document.createElement('span');
            var spanNama = document.createElement('span');
            spanNama.className = 'nama-item-tambah block font-semibold text-[var(--ui-fg-strong)]';
            spanNama.textContent = d.deskripsi;
            var spanKode = document.createElement('span');
            spanKode.className = 'block text-xs text-[var(--ui-fg-muted)]';
            spanKode.textContent = d.kode + ' · ' + d.rekening + (d.kegiatan ? ' · ' + d.kegiatan : '');
            spanLuar.append(spanNama, spanKode);
            label.appendChild(spanLuar);
            tdItem.appendChild(label);
            tr.appendChild(tdItem);

            tr.appendChild(selTeks(d.kategori, 'px-4 py-3'));

            var tdSisa = document.createElement('td');
            tdSisa.className = 'px-4 py-3 text-right font-semibold';
            if (d.sisaItem !== null) {
                tdSisa.appendChild(document.createTextNode(formatJumlah(Math.max(0, d.sisaItem))));
                if (d.satuan) {
                    var spanSatuanSisa = document.createElement('span');
                    spanSatuanSisa.className = 'block text-xs font-normal text-[var(--ui-fg-muted)]';
                    spanSatuanSisa.textContent = d.satuan;
                    tdSisa.appendChild(spanSatuanSisa);
                }
            } else {
                tdSisa.textContent = '—';
            }
            if (habis) {
                var spanHabis = document.createElement('span');
                spanHabis.className = 'block text-xs font-normal text-[var(--ui-fg-muted)]';
                spanHabis.textContent = 'Habis / sudah terpakai';
                tdSisa.appendChild(spanHabis);
            }
            tr.appendChild(tdSisa);

            tr.appendChild(selTeks(d.harga > 0 ? formatAngka(d.harga) : '—', 'px-4 py-3 text-right'));

            var tdJlh = document.createElement('td');
            tdJlh.className = 'px-4 py-3 text-right';
            var tdTotal = document.createElement('td');
            tdTotal.className = 'px-4 py-3 text-right';
            if (!habis) {
                if (d.harga > 0) {
                    var inputVol = document.createElement('input');
                    inputVol.type = 'number';
                    inputVol.name = 'volume_tambah[' + d.rapbs + ']';
                    inputVol.value = '0';
                    inputVol.min = '0';
                    inputVol.step = 'any';
                    inputVol.className = 'isian-volume w-24 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right';
                    var spanSatuan2 = document.createElement('span');
                    spanSatuan2.className = 'block text-xs text-[var(--ui-fg-muted)]';
                    spanSatuan2.textContent = d.satuan;
                    var spanIngat2 = document.createElement('span');
                    spanIngat2.className = 'peringatan-sisa-item block text-xs font-semibold text-red-600 hidden';
                    tdJlh.append(inputVol, spanSatuan2, spanIngat2);
                    var spanTotal2 = document.createElement('span');
                    spanTotal2.className = 'total-baris font-semibold';
                    spanTotal2.textContent = '0';
                    tdTotal.appendChild(spanTotal2);
                } else {
                    var spanPetunjuk = document.createElement('span');
                    spanPetunjuk.className = 'text-xs text-[var(--ui-fg-muted)]';
                    spanPetunjuk.textContent = 'Isi total di kanan';
                    tdJlh.appendChild(spanPetunjuk);
                    var inputJml2 = document.createElement('input');
                    inputJml2.type = 'number';
                    inputJml2.name = 'jumlah_tambah[' + d.rapbs + ']';
                    inputJml2.value = '0';
                    inputJml2.min = '0';
                    inputJml2.step = '1';
                    inputJml2.className = 'isian-jumlah w-32 rounded-lg border border-[var(--ui-line)] bg-[var(--ui-surface-base)] px-2 py-1.5 text-right';
                    tdTotal.appendChild(inputJml2);
                }
            }
            tr.appendChild(tdJlh);
            tr.appendChild(tdTotal);
            return tr;
        }
        // Semua pendengar memakai delegasi agar baris yang dipindah
        // antara modal dan tabel terpilih tetap berfungsi.
        // Centang mengikuti isian HANYA saat pengguna mengetik jumlah;
        // klik centang manual tidak boleh dibatalkan oleh hitung ulang.
        document.addEventListener('input', function (e) {
            if (!e.target.matches('.isian-volume, .isian-jumlah')) { return; }
            var row = e.target.closest('tr');
            var box = row ? row.querySelector('.kotak-tambah') : null;
            if (box) { box.checked = hitungBaris(row) > 0; }
            segarkanJumlah();
        });
        document.addEventListener('change', function (e) {
            if (!e.target.matches('.kotak-tambah')) { return; }
            var row = e.target.closest('tr');
            var v = row.querySelector('.isian-volume');
            var j = row.querySelector('.isian-jumlah');
            if (e.target.checked) {
                // Centang = Jlh Rencana terisi otomatis seluruh sisa item
                // (volume bagi item berharga satuan; jumlah rupiah bagi
                // item tanpa harga satuan).
                if (v && row.dataset.sisaItem) { v.value = row.dataset.sisaItem; }
                if (j) { j.value = row.dataset.sisaRp || 0; }
            } else {
                // Lepas centang = Jlh Rencana kembali 0.
                if (v) { v.value = 0; }
                if (j) { j.value = 0; }
            }
            segarkanJumlah();
        });
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.tombol-hapus-baris');
            if (!btn) { return; }
            var row = btn.closest('tr');
            if (!row) { return; }
            // Item yang dihapus dari tabel terpilih kembali ke modal
            // agar dapat dipilih lagi bila berubah pikiran.
            var wadahTambah = document.getElementById('badan-item-tambah');
            if (wadahTambah && row.dataset.rapbs) { wadahTambah.appendChild(buatBarisTambah(dataDariBaris(row))); }
            row.remove();
            segarkanJumlah();
        });
        // Modal Tambah Item, mengikuti pola modal pemilih utama.
        var modalTambah = document.getElementById('modal-tambah-item');
        function bukaTambah() { modalTambah.classList.remove('hidden'); modalTambah.classList.add('flex'); }
        function tutupTambah() { modalTambah.classList.add('hidden'); modalTambah.classList.remove('flex'); }
        document.getElementById('tombol-tambah-item').addEventListener('click', bukaTambah);
        document.getElementById('tutup-tambah-item').addEventListener('click', tutupTambah);
        document.getElementById('batal-tambah-item').addEventListener('click', tutupTambah);
        modalTambah.addEventListener('click', function (e) { if (e.target === modalTambah) { tutupTambah(); } });
        document.getElementById('selesai-tambah-item').addEventListener('click', function () {
            var wadahTerpilih = document.getElementById('badan-item-terpilih');
            document.querySelectorAll('.baris-tambah').forEach(function (row) {
                var box = row.querySelector('.kotak-tambah');
                if (!box || !box.checked || hitungBaris(row) <= 0) { return; }
                var volumeInput = row.querySelector('.isian-volume');
                var jumlahInput = row.querySelector('.isian-jumlah');
                var barisBaru = buatBarisTerpilih(
                    dataDariBaris(row),
                    volumeInput ? Number(volumeInput.value || 0) : 0,
                    jumlahInput ? Number(jumlahInput.value || 0) : 0
                );
                wadahTerpilih.appendChild(barisBaru);
                row.remove();
            });
            tutupTambah();
            segarkanJumlah();
        });
        // Pencarian item pada modal tambah: saring baris menurut
        // nama/kode/kegiatan tanpa memuat ulang halaman.
        var cariTambah = document.getElementById('cari-item-tambah');
        cariTambah.addEventListener('input', function () {
            var kata = cariTambah.value.trim().toLowerCase();
            var baris = document.querySelectorAll('#modal-tambah-item tbody tr');
            var tampil = 0;
            baris.forEach(function (row) {
                var cocok = kata === '' || row.textContent.toLowerCase().includes(kata);
                row.style.display = cocok ? '' : 'none';
                if (cocok) { tampil += 1; }
            });
            var info = document.getElementById('info-cari-tambah');
            info.classList.toggle('hidden', kata === '');
            info.textContent = 'Menampilkan ' + tampil + ' dari ' + baris.length + ' item';
            document.getElementById('pesan-cari-kosong-tambah').classList.toggle('hidden', tampil !== 0);
        });
        segarkanJumlah();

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

        @include('tabel-form::modal_konfirmasi')
</x-layouts.tailwind-app>
