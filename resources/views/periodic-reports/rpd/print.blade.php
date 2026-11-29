<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>RPD Pengajuan {{ $document->quarter_label }} - {{ $school->name }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; margin: 16px; }
        .print-toolbar { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 14px; font-size: 12px; }
        .print-toolbar a, .print-toolbar button { padding: 6px 12px; border: 1px solid #94a3b8; border-radius: 6px; background: #fff; color: #0f172a; text-decoration: none; cursor: pointer; font-size: 12px; }
        .print-toolbar .primary { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
        .kop { border-bottom: 3px double #111827; padding-bottom: 8px; margin-bottom: 14px; height: 38mm; overflow: hidden; text-align: center; }
        .kop img { width: 100%; height: 100%; object-fit: contain; object-position: top center; }
        h1 { font-size: 14px; text-align: center; margin: 0 0 2px; }
        .judul-sub { text-align: center; font-size: 12px; font-weight: bold; margin: 0 0 2px; }
        table.identitas { border-collapse: collapse; margin: 12px 0 10px; }
        table.identitas td { padding: 1.5px 4px; vertical-align: top; }
        table.utama { width: 100%; border-collapse: collapse; }
        table.utama th, table.utama td { border: 1px solid #000; padding: 3px 5px; vertical-align: top; }
        table.utama th { text-align: center; font-weight: bold; }
        .kanan { text-align: right; white-space: nowrap; }
        .tengah { text-align: center; }
        .tebal { font-weight: bold; }
        .miring { font-style: italic; }
        .baris-lampiran td { font-weight: bold; border-left: none; border-right: none; }
        .blok-bawah { display: flex; justify-content: space-between; gap: 24px; margin-top: 18px; }
        .ttd { width: 300px; text-align: left; }
        .ttd .ruang-ttd { height: 70px; }
        .ttd .nama { font-weight: bold; text-decoration: underline; }
        .catatan { font-size: 10px; margin-top: 14px; }
        .catatan p { margin: 0 0 2px; }
        .ketentuan { font-size: 10px; margin-top: 10px; }
        .ketentuan p { margin: 0 0 2px; }
        @page { size: A4 portrait; margin: 12mm; }
        @media print {
            body { margin: 0; }
            .print-toolbar { display: none; }
        }
    </style>
</head>
<body>
    <div class="print-toolbar">
        <div><strong>RPD Pengajuan Pencairan</strong> · {{ $document->quarter_label }} · {{ $school->name }}</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="{{ route('spj.periodic-reports.rpd.show', $document->id) }}">Kembali</a>
            <a href="{{ route('spj.periodic-reports.rpd.excel', $document->id) }}">Excel</a>
            <button type="button" class="primary" onclick="window.print()">Cetak</button>
        </div>
    </div>

    @if($letterhead ?? null)
        <div class="kop"><img src="{{ $letterhead }}" alt="Kop Surat"></div>
    @endif

    <h1>FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS</h1>
    <p class="judul-sub">TRIWULAN {{ $document->quarter_label }}</p>
    <p class="judul-sub">TAHUN ANGGARAN {{ $year->year }}</p>

    <table class="identitas">
        <tr><td>Nama Sekolah</td><td>:</td><td>{{ $school->name }}</td></tr>
        <tr><td>NPSN</td><td>:</td><td>{{ $school->npsn }}</td></tr>
        <tr><td>Desa / Kecamatan</td><td>:</td><td>{{ trim(($school->desa ?? '').' / '.($school->district ?? ''), ' /') }}</td></tr>
        <tr><td>Kabupaten / Provinsi</td><td>:</td><td>{{ trim(($school->regency ?? '').' / '.($school->province ?? ''), ' /') }}</td></tr>
    </table>

    @php
        $months = $document->months();
        $needs = $document->monthNeeds();
        $paymentLabel = fn (string $type): string => $type === 'tunai' ? 'Tunai' : 'Non Tunai';
    @endphp

    <table class="utama">
        <colgroup>
            <col style="width:4%">
            <col style="width:19%">
            <col style="width:27%">
            <col style="width:15%">
            <col style="width:16%">
            <col style="width:11%">
            <col style="width:8%">
        </colgroup>
        <thead>
            <tr>
                <th>NO</th>
                <th>Kebutuhan</th>
                <th>Rincian Belanja Kegiatan</th>
                <th>Nomor Virtual Account / Nomor Rekening</th>
                <th>Nama Rekening Penerima</th>
                <th>Jumlah</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @foreach($months as $i => $month)
                <tr>
                    <td class="tengah">{{ $i + 1 }}</td>
                    <td>RKAS Bulan {{ $monthNames[$month - 1] }} {{ $year->year }}</td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td class="kanan">{{ number_format($needs[$i], 0, ',', '.') }}</td>
                    <td></td>
                </tr>
            @endforeach
            <tr>
                <td></td>
                <td class="tebal">TOTAL</td>
                <td></td>
                <td></td>
                <td></td>
                <td class="kanan tebal">{{ number_format(array_sum($needs), 0, ',', '.') }}</td>
                <td></td>
            </tr>

            @foreach($months as $month)
                <tr class="baris-lampiran">
                    <td colspan="7">Lampiran Kebutuhan Bulan {{ $monthNames[$month - 1] }} :</td>
                </tr>
            @endforeach

            @foreach($categories as $key => $category)
                @php
                    $group = $recap['categories'][$key];
                    $types = collect($group['plans'])->pluck('payment_type')->unique();
                    $headerPayment = $types->count() === 1 ? $paymentLabel($types->first()) : '';
                @endphp
                <tr>
                    <td>{{ $category['no'] }}</td>
                    <td class="tebal">{{ $category['name'] }}</td>
                    <td>{{ $category['sub'] }}</td>
                    <td></td>
                    <td></td>
                    <td class="kanan tebal">{{ number_format($group['total'], 0, ',', '.') }}</td>
                    <td>{{ $headerPayment }}</td>
                </tr>
                @foreach($group['plans'] as $plan)
                    <tr>
                        <td></td>
                        <td></td>
                        <td>{{ $plan->description }}</td>
                        <td>{{ $plan->recipient_account_number }}</td>
                        <td>{{ $plan->recipient_account_name }}</td>
                        <td class="kanan">{{ number_format($plan->amount, 0, ',', '.') }}</td>
                        <td>{{ $paymentLabel($plan->payment_type) }}</td>
                    </tr>
                @endforeach
            @endforeach

            @foreach($categories as $key => $category)
                <tr>
                    <td>1.{{ 9 + $loop->index }}</td>
                    <td>{{ $category['rekap'] }}</td>
                    <td></td>
                    <td></td>
                    <td></td>
                    <td class="kanan">{{ number_format($recap['categories'][$key]['total'], 0, ',', '.') }}</td>
                    <td></td>
                </tr>
            @endforeach
            <tr>
                <td colspan="2" class="tebal">TOTAL</td>
                <td></td>
                <td></td>
                <td></td>
                <td class="kanan tebal">{{ number_format($recap['grand'], 0, ',', '.') }}</td>
                <td></td>
            </tr>
            <tr>
                <td>1.17</td>
                <td>Tunai</td>
                <td></td>
                <td></td>
                <td></td>
                <td class="kanan">{{ number_format($recap['cash'], 0, ',', '.') }}</td>
                <td></td>
            </tr>
            <tr>
                <td>1.18</td>
                <td>Non Tunai</td>
                <td></td>
                <td></td>
                <td></td>
                <td class="kanan">{{ number_format($recap['non_cash'], 0, ',', '.') }}</td>
                <td></td>
            </tr>
            <tr>
                <td></td>
                <td class="tebal">GRAND TOTAL</td>
                <td></td>
                <td></td>
                <td></td>
                <td class="kanan tebal">{{ number_format($recap['grand'], 0, ',', '.') }}</td>
                <td></td>
            </tr>
        </tbody>
    </table>

    <div class="blok-bawah">
        <div></div>
        <div class="ttd">
            <p>{{ $document->sign_place }}, {{ $document->sign_date ? $document->sign_date->day.' '.$monthNames[$document->sign_date->month - 1].' '.$document->sign_date->year : '....................' }}</p>
            <p>Kepala Sekolah</p>
            <div class="ruang-ttd"></div>
            <p class="nama">{{ $profile->principal_name ?? '' }}</p>
            <p>NIP. {{ $profile->principal_nip ?? '' }}</p>
        </div>
    </div>

    <div class="catatan">
        <p class="tebal">catatan :</p>
        <p>di isi sesuai Bulan Kwintansinya</p>
        <p>Persediaan di isi semua dengan Barang Habis Pakai</p>
        <p>Total Perjalanan Dinas di isi dengan Nama Orang yang Pergi Perjalanan Dinas</p>
        <p>Total Pemeliharaan di isi dengan Kegiatan Pemeliharaan Sekolahnya</p>
        <p>Total Koran,Listrik, Air Telepon di isi dengan Tagihan Koran, Listrik, air</p>
        <p>Total Makan dan Minum di isi dengan kegiatan Konsumsi kegiatan</p>
        <p>Total Jasa Kantor di isi dengan upah Tukang, Gaji Honorer, Upah Semprot rumput, dll</p>
    </div>

    <div class="ketentuan">
        <p class="tebal">Ketentuan :</p>
        <p>Harap Membawa Softcopy RPD ini</p>
        <p>Persediaan Secara Non Tunai</p>
        <p>Perjalanan Dinas Secara Non Tunai</p>
        <p>Pemeliharaan Secara diharapkan Non Tunai bisa Juga Tunai</p>
        <p>Koran,Listrik, Air Telepon diharapkan Non Tunai bisa Juga Tunai</p>
        <p>Makan dan Minum diharapkan Non Tunai bisa Juga Tunai</p>
        <p>Jasa Kantor Secara Non Tunai</p>
    </div>
</body>
</html>
