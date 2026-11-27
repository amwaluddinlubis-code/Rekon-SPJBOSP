@if ($isKertasKerja && isset($kertasKerja))
    @php
        /*
        | Lembar Kertas Kerja Unit Kerja (model dokumen Dinas): rincian
        | anggaran vs realisasi per kode rekening + rencana pelaksanaan
        | anggaran per Tahap. Lebar kolom dapat dikustom melalui
        | config('spj.periodic_report_column_widths.kertas_kerja'); kunci
        | yang tidak diisi memakai nilai default di bawah.
        */
        $kkDefaultWidths = [
            'rincian' => ['11%', '31%', '15%', '15%', '14%', '14%'],
            'tahap' => ['6%', '22%', '12%', '12%', '12%', '12%', '12%', '12%'],
            'tahap_bulan' => ['5%', '15%', '10%', '10%', '10%', '10%', '10%', '10%', '10%', '10%'],
            'signature' => ['50%', '50%'],
        ];
        $kkWidths = array_replace(
            $kkDefaultWidths,
            (array) config('spj.periodic_report_column_widths.kertas_kerja', []),
        );
        $kkRincianWidths = (array) $kkWidths['rincian'];
        $kkEmberLabel = (array) ($kertasKerja['emberLabel'] ?? ['Tahap I', 'Tahap II']);
        $kkTahapWidths = (array) (count($kkEmberLabel) > 2 ? $kkWidths['tahap_bulan'] : $kkWidths['tahap']);
        $kkSignatureWidths = (array) $kkWidths['signature'];
    @endphp

    <h1 class="doc-title">LEMBAR KERTAS KERJA UNIT KERJA</h1>
    <div class="doc-subtitle">{{ $kertasKerja['pemerintah'] }}<br>TAHUN ANGGARAN {{ $kertasKerja['tahun'] }}</div>
    @if (!empty($kertasKerja['periodLine']))
        <div class="doc-subtitle">{{ $kertasKerja['periodLine'] }}</div>
    @endif

    <table class="meta-table page-break-avoid">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => ['22%', '78%']])
        <tr>
            <td>Urusan Pemerintahan</td>
            <td>: {{ $kertasKerja['urusan'] }}</td>
        </tr>
        <tr>
            <td>Organisasi</td>
            <td>: {{ $kertasKerja['organisasi'] }}</td>
        </tr>
    </table>

    <div style="margin-top: 12px; font-weight: 700;">Rincian Anggaran Pendapatan dan Belanja Unit Kerja</div>
    <table class="report-table">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => $kkRincianWidths])
        <thead>
            <tr>
                <th>Kode Rekening</th>
                <th>Uraian</th>
                <th>Anggaran (Rp)</th>
                <th>Realisasi (Rp)</th>
                <th>Sisa (Rp)</th>
                <th>%</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($kertasKerja['rincian'] as $baris)
                @if ($baris['section'])
                    <tr>
                        <td colspan="6"><strong>{{ $baris['name'] }}</strong></td>
                    </tr>
                @else
                    <tr>
                        <td>{{ $baris['code'] ?: '' }}</td>
                        <td style="padding-left: {{ 6 + (int) $baris['level'] * 14 }}px;">
                            @if ($baris['bold'])
                                <strong>{{ $baris['name'] }}</strong>
                            @elseif ($baris['sub'] ?? false)
                                <em>{{ $baris['name'] }}</em>
                            @else
                                {{ $baris['name'] }}
                            @endif
                        </td>
                        <td class="money">{{ $rupiah($baris['anggaran']) }}</td>
                        <td class="money">{{ $rupiah($baris['realisasi']) }}</td>
                        <td class="money">{{ $baris['sisa'] === null ? '-' : $rupiah($baris['sisa']) }}</td>
                        <td style="text-align: center;">{{ $baris['persen'] }}</td>
                    </tr>
                @endif
            @endforeach
        </tbody>
    </table>

    <div style="margin-top: 16px; font-weight: 700;">Rencana Pelaksanaan Anggaran Unit Kerja per Tahap</div>
    <table class="report-table">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => $kkTahapWidths])
        <thead>
            <tr>
                <th rowspan="2">No.</th>
                <th rowspan="2">Uraian</th>
                <th colspan="{{ count($kkEmberLabel) + 1 }}">Anggaran</th>
                <th colspan="{{ count($kkEmberLabel) + 1 }}">Realisasi</th>
            </tr>
            <tr>
                @foreach ($kkEmberLabel as $labelEmber)
                    <th>{{ $labelEmber }}</th>
                @endforeach
                <th>Jumlah</th>
                @foreach ($kkEmberLabel as $labelEmber)
                    <th>{{ $labelEmber }}</th>
                @endforeach
                <th>Jumlah</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($kertasKerja['tahap'] as $barisTahap)
                <tr>
                    <td style="text-align: center;">{{ $barisTahap['no'] }}</td>
                    <td>{{ $barisTahap['name'] }}</td>
                    @foreach ($barisTahap['anggaran'] as $nilaiEmber)
                        <td class="money">{{ $rupiah($nilaiEmber) }}</td>
                    @endforeach
                    <td class="money">{{ $rupiah(array_sum($barisTahap['anggaran'])) }}</td>
                    @foreach ($barisTahap['realisasi'] as $nilaiEmber)
                        <td class="money">{{ $rupiah($nilaiEmber) }}</td>
                    @endforeach
                    <td class="money">{{ $rupiah(array_sum($barisTahap['realisasi'])) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="signature-table">
        @include('periodic-reports.partials.reports.colgroup', ['widths' => $kkSignatureWidths])
        <tr>
            <td></td>
            <td>
                @if ($kertasKerja['signedPlace'])
                    {{ $kertasKerja['signedPlace'] }},
                @endif{{ $kertasKerja['signedDate'] }}<br>
                Mengetahui,<br>
                Kepala Sekolah
                <div class="signature-space"></div>
                <div class="signature-name">{{ $principalName }}</div>
                @if ($principalNip)
                    <div>NIP. {{ $principalNip }}</div>
                @endif
            </td>
        </tr>
    </table>
@endif
