@if ($isBpk && ! empty($bpkData))
    @php
        /*
        | Lebar kolom Laporan BPK Format BOS. Dapat dikustom melalui
        | config('spj.periodic_report_column_widths.bpk_bos'); kunci yang
        | tidak diisi memakai nilai default di bawah.
        | `meta` = blok DATA SEKOLAH, `table` = tabel realisasi keuangan,
        | `signature` = blok tanda tangan.
        */
        $bpk = $bpkData;
        $bpkZero = fn ($value) => (float) $value > 0 ? $rupiah($value) : '-';
        $bpkBlank = fn ($value) => (float) $value > 0 ? $rupiah($value) : '';
        $bpkDefaultWidths = [
            'meta' => ['30%', '70%'],
            'table' => ['6%', '40%', '12%', '14%', '14%', '14%'],
            'signature' => ['50%', '50%'],
        ];
        $bpkColumnWidths = array_replace(
            $bpkDefaultWidths,
            (array) config('spj.periodic_report_column_widths.bpk_bos', []),
        );
        $bpkMetaWidths = (array) $bpkColumnWidths['meta'];
        $bpkTableWidths = (array) $bpkColumnWidths['table'];
        $bpkSignatureWidths = (array) $bpkColumnWidths['signature'];
    @endphp

    <h1 class="doc-title">DINAS PENDIDIKAN DAN KEBUDAYAAN<br>PEMERINTAH KABUPATEN {{ mb_strtoupper((string) $school->regency) }}<br>{{ $bpkTitle['title'] ?? 'REKAP REALISASI PENGGUNAAN DANA BOSP' }}</h1>
    <table class="meta-table page-break-avoid">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => $bpkMetaWidths])
        <tr><td colspan="2"><strong>DATA SEKOLAH</strong></td></tr>
        <tr><td>1&ensp;Nama Sekolah</td><td>{{ $bpkSchoolName ?? '' }}</td></tr>
        <tr><td>2&ensp;Alamat</td><td>{{ $bpkSchoolAddress ?? '' }}</td></tr>
        <tr><td>3&ensp;Nama Kepala Sekolah</td><td>{{ $principalName }}</td></tr>
        <tr><td>4&ensp;NIP Kepala Sekolah</td><td>{{ $principalNip }}</td></tr>
        <tr><td>5&ensp;Nama Bendahara</td><td>{{ $treasurerName }}</td></tr>
        <tr><td>6&ensp;NIP Bendahara</td><td>{{ $treasurerNip }}</td></tr>
        <tr><td>7&ensp;No. Rekening</td><td>{{ ($bpkAccountNumber ?? '') !== '' ? $bpkAccountNumber : '……………………' }}</td></tr>
    </table>
    <table class="report-table bpk-dinas-table">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => $bpkTableWidths])
        <thead>
            <tr><th colspan="6">DATA REALISASI KEUANGAN</th></tr>
            <tr><th>NO</th><th>KETERANGAN</th><th>TANGGAL</th><th>MASUK</th><th>KELUAR</th><th>SALDO</th></tr>
        </thead>
        <tbody>
            <tr>
                <td class="integer">1</td>
                <td><strong>{{ $bpk['openingLabel'] }}</strong></td>
                <td>{{ $bpk['openingDate'] }}</td>
                <td class="money"></td>
                <td class="money"></td>
                <td class="money"><strong>{{ $bpkZero($bpk['openingBank'] + $bpk['openingCash']) }}</strong></td>
            </tr>
            <tr><td></td><td>a&ensp;Saldo Kas Bank :</td><td></td><td class="money"></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['openingBank']) }}</td></tr>
            @foreach (['reguler' => 'BOSP Reguler', 'kinerja' => 'BOSP Kinerja', 'afirmasi' => 'BOSP Afirmasi'] as $bpkFundKey => $bpkFundLabel)
                <tr><td></td><td>&ensp;&ensp;{{ $bpkFundLabel }}</td><td></td><td class="money"></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['openingBankByFund'][$bpkFundKey]) }}</td></tr>
            @endforeach
            <tr><td></td><td>b&ensp;Saldo Kas Tunai</td><td></td><td class="money"></td><td class="money"></td><td class="money">{{ $bpkBlank($bpk['openingCash']) }}</td></tr>
            <tr>
                <td class="integer">2</td>
                <td><strong>PENDAPATAN OPERASIONAL:</strong></td>
                <td></td><td class="money"></td><td class="money"></td>
                <td class="money"><strong>{{ $bpkZero($bpk['masukTotal']) }}</strong></td>
            </tr>
            <tr>
                <td></td><td>a&ensp;Pendapatan Dana BOSP :</td><td></td>
                <td class="money"><strong>{{ $bpkZero($bpk['terimaTotal']) }}</strong></td>
                <td class="money"></td><td class="money"></td>
            </tr>
            @foreach($bpk['terimaRows'] as $row)
                <tr><td></td><td>&ensp;&ensp;{{ $row['label'] }}</td><td>{{ $row['date'] }}</td><td class="money">{{ $row['amount'] === null ? '' : $bpkZero($row['amount']) }}</td><td class="money"></td><td class="money"></td></tr>
            @endforeach
            <tr>
                <td></td><td>b&ensp;Pendapatan Bunga Bank</td><td></td>
                <td class="money"><strong>{{ $bpkZero($bpk['bungaTotal']) }}</strong></td>
                <td class="money"></td><td class="money"></td>
            </tr>
            @foreach($bpk['bungaRows'] as $row)
                <tr><td></td><td>&ensp;&ensp;{{ $row['label'] }}</td><td>{{ $row['endDate'] }}</td><td class="money">{{ $bpkZero($row['amount']) }}</td><td class="money"></td><td class="money"></td></tr>
            @endforeach
            <tr><td></td><td>c&ensp;Pendapatan lain-lain :</td><td></td><td class="money"></td><td class="money"></td><td class="money"></td></tr>
            <tr><td></td><td>&ensp;&ensp;Setor Tunai</td><td></td><td class="money">{{ $bpkBlank($bpk['setorTotal']) }}</td><td class="money"></td><td class="money"></td></tr>
            <tr>
                <td class="integer">3</td>
                <td><strong>BELANJA OPERASIONAL :</strong></td>
                <td></td><td class="money"></td><td class="money"></td>
                <td class="money"><strong>{{ $bpkZero($bpk['opTotal']) }}</strong></td>
            </tr>
            @foreach ([
                'a' => ['persediaan', 'Belanja Persediaan Barang Pakai Habis :'],
                'b' => ['perjalanan', 'Belanja Perjalanan Dinas :'],
            ] as $bpkLetter => [$bpkOpKey, $bpkOpLabel])
                <tr><td></td><td>{{ $bpkLetter }}&ensp;{{ $bpkOpLabel }}</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['op'][$bpkOpKey]) }}</strong></td><td class="money"></td></tr>
                @foreach (['reguler' => 'BOSP Reguler', 'kinerja' => 'BOSP Kinerja', 'afirmasi' => 'BOSP Afirmasi'] as $bpkFundKey => $bpkFundLabel)
                    <tr><td></td><td>&ensp;&ensp;{{ $bpkFundLabel }}</td><td></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['opByFund'][$bpkFundKey][$bpkOpKey]) }}</td><td class="money"></td></tr>
                @endforeach
            @endforeach
            <tr><td></td><td>c&ensp;Belanja Pemeliharaan :</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['op']['pemeliharaan']) }}</strong></td><td class="money"></td></tr>
            <tr><td></td><td>&ensp;&ensp;1. Belanja Pemeliharaan yang menambah Nilai gedung/ bangunan</td><td></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['pemeliharaanMenambah']) }}</td><td class="money"></td></tr>
            @foreach (['BOSP Reguler', 'KIB B', 'KIB C', 'KIB D', 'BOSP Kinerja', 'BOSP Afirmasi'] as $bpkPemLabel)
                <tr><td></td><td>&ensp;&ensp;{{ $bpkPemLabel }}</td><td></td><td class="money"></td><td class="money">{{ $bpkZero(0) }}</td><td class="money"></td></tr>
            @endforeach
            <tr><td></td><td>&ensp;&ensp;2. Belanja Pemeliharaan yang tidak menambah nilai gedung / bangunan</td><td></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['pemeliharaanTidakMenambah']) }}</td><td class="money"></td></tr>
            @foreach ([
                'd' => ['koran', 'Belanja Koran, Listrik, Air, Telepon :'],
                'e' => ['makan', 'Belanja Makan dan Minum :'],
                'f' => ['jasa', 'Belanja Jasa :'],
            ] as $bpkLetter => [$bpkOpKey, $bpkOpLabel])
                <tr><td></td><td>{{ $bpkLetter }}&ensp;{{ $bpkOpLabel }}</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['op'][$bpkOpKey]) }}</strong></td><td class="money"></td></tr>
                @foreach (['reguler' => 'BOSP Reguler', 'kinerja' => 'BOSP Kinerja', 'afirmasi' => 'BOSP Afirmasi'] as $bpkFundKey => $bpkFundLabel)
                    <tr><td></td><td>&ensp;&ensp;{{ $bpkFundLabel }}</td><td></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['opByFund'][$bpkFundKey][$bpkOpKey]) }}</td><td class="money"></td></tr>
                @endforeach
            @endforeach
            <tr><td></td><td>g&ensp;Beban Bunga Bank</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['bebanBunga']) }}</strong></td><td class="money"></td></tr>
            @foreach($bpk['bungaRows'] as $row)
                <tr><td></td><td>&ensp;&ensp;{{ $row['label'] }}</td><td>{{ $row['endDate'] }}</td><td class="money"></td><td class="money">{{ $bpkZero($row['amount']) }}</td><td class="money"></td></tr>
            @endforeach
            <tr>
                <td class="integer">4</td>
                <td><strong>BELANJA MODAL :</strong></td>
                <td></td><td class="money"></td><td class="money"></td>
                <td class="money"><strong>{{ $bpkZero($bpk['modalTotal']) }}</strong></td>
            </tr>
            <tr><td></td><td>a&ensp;KIB A (TANAH)</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['modal']['A']) }}</strong></td><td class="money"></td></tr>
            @foreach ([
                'b' => ['B', 'KIB B (PERALATAN DAN MESIN)'],
                'c' => ['C', 'KIB C (GEDUNG DAN BANGUNAN)'],
            ] as $bpkLetter => [$bpkKibKey, $bpkKibLabel])
                <tr><td></td><td>{{ $bpkLetter }}&ensp;{{ $bpkKibLabel }}</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['modal'][$bpkKibKey]) }}</strong></td><td class="money"></td></tr>
                @foreach (['reguler' => 'BOSP Reguler', 'kinerja' => 'BOSP Kinerja', 'afirmasi' => 'BOSP Afirmasi'] as $bpkFundKey => $bpkFundLabel)
                    <tr><td></td><td>&ensp;&ensp;{{ $bpkFundLabel }}</td><td></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['modalByFund'][$bpkFundKey][$bpkKibKey]) }}</td><td class="money"></td></tr>
                @endforeach
            @endforeach
            <tr><td></td><td>d&ensp;KIB D (SALURAN, JARINGAN DAN IRIGASI)</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['modal']['D']) }}</strong></td><td class="money"></td></tr>
            <tr><td></td><td>e&ensp;KIB E (ASET TETAP LAINNYA)</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['modal']['E']) }}</strong></td><td class="money"></td></tr>
            @foreach (['reguler' => 'BOSP Reguler', 'kinerja' => 'BOSP Kinerja', 'afirmasi' => 'BOSP Afirmasi'] as $bpkFundKey => $bpkFundLabel)
                <tr><td></td><td>&ensp;&ensp;{{ $bpkFundLabel }}</td><td></td><td class="money"></td><td class="money">{{ $bpkZero($bpk['modalByFund'][$bpkFundKey]['E']) }}</td><td class="money"></td></tr>
            @endforeach
            <tr><td></td><td>f&ensp;KIB F (KONSTRUKSI)</td><td></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['modal']['F']) }}</strong></td><td class="money"></td></tr>
            <tr>
                <td class="integer">5</td>
                <td><strong>{{ $bpk['closingLabel'] }}</strong></td>
                <td><strong>{{ $bpk['finalDate'] }}</strong></td>
                <td class="money"></td><td class="money"></td>
                <td class="money"><strong>{{ $bpkZero($bpk['closing']) }}</strong></td>
            </tr>
            <tr><td></td><td>Terdiri Dari :</td><td></td><td class="money"></td><td class="money"></td><td class="money"></td></tr>
            <tr><td></td><td>a&ensp;Saldo Kas Bank</td><td></td><td class="money"></td><td class="money"></td><td class="money"><strong>{{ $bpkZero($bpk['closingBank']) }}</strong></td></tr>
            <tr><td></td><td>b&ensp;Saldo Kas Tunai</td><td></td><td class="money"></td><td class="money"></td><td class="money"><strong>{{ $bpkBlank($bpk['closingCash']) }}</strong></td></tr>
        </tbody>
    </table>
    <table class="signature-table">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => $bpkSignatureWidths])
        <tr>
            <td>
                Mengetahui,<br>
                Kepala Sekolah
                <div class="signature-space"></div>
                <div class="signature-name">{{ $principalName }}</div>
                @if($principalNip)
                    <div>NIP. {{ $principalNip }}</div>
                @endif
            </td>
            <td>
                Dibuat Oleh,<br>
                Bendahara BOSP
                <div class="signature-space"></div>
                <div class="signature-name">{{ $treasurerName }}</div>
                @if($treasurerNip)
                    <div>NIP. {{ $treasurerNip }}</div>
                @endif
            </td>
        </tr>
    </table>
    <div class="note">
        <strong>Catatan :</strong><br>
        Adanya pengembalian sisa uang ke No. Rekening (A/C) : …………………… sebesar Rp ………………… Pada tanggal ……… Dengan bukti setoran
    </div>
@endif
