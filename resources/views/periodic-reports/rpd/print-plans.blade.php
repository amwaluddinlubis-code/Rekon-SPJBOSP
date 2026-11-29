<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tabel Rencana Belanja RPD {{ $document->quarter_label }} - {{ $school->name }}</title>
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
        .grup { margin-top: 12px; }
        .pita-kategori { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; background: #eef1f5; border: 1px solid #000; padding: 4px 6px; font-weight: bold; font-size: 12px; }
        .baris-rencana { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; padding: 4px 6px 0; }
        .baris-rencana .judul { font-weight: bold; }
        .baris-rencana .keterangan { font-weight: normal; color: #334155; font-size: 10px; }
        .baris-rencana .jumlah { font-weight: bold; white-space: nowrap; }
        table.rincian { width: 100%; border-collapse: collapse; margin: 3px 0 6px; }
        table.rincian th, table.rincian td { border: 1px solid #000; padding: 3px 5px; vertical-align: top; }
        table.rincian th { text-align: left; font-weight: bold; background: #f8fafc; }
        .kanan { text-align: right; white-space: nowrap; }
        .tebal { font-weight: bold; }
        .redup { color: #475569; font-size: 10px; }
        table.ringkasan { width: 100%; border-collapse: collapse; margin-top: 16px; }
        table.ringkasan td { border: 1px solid #000; padding: 4px 6px; }
        @page { size: A4 portrait; margin: 12mm; }
        @media print {
            body { margin: 0; }
            .print-toolbar { display: none; }
            .grup { break-inside: avoid; }
        }
    </style>
</head>
<body>
    <div class="print-toolbar">
        <div><strong>Tabel Rencana Belanja</strong> · RPD Pengajuan {{ $document->quarter_label }} · {{ $school->name }}</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <a href="{{ route('spj.periodic-reports.rpd.show', $document->id) }}">Kembali</a>
            <a href="{{ route('spj.periodic-reports.rpd.plans-excel', $document->id) }}">Excel</a>
            <button type="button" class="primary" onclick="window.print()">Cetak</button>
        </div>
    </div>

    @if($letterhead ?? null)
        <div class="kop"><img src="{{ $letterhead }}" alt="Kop Surat"></div>
    @endif

    <h1>TABEL RENCANA BELANJA</h1>
    <p class="judul-sub">RPD PENGAJUAN {{ $document->quarter_label }}</p>
    <p class="judul-sub">TAHUN ANGGARAN {{ $year->year }}</p>

    <table class="identitas">
        <tr><td>Nama Sekolah</td><td>:</td><td>{{ $school->name }}</td></tr>
        <tr><td>NPSN</td><td>:</td><td>{{ $school->npsn }}</td></tr>
        <tr><td>Desa / Kecamatan</td><td>:</td><td>{{ trim(($school->desa ?? '').' / '.($school->district ?? ''), ' /') }}</td></tr>
        <tr><td>Kabupaten / Provinsi</td><td>:</td><td>{{ trim(($school->regency ?? '').' / '.($school->province ?? ''), ' /') }}</td></tr>
        <tr><td>Bulan Cakupan</td><td>:</td><td>{{ $monthNames[$document->start_month - 1] }}, {{ $monthNames[$document->start_month] }}, {{ $monthNames[$document->start_month + 1] }}</td></tr>
    </table>

    @if($document->plans->isEmpty())
        <p>Belum ada rencana belanja.</p>
    @endif

    @foreach($recap['categories'] as $key => $group)
        @if($group['plans'] !== [])
            <div class="grup">
                <div class="pita-kategori">
                    <span>{{ $categories[$key]['no'] }} {{ $group['label'] }}</span>
                    <span>Subtotal: Rp {{ number_format($group['total'], 0, ',', '.') }}</span>
                </div>
                @foreach($group['plans'] as $plan)
                    <div class="baris-rencana">
                        <span class="judul">{{ $loop->iteration }}. {{ $plan->description }} <span class="keterangan">· {{ $plan->items->count() }} item anggaran · {{ $plan->isCash() ? 'Tunai' : 'Non Tunai' }}@if($plan->recipient_account_name) · {{ $plan->recipient_account_name }}@endif@if($plan->recipient_account_number) · {{ $plan->recipient_account_number }}@endif</span></span>
                        <span class="jumlah">Rp {{ number_format($plan->amount, 0, ',', '.') }}</span>
                    </div>
                    <table class="rincian">
                        <thead>
                            <tr>
                                <th>Item Anggaran</th>
                                <th>Kategori</th>
                                <th class="kanan">Harga Satuan</th>
                                <th class="kanan">Jlh Rencana</th>
                                <th class="kanan">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($plan->items as $allocation)
                                <tr>
                                    <td>{{ $allocation->description }}<span class="redup" style="display:block;">{{ $allocation->account_code }}</span></td>
                                    <td>{{ $categories[$allocation->category_key]['name'] ?? $allocation->category_key }}</td>
                                    <td class="kanan">{{ $allocation->unit_price > 0 ? number_format($allocation->unit_price, 0, ',', '.') : '—' }}</td>
                                    <td class="kanan">{{ $allocation->volume > 0 ? rtrim(rtrim(number_format($allocation->volume, 2, ',', '.'), '0'), ',') . ' ' . $allocation->unit : '—' }}</td>
                                    <td class="kanan tebal">{{ number_format($allocation->requested_amount, 0, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endforeach
            </div>
        @endif
    @endforeach

    @php $rkasTotal = array_sum($document->monthNeeds()); @endphp
    <table class="ringkasan">
        <tr><td>RKAS Triwulan</td><td class="kanan">Rp {{ number_format($rkasTotal, 0, ',', '.') }}</td></tr>
        <tr><td class="tebal">TOTAL RENCANA BELANJA</td><td class="kanan tebal">Rp {{ number_format($recap['grand'], 0, ',', '.') }}</td></tr>
        <tr><td>Sisa Belum Direncanakan</td><td class="kanan">Rp {{ number_format($rkasTotal - $recap['grand'], 0, ',', '.') }}</td></tr>
        <tr><td>Tunai</td><td class="kanan">Rp {{ number_format($recap['cash'], 0, ',', '.') }}</td></tr>
        <tr><td>Non Tunai</td><td class="kanan">Rp {{ number_format($recap['non_cash'], 0, ',', '.') }}</td></tr>
    </table>
</body>
</html>
