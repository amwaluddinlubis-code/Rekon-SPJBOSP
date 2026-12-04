<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\FundSource;
use App\Models\School;
use App\Models\Transaction;
use App\Support\ActiveSpjContext;
use App\UseCases\Spj\SpjPeriodicReportUseCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SpjPeriodicReportPrintService
{
    public function __construct(
        private readonly ActiveSpjContext $context,
        private readonly SpjPeriodicReportUseCase $reports,
        private readonly RkasReportService $rkas,
        private readonly ArkasMirrorBudgetService $budgets,
        private readonly SpjPeriodicReportRegistry $registry,
    ) {}

    /** @var array{bank:float,cash:float,total:float} */
    private array $bkuClosing = ['bank' => 0.0, 'cash' => 0.0, 'total' => 0.0];

    /** @var array<string,mixed>|null */
    private ?array $kertasKerjaCache = null;

    /** Kunci pilihan sumber dana milik $kertasKerjaCache. */
    private ?string $kertasKerjaCacheKey = null;

    /** Scope/periode build() berjalan untuk data Kertas Kerja. */
    private string $kkScope = 'tahunan';

    private ?int $kkPeriod = null;

    /**
     * Sumber dana efektif laporan ini: pilihan multi-pilih dari
     * pemanggil build(), atau sumber dana konteks aktif bila build()
     * belum menetapkan pilihan.
     *
     * @var list<int>|null
     */
    private ?array $fundFilterIds = null;

    /**
     * @param  list<int>|null  $fundSourceIds  Pilihan sumber dana laporan (multi-pilih); null = konteks aktif.
     * @return array<string,mixed>|null
     */
    public function build(string $scope, string $reportKey, ?int $period, ?array $fundSourceIds = null): ?array
    {
        $payload = $this->reports->payload($scope, $reportKey, $period, $fundSourceIds);

        if ($payload === null || ! $payload['summary']['ready']) {
            return null;
        }

        $this->fundFilterIds = $this->reports->fundSelection($fundSourceIds)['fundIds'];
        $this->kkScope = $scope;
        $this->kkPeriod = $period;

        /** @var Collection<int,Transaction> $transactions */
        $transactions = $payload['transactions'];
        $school = $this->context->school();
        $year = FiscalYear::query()->with('fundSource')->findOrFail($this->context->fiscalYearId());
        $profile = DB::connection('school')
            ->table('school_profiles')
            ->where('fiscal_year_id', $year->id)
            ->first();

        $presentation = $this->presentation($reportKey);
        [$columns, $rows] = $this->table($presentation, $transactions, $scope, $period, $reportKey);
        $summary = $payload['summary'];

        $extra = [];
        if (in_array($presentation, ['bku_ledger', 'cash_ledger', 'tax'], true)) {
            $extra['bkuClosing'] = $this->bkuClosing($summary);
            $extra['bkuPeriod'] = $this->bkuPeriodLabel($summary, (int) ($year->year ?: now()->year));
            if ($presentation === 'tax') {
                // BKU menghitung baris saat merakit ledger; pajak memakai
                // jumlah baris hasil akhirnya untuk blok identitas.
                $this->bkuLineCount = count($rows);
            }
            $extra['bkuMeta'] = $this->bkuMeta(
                $summary,
                (string) ($year->fundSource?->name ?? $year->fund_source ?? '-'),
                (int) ($year->year ?: now()->year)
            );
        }
        if ($presentation === 'rekap_bosp') {
            $extra['rekapBosp'] = $this->rekapBospData($scope, $period);
            $extra['rekapTitle'] = $this->rekapBospTitle($summary, (int) ($year->year ?: now()->year));
            $extra['rekapSnpRows'] = BospRekapStandardMapper::standardRows();
            $extra['rekapSubPrograms'] = BospRekapStandardMapper::subPrograms();
        }
        if ($presentation === 'bpk_bos') {
            $extra['bpkData'] = $this->bpkData($scope, $period);
            $extra['bpkTitle'] = $this->bpkTitle($summary, (int) ($year->year ?: now()->year));
            $extra['bpkSchoolName'] = $this->bpkSchoolName($school->name ?? '');
            $extra['bpkSchoolAddress'] = mb_strtoupper(trim('DESA '.(string) $school->desa.' KECAMATAN '.(string) $school->district));
            $extra['bpkAccountNumber'] = trim((string) data_get($profile, 'bank_account_number', ''));
        }
        if ($presentation === 'bos_a1') {
            $extra['bosA1'] = $this->bosA1Data($transactions);
            $extra['bosA1Title'] = $this->bosA1Title($summary);
        }
        if ($presentation === 'k7b') {
            $extra['k7b'] = $this->k7bData($scope, $period, $summary);
        }
        if ($presentation === 'k7c') {
            $extra['k7c'] = $this->k7cData($scope, $period, $summary);
        }
        if ($presentation === 'k7') {
            $extra['k7'] = $this->k7Data($scope, $period, $transactions, $summary);
        }
        if ($presentation === 'k2') {
            $extra['k2'] = $this->k2Data($scope, $period);
            $extra['k2Title'] = $this->bosA1Title($summary);
        }
        if ($presentation === 'rpd') {
            $extra['rpd'] = $this->rpdData($scope, $period);
            $extra['rpdTitle'] = $this->bosA1Title($summary);
        }
        if ($presentation === 'sptjm_doc') {
            $extra['sptjm'] = $this->sptjmData($scope, $period, $summary);
        }
        if ($presentation === 'item_recap') {
            $extra['itemRecap'] = $this->itemRecapData($scope, $period, $reportKey, $summary, $school, (int) ($year->year ?: now()->year), $rows);
        }
        if ($presentation === 'kertas_kerja') {
            $extra['kertasKerja'] = $this->kertasKerjaData();
        }

        return [
            ...$payload,
            ...$extra,
            'school' => $school,
            'year' => $year,
            'profile' => $profile,
            'fundSource' => $this->fundSelectionLabel($year->fundSource?->name ?? $year->fund_source ?? '-'),
            'presentation' => $presentation,
            'columns' => $columns,
            'rows' => $rows,
            'statement' => $this->statement($reportKey, (string) $summary['period_label']),
            'orientation' => $this->orientation($presentation),
            'paper' => $this->paper($presentation),
            'fileName' => $this->fileName($payload['report']['label'], (string) $summary['period_label']),
            'generatedAt' => now(),
        ];
    }

    private function presentation(string $reportKey): string
    {
        return match ($reportKey) {
            'bku' => 'bku_ledger',
            'buku_pembantu_kas' => 'cash_ledger',
            'buku_pembantu_bank' => 'bank_ledger',
            'buku_pembantu_pajak' => 'tax',
            'rekapitulasi_pengeluaran_dana_bos' => 'rekap_bosp',
            'bpk_bos' => 'bpk_bos',
            'bos_a1' => 'bos_a1',
            'k7b' => 'k7b',
            'k7c' => 'k7c',
            'format_k7' => 'k7',
            'format_k2' => 'k2',
            'rpd_bos' => 'rpd',
            'sptjm' => 'sptjm_doc',
            'laporan_bhp', 'laporan_bma' => 'item_recap',
            'kertas_kerja' => 'kertas_kerja',
            'rekap_belanja_modal_barang_jasa', 'rekap_bmd',
            'rekap_belanja_dana_bos' => 'account_summary',
            'lampiran_berita_acara_rekonsiliasi' => 'transaction_recap',
            default => 'statement',
        };
    }

    /** @return array{0:list<array{key:string,label:string,type:string}>,1:list<array<string,mixed>>} */
    private function table(string $presentation, Collection $transactions, string $scope = '', ?int $period = null, string $reportKey = ''): array
    {
        return match ($presentation) {
            'bku_ledger' => [$this->bkuLedgerColumns(), $this->bkuLedgerRows($scope, $period)],
            'ledger' => [$this->ledgerColumns(), $this->ledgerRows($transactions)],
            'cash_ledger' => [$this->bkuLedgerColumns(), $this->bkuLedgerRows($scope, $period, true)],
            'bank_ledger' => [$this->ledgerColumns(), $this->ledgerRows($this->bankTransactions($transactions))],
            'tax' => [$this->taxColumns(), $this->taxRows($transactions)],
            'rekap_bosp' => [$this->rekapBospColumns(), $this->rekapBospRows($scope, $period)],
            'bpk_bos' => [[], []],
            'k7b' => [[], []],
            'k7c' => [[], []],
            'k7' => [[], []],
            'k2' => [[], []],
            'rpd' => [[], []],
            'sptjm_doc' => [[], []],
            'item_recap' => [$this->itemRecapColumns(), $this->itemRecapRows($scope, $period, $reportKey)],
            'kertas_kerja' => [$this->kertasKerjaColumns(), $this->kertasKerjaRows()],
            'account_summary' => [$this->accountColumns(), $this->accountRows($transactions)],
            'transaction_recap' => [$this->recapColumns(), $this->recapRows($transactions)],
            'bos_a1' => [[], []],
            default => [$this->accountColumns(), $this->accountRows($transactions)],
        };
    }

    /**
     * Laporan BPK Dinas (REKAP REALISASI PENGGUNAAN DANA BOSP): DATA SEKOLAH +
     * DATA REALISASI KEUANGAN (saldo awal, pendapatan operasional, belanja
     * operasional a–g, belanja modal KIB A–F, saldo akhir) + tanda tangan.
     *
     * Aturan nilai (diverifikasi terhadap contoh resmi SDN 316 Ranto
     * Panjang TA 2026 — sheet triwulan, semester, dan tahunan):
     * - seluruh baris kas periode diagregat tanpa saringan sumber dana;
     *   rincian per dana mengikuti klasifikasi nama sumber dana baris
     *   (Reguler/Kinerja/Afirmasi) agar rincian selalu menjumlah ke total;
     * - belanja per kategori dari KODE_REKENING (bukan uraian);
     * - Terima Dana BOS distinct (dana+bukti+tanggal+nominal) karena ARKAS
     *   menduplikasi baris terima per revisi anggaran; baris Reguler
     *   berlabel semester pencairan, baris Kinerja/Afirmasi berlabel dana;
     * - Bunga Bank diagregat per bulan (bulanan/triwulan), per triwulan
     *   (semester), atau per semester (tahunan); semua sub-periode dalam
     *   rentang tampil walau nol; Beban Bunga Bank = total bunga bank
     *   periode (pass-through);
     * - Setor Tunai adalah pergeseran tunai ke bank, bukan pendapatan
     *   (konsisten dengan BKU/A1), sehingga barisnya tampil kosong;
     * - pemeliharaan tidak mempunyai penanda kapitalisasi pada data
     *   mirror, sehingga seluruhnya dilaporkan pada jenis "tidak menambah
     *   nilai" dan jenis "menambah nilai" tampil "-";
     * - tanggal saldo akhir adalah akhir periode (bukan tanggal transaksi
     *   terakhir); saldo akhir tanpa baris Saldo Awal periode berikutnya
     *   dianggap seluruhnya di bank (pola resmi: Kas Bank = total).
     *
     * @return array<string,mixed>
     */
    private function bpkData(string $scope, ?int $period): array
    {
        $months = $this->scopeMonths($scope, $period);
        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);
        $fundNames = FundSource::query()->pluck('name', 'id')->all();

        $fundZeros = ['reguler' => 0.0, 'kinerja' => 0.0, 'afirmasi' => 0.0];
        $opZeros = ['persediaan' => 0.0, 'perjalanan' => 0.0, 'pemeliharaan' => 0.0, 'koran' => 0.0, 'makan' => 0.0, 'jasa' => 0.0];
        $modalZeros = ['A' => 0.0, 'B' => 0.0, 'C' => 0.0, 'D' => 0.0, 'E' => 0.0, 'F' => 0.0];

        $data = [
            'openingBank' => 0.0, 'openingCash' => 0.0, 'openingBankByFund' => $fundZeros,
            'openingDate' => '', 'openingLabel' => '',
            'terimaRows' => [], 'terimaTotal' => 0.0,
            'terimaReguler' => 0.0, 'terimaKinerja' => 0.0, 'terimaAfirmasi' => 0.0,
            'bungaRows' => [], 'bungaTotal' => 0.0,
            'setorTotal' => 0.0,
            'op' => $opZeros,
            'opByFund' => ['reguler' => $opZeros, 'kinerja' => $opZeros, 'afirmasi' => $opZeros],
            'opReguler' => $opZeros,
            'modal' => $modalZeros,
            'modalByFund' => ['reguler' => $modalZeros, 'kinerja' => $modalZeros, 'afirmasi' => $modalZeros],
            'modalReguler' => $modalZeros,
            'pemeliharaanMenambah' => 0.0, 'pemeliharaanTidakMenambah' => 0.0,
            'bebanBunga' => 0.0,
            'finalDate' => '', 'closingLabel' => '',
        ];

        if ($months !== []) {
            $firstMonth = min($months);
            $firstDate = Carbon::create($year, $firstMonth, 1);
            $endDate = Carbon::create($year, max($months), 1)->endOfMonth();
            $data['openingDate'] = $firstDate->format('d-m-Y');
            $data['openingLabel'] = 'SALDO AWAL '.mb_strtoupper($firstDate->translatedFormat('d F')).' (Saldo Bank + Saldo Kas Tunai)';
            $data['finalDate'] = $endDate->format('d-m-Y');
            $data['closingLabel'] = 'SALDO AKHIR '.mb_strtoupper($endDate->translatedFormat('d F Y')).' (TOTAL)';

            $placeholders = implode(',', array_fill(0, count($months), '?'));
            $records = DB::connection('school')->table('arkas_mirror_kas_umum')
                ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
                ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
                ->orderByRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI')")
                ->orderBy('id')
                ->get(['payload'])
                ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER));

            $receivedKeys = [];
            $terimaByBucket = ['reguler' => [], 'kinerja' => [], 'afirmasi' => []];
            $bungaByMonth = [];
            foreach ($records as $payload) {
                $rek = (string) ($payload['REK_BKU'] ?? '');
                $amount = (float) ($payload['JUMLAH'] ?? 0);
                $date = (string) ($payload['TANGGAL_TRANSAKSI'] ?? '');
                $bucket = $this->bpkFundBucket($payload, $fundNames);

                // Varian "Sisa" ARKAS (mis. "Saldo Awal Bank Sisa")
                // diperlakukan sama dengan bentuk dasarnya, mengikuti
                // aturan bulan-pertama bkuLedgerRows().
                $baseRek = $this->bkuBaseRek($rek);
                if (in_array($baseRek, ['Saldo Awal Bank', 'Saldo Awal Tunai'], true) && (int) substr($date, 5, 2) === $firstMonth) {
                    if ($baseRek === 'Saldo Awal Bank') {
                        $data['openingBank'] += $amount;
                        $data['openingBankByFund'][$bucket] += $amount;
                    } else {
                        $data['openingCash'] += $amount;
                    }

                    continue;
                }
                if ($rek === 'Terima Dana BOS') {
                    $key = $bucket.'|'.(string) ($payload['NO_BUKTI'] ?? '').'|'.$date.'|'.$amount;
                    if (! isset($receivedKeys[$key])) {
                        $receivedKeys[$key] = true;
                        $data['terimaTotal'] += $amount;
                        $data['terima'.ucfirst($bucket)] += $amount;
                        $terimaByBucket[$bucket][] = ['date' => $date, 'amount' => $amount];
                    }

                    continue;
                }
                if ($rek === 'Bunga Bank') {
                    $data['bungaTotal'] += $amount;
                    $month = (int) substr($date, 5, 2);
                    if ($month >= 1 && $month <= 12) {
                        $bungaByMonth[$month] = ($bungaByMonth[$month] ?? 0.0) + $amount;
                    }

                    continue;
                }
                if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'BELANJA') {
                    continue;
                }
                $category = $this->bpkBelanjaCategory((string) ($payload['KODE_REKENING'] ?? ''));
                if ($category === null) {
                    continue;
                }
                [$group, $key] = $category;
                $data[$group][$key] += $amount;
                $data[$group.'ByFund'][$bucket][$key] += $amount;
            }

            $data['terimaRows'] = $this->bpkTerimaRows($terimaByBucket, $firstMonth);
            $data['bungaRows'] = $this->bpkBungaRows($scope, $months, $bungaByMonth, $year);
            $data['bebanBunga'] = $data['bungaTotal'];
            $data['pemeliharaanTidakMenambah'] = $data['op']['pemeliharaan'];
        }

        $data['opReguler'] = $data['opByFund']['reguler'];
        $data['modalReguler'] = $data['modalByFund']['reguler'];
        $data = $this->bpkTotals($data);
        $data['closingBank'] = 0.0;
        $data['closingCash'] = 0.0;
        if ($months !== []) {
            $nextStart = Carbon::create($year, max($months), 1)->addMonth()->format('Y-m-d');
            $foundClosing = false;
            foreach (DB::connection('school')->table('arkas_mirror_kas_umum')
                ->whereRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI') = ?", [$nextStart])
                ->get(['payload']) as $row) {
                $payload = array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER);
                // Varian "Sisa" ARKAS diperlakukan sama dengan bentuk dasarnya.
                $closingBaseRek = $this->bkuBaseRek((string) ($payload['REK_BKU'] ?? ''));
                if ($closingBaseRek === 'Saldo Awal Bank') {
                    $data['closingBank'] += (float) ($payload['JUMLAH'] ?? 0);
                    $foundClosing = true;
                } elseif ($closingBaseRek === 'Saldo Awal Tunai') {
                    $data['closingCash'] += (float) ($payload['JUMLAH'] ?? 0);
                    $foundClosing = true;
                }
            }
            if (! $foundClosing) {
                $data['closingBank'] = $data['closing'];
                $data['closingCash'] = 0.0;
            }
        }

        return $data;
    }

    /**
     * Klasifikasi sumber dana baris kas untuk rincian BPK, mengikuti nama
     * sumber dana (pola RkasReportService::fundColumnIndex). Baris tanpa
     * ID_REF_SUMBER_DANA atau dana di luar Kinerja/Afirmasi dianggap
     * Reguler agar rincian selalu menjumlah ke total kategori.
     *
     * @param  array<int|string,string>  $fundNames
     */
    private function bpkFundBucket(array $payload, array $fundNames): string
    {
        $name = mb_strtoupper((string) ($fundNames[(int) ($payload['ID_REF_SUMBER_DANA'] ?? 0)] ?? ''));

        if (str_contains($name, 'AFIRMASI')) {
            return 'afirmasi';
        }
        if (str_contains($name, 'KINERJA')) {
            return 'kinerja';
        }

        return 'reguler';
    }

    /**
     * Baris pencairan Dana BOSP mengikuti tata letak resmi: pencairan
     * Reguler berlabel semester pencairannya, pencairan Kinerja/Afirmasi
     * berlabel sumber dananya; dana tanpa pencairan tetap tampil satu
     * baris (kosong untuk Reguler, "-" untuk Kinerja/Afirmasi).
     *
     * @param  array{reguler:list<array{date:string,amount:float}>,kinerja:list<array{date:string,amount:float}>,afirmasi:list<array{date:string,amount:float}>}  $byBucket
     * @return list<array{label:string,date:string,amount:float|null}>
     */
    private function bpkTerimaRows(array $byBucket, int $firstMonth): array
    {
        $rows = [];
        foreach ($byBucket['reguler'] as $row) {
            $month = (int) substr($row['date'], 5, 2);
            $rows[] = [
                'label' => 'SEMESTER '.($month >= 1 && $month <= 6 ? 'I' : 'II'),
                'date' => $row['date'] !== '' ? Carbon::parse($row['date'])->format('d-m-Y') : '',
                'amount' => $row['amount'],
            ];
        }
        if ($byBucket['reguler'] === []) {
            $rows[] = ['label' => 'SEMESTER '.($firstMonth <= 6 ? 'I' : 'II'), 'date' => '', 'amount' => null];
        }
        foreach (['kinerja' => 'BOSP Kinerja', 'afirmasi' => 'BOSP Afirmasi'] as $bucket => $label) {
            if ($byBucket[$bucket] === []) {
                $rows[] = ['label' => $label, 'date' => '', 'amount' => 0.0];

                continue;
            }
            foreach ($byBucket[$bucket] as $row) {
                $rows[] = [
                    'label' => $label,
                    'date' => $row['date'] !== '' ? Carbon::parse($row['date'])->format('d-m-Y') : '',
                    'amount' => $row['amount'],
                ];
            }
        }

        return $rows;
    }

    /**
     * Baris bunga bank diagregat per sub-periode resmi: per bulan untuk
     * cakupan bulanan/triwulan, per triwulan untuk semester, per semester
     * untuk tahunan. Semua sub-periode dalam rentang tampil walau nol.
     *
     * @param  list<int>  $months
     * @param  array<int,float>  $byMonth
     * @return list<array{label:string,endDate:string,amount:float}>
     */
    private function bpkBungaRows(string $scope, array $months, array $byMonth, int $year): array
    {
        $roman = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];
        $groups = [];
        if ($scope === SpjPeriodicReportRegistry::SCOPE_SEMESTER) {
            $quarters = [];
            foreach ($months as $month) {
                $quarters[(int) ceil($month / 3)] = true;
            }
            foreach (array_keys($quarters) as $quarter) {
                $groups[] = ['label' => 'Triwulan '.$roman[$quarter], 'months' => range((($quarter - 1) * 3) + 1, $quarter * 3)];
            }
        } elseif ($scope === SpjPeriodicReportRegistry::SCOPE_ANNUAL) {
            foreach ([1, 2] as $semester) {
                $groups[] = ['label' => 'Semester '.$roman[$semester], 'months' => range((($semester - 1) * 6) + 1, $semester * 6)];
            }
        } else {
            foreach ($months as $month) {
                $groups[] = ['label' => 'Bulan '.Carbon::create($year, $month, 1)->translatedFormat('F Y'), 'months' => [$month]];
            }
        }

        return array_map(function (array $group) use ($byMonth, $year): array {
            $amount = 0.0;
            foreach ($group['months'] as $month) {
                $amount += $byMonth[$month] ?? 0.0;
            }

            return [
                'label' => $group['label'],
                'endDate' => Carbon::create($year, max($group['months']), 1)->endOfMonth()->format('d-m-Y'),
                'amount' => $amount,
            ];
        }, $groups);
    }

    /** @return array<string,mixed> */
    private function bpkTotals(array $data): array
    {
        $opTotal = array_sum($data['op']) + $data['bebanBunga'];
        $modalTotal = array_sum($data['modal']);
        $masuk = $data['terimaTotal'] + $data['bungaTotal'] + $data['setorTotal'];
        $keluar = $opTotal + $modalTotal;
        $opening = $data['openingBank'] + $data['openingCash'];
        $data['opTotal'] = $opTotal;
        $data['modalTotal'] = $modalTotal;
        $data['masukTotal'] = $masuk;
        $data['keluarTotal'] = $keluar;
        $data['closing'] = $opening + $masuk - $keluar;

        return $data;
    }

    /**
     * Kecocokan sumber dana baris kas mirror dengan konteks aktif.
     * Baris tanpa ID_REF_SUMBER_DANA (data lama) tetap lolos agar tidak
     * hilang dari laporan.
     */
    private function kasMatchesFund(array $payload, int $fundSourceId): bool
    {
        $fund = (int) ($payload['ID_REF_SUMBER_DANA'] ?? 0);

        return $fund <= 0 || $fund === $fundSourceId;
    }

    /** @return list<int> */
    private function fundFilterIds(): array
    {
        if ($this->fundFilterIds !== null) {
            return $this->fundFilterIds;
        }

        $active = (int) ($this->context->fundSourceId() ?? 0);

        return $active > 0 ? [$active] : [];
    }

    /**
     * Kecocokan sumber dana baris kas terhadap pilihan laporan:
     * baris tanpa ID_REF_SUMBER_DANA tetap lolos (pola lama); selain
     * itu ID baris harus termasuk sumber dana terpilih.
     */
    private function kasMatchesFunds(array $payload): bool
    {
        $fund = (int) ($payload['ID_REF_SUMBER_DANA'] ?? 0);
        if ($fund <= 0) {
            return true;
        }

        $ids = $this->fundFilterIds();

        return $ids === [] || in_array($fund, $ids, true);
    }

    /** Label sumber dana untuk kop dokumen: gabungan nama bila multi-pilih. */
    private function fundSelectionLabel(string $fallback): string
    {
        $ids = $this->fundFilterIds();
        if (count($ids) <= 1) {
            return $fallback;
        }

        $names = collect($this->reports->fundOptions())
            ->whereIn('id', $ids)
            ->pluck('name')
            ->all();

        return $names === [] ? $fallback : implode(' + ', $names);
    }

    /**
     * Baris anggaran gabungan sumber dana terpilih: snapshot revisi
     * disahkan terakhir per sumber dana (pola RPD), baris digabung.
     *
     * @return Collection<int,array>
     */
    private function budgetRowsForSelectedFunds(int $year): Collection
    {
        $rows = collect();
        foreach ($this->fundFilterIds() as $fundId) {
            $revisions = $this->budgets->revisions($fundId, $year);
            $latestApprovedId = collect($revisions)->where('status', 'approved')->last()['id'] ?? null;
            $snapshot = $this->budgets->snapshot($fundId, $year, $latestApprovedId === null ? null : [$latestApprovedId]);
            $rows = $rows->concat($snapshot['rows'] ?? collect());
        }

        return $rows;
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function itemRecapColumns(): array
    {
        return [
            ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text'],
            ['key' => 'activity', 'label' => 'Kode Kegiatan', 'type' => 'text'],
            ['key' => 'account', 'label' => 'Kode Rekening', 'type' => 'text'],
            ['key' => 'evidence', 'label' => 'No. Bukti', 'type' => 'text'],
            ['key' => 'item_code', 'label' => 'ID Barang', 'type' => 'text'],
            ['key' => 'description', 'label' => 'Uraian Barang', 'type' => 'text'],
            ['key' => 'quantity', 'label' => 'Jumlah Barang', 'type' => 'text'],
            ['key' => 'unit', 'label' => 'Satuan', 'type' => 'text'],
            ['key' => 'unit_price', 'label' => 'Harga Satuan', 'type' => 'money'],
            ['key' => 'amount', 'label' => 'Realisasi', 'type' => 'money'],
        ];
    }

    /**
     * Baris Laporan Barang Habis Pakai (BHP) & Belanja Modal / Aset (BMA)
     * model ekspor ARKAS "REKAPITULASI REALISASI BELANJA DANA BOSP": satu
     * baris per barang dari baris kas BELANJA mirror pada bulan-bulan
     * periode (bulanan/triwulan/semester/tahunan mengikuti scopeMonths).
     *
     * Aturan nilai (diverifikasi terhadap contoh resmi ARKAS SDN 316 Ranto
     * Panjang, realisasi Maret/Juni/September 2026):
     * - klasifikasi murni dari KODE_REKENING baris: BHP = awalan
     *   `5.1.02.01.01` (Belanja Barang Pakai Habis), BMA = awalan `5.2.`
     *   (Belanja Modal); konsumsi (rincian makanan/minuman `0052`/`0053`/
     *   `0055`/`0056`/`0057`/`0058`) dikeluarkan dari BHP — bukan barang
     *   persediaan;
     * - jumlah barang dari VOLUME baris kas; harga satuan = JUMLAH / VOLUME
     *   (persis cara ARKAS menurunkan harga satuan pada ekspornya);
     *   realisasi = JUMLAH baris;
     * - baris anak pajak (PARENT_ID_KAS_UMUM terisi + penanda pajak) bukan
     *   barang dan dikeluarkan;
     * - kode kegiatan via rantai yang sama dengan BKU
     *   (bkuActivityChainMaps/bkuActivityCode);
     * - satuan barang dari SATUAN baris rapbs_periode (rantai
     *   ID_RAPBS_PERIODE baris), '-' bila tidak tersedia;
     * - uraian barang memakai deskripsi item isian operator
     *   (transaction_items.item_description, peta overlay yang sama dengan
     *   BKU) bila diisi; kosong mengikuti URAIAN mirror;
     * - ID Barang tidak tersedia pada data mirror SPJ sehingga kolomnya
     *   diisi '-' (preseden placeholder No. Rekening pada BPK Dinas).
     *
     * @return list<array<string,mixed>>
     */
    private function itemRecapRows(string $scope, ?int $period, string $reportKey): array
    {
        $months = $this->scopeMonths($scope, $period);
        if ($months === [] || ! in_array($reportKey, ['laporan_bhp', 'laporan_bma'], true)) {
            return [];
        }

        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);
        $fundSourceId = $this->context->fundSourceId() ?? 0;
        $isBhp = $reportKey === 'laporan_bhp';

        $placeholders = implode(',', array_fill(0, count($months), '?'));
        $records = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
            ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
            ->orderByRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI')")
            ->orderBy('id')
            ->get(['payload'])
            ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER));

        $chainMaps = $this->bkuActivityChainMaps($records);
        $rkasMap = [];
        if (Schema::connection('school')->hasTable('arkas_rkas_items')) {
            $rkasMap = DB::connection('school')->table('arkas_rkas_items')
                ->pluck('activity_code', 'source_rapbs_id')
                ->mapWithKeys(fn ($code, $key): array => [strtoupper(trim((string) $key)) => (string) $code])
                ->all();
        }
        $kegiatanCache = [];
        $operatorMaps = $this->bkuOperatorMaps($records);
        $unitMap = $this->itemRecapUnitMap($records);

        $rows = [];
        foreach ($records as $payload) {
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'BELANJA') {
                continue;
            }
            if (! $this->kasMatchesFunds($payload)) {
                continue;
            }
            if ($this->itemRecapIsTaxChild($payload)) {
                continue;
            }
            $account = trim((string) ($payload['KODE_REKENING'] ?? ''));
            $matches = $isBhp
                ? str_starts_with($account, '5.1.02.01.01') && ! $this->itemRecapIsKonsumsi($account)
                : str_starts_with($account, '5.2.');
            if (! $matches) {
                continue;
            }

            $amount = (float) ($payload['JUMLAH'] ?? 0);
            $quantity = isset($payload['VOLUME']) && is_numeric($payload['VOLUME']) ? (float) $payload['VOLUME'] : null;
            $date = (string) ($payload['TANGGAL_TRANSAKSI'] ?? '');

            $periodeId = (string) ($payload['ID_RAPBS_PERIODE'] ?? '');
            if ($periodeId === '' && filled($payload['PARENT_ID_KAS_UMUM'] ?? null)) {
                $parent = $records->firstWhere('ID_KAS_UMUM', (string) $payload['PARENT_ID_KAS_UMUM']);
                $periodeId = (string) (is_array($parent) ? ($parent['ID_RAPBS_PERIODE'] ?? '') : '');
            }
            $unit = $periodeId !== '' ? ($unitMap[$periodeId] ?? '') : '';

            $operatorDescription = $this->bkuItemLine($payload, $operatorMaps);

            $rows[] = [
                'date' => $date !== '' ? Carbon::parse($date)->format('d-m-Y') : '-',
                'activity' => $this->bkuActivityCode($payload, $records, $kegiatanCache, $rkasMap, $chainMaps),
                'account' => $account !== '' ? $account : '-',
                'evidence' => (string) ($payload['NO_BUKTI'] ?? '') ?: '-',
                'item_code' => '-',
                'description' => $operatorDescription !== '' ? $operatorDescription : (trim((string) ($payload['URAIAN'] ?? '')) ?: '-'),
                'quantity' => $quantity === null ? '-' : $this->itemRecapQuantity($quantity),
                'unit' => $unit !== '' ? $unit : '-',
                'unit_price' => $quantity !== null && $quantity > 0 ? $amount / $quantity : 0.0,
                'amount' => $amount,
            ];
        }

        return $rows;
    }

    /**
     * Peta satuan barang per periode anggaran: SATUAN pada payload
     * rapbs_periode, dikunci ID_RAPBS_PERIODE baris kas (rantai yang sama
     * dengan kode kegiatan BKU; baris tanpa periode sendiri mengikuti
     * induknya).
     *
     * @param  Collection<int,array<string,mixed>>  $records
     * @return array<string,string>
     */
    private function itemRecapUnitMap(Collection $records): array
    {
        $periodeIds = [];
        foreach ($records as $payload) {
            $id = (string) ($payload['ID_RAPBS_PERIODE'] ?? '');
            if ($id === '' && filled($payload['PARENT_ID_KAS_UMUM'] ?? null)) {
                $parent = $records->firstWhere('ID_KAS_UMUM', (string) $payload['PARENT_ID_KAS_UMUM']);
                $id = (string) (is_array($parent) ? ($parent['ID_RAPBS_PERIODE'] ?? '') : '');
            }
            if ($id !== '') {
                $periodeIds[$id] = true;
            }
        }

        $map = [];
        if ($periodeIds !== []) {
            $rows = DB::connection('school')->table('arkas_mirror_rapbs_periode')
                ->whereIn('source_key', array_keys($periodeIds))
                ->get(['source_key', 'payload']);
            foreach ($rows as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true) ?? [];
                $unit = ArkasMirrorResolver::field($payload, ['SATUAN', 'S1', 'S2', 'S3', 'S4']);
                $map[(string) $row->source_key] = is_scalar($unit) ? trim((string) $unit) : '';
            }
        }

        return $map;
    }

    /**
     * Konsumsi (makanan/minuman) berada di dalam kelompok Barang Pakai
     * Habis tetapi bukan barang persediaan, sehingga tidak masuk Laporan
     * BHP. Pembedanya adalah kode rekening rincian objeknya — bukan uraian
     * barang: `0052` Makanan dan Minuman Rapat, `0053` Jamuan Tamu, `0055`
     * pada Fasilitas Pelayanan Urusan Pendidikan, `0056` Urusan Kesehatan,
     * `0057` Urusan Sosial, `0058` Aktivitas Lapangan (Bagan Akun Standar;
     * kategori `makan` pada BPK Dinas memakai pembeda yang sama persis —
     * `bpkBelanjaCategory()` memanggil method ini). Rincian `0054` Penambah Daya Tahan Tubuh bukan
     * makanan/minuman dan tetap diperlakukan sebagai barang.
     */
    private function itemRecapIsKonsumsi(string $account): bool
    {
        return in_array($account, ['5.1.02.01.01.0052', '5.1.02.01.01.0053', '5.1.02.01.01.0055', '5.1.02.01.01.0056', '5.1.02.01.01.0057', '5.1.02.01.01.0058'], true);
    }

    /**
     * Baris anak pajak menggantung pada baris belanja induknya dan bukan
     * merupakan barang; dikenali dari PARENT_ID_KAS_UMUM + penanda pajak.
     *
     * @param  array<string,mixed>  $payload
     */
    private function itemRecapIsTaxChild(array $payload): bool
    {
        if (blank($payload['PARENT_ID_KAS_UMUM'] ?? null)) {
            return false;
        }

        foreach (['IS_PPN', 'IS_PPH21', 'IS_PPH22', 'IS_PPH23', 'IS_PPH4', 'IS_SSPD'] as $flag) {
            $value = $payload[$flag] ?? null;
            if ($value === true || (is_numeric($value) && (float) $value > 0) || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'ya'], true))) {
                return true;
            }
        }

        return false;
    }

    private function itemRecapQuantity(float $quantity): string
    {
        if (floor($quantity) === $quantity) {
            return number_format($quantity, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($quantity, 2, ',', '.'), '0'), ',');
    }

    /**
     * Blok judul & tanda tangan Laporan BHP/BMA mengikuti ekspor ARKAS:
     * judul rekapitulasi + label periode (BULAN/TRIWULAN/SEMESTER/TAHUN) +
     * kode sudut (BHP/BMA) + tanggal tanda tangan di akhir periode.
     *
     * @param  array<string,mixed>  $summary
     * @param  list<array<string,mixed>>  $rows
     * @return array<string,mixed>
     */
    private function itemRecapData(string $scope, ?int $period, string $reportKey, array $summary, School $school, int $year, array $rows): array
    {
        $isBhp = $reportKey === 'laporan_bhp';
        $roman = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];
        $periodLine = match ($scope) {
            SpjPeriodicReportRegistry::SCOPE_MONTHLY => 'BULAN : '.mb_strtoupper($this->registry->monthName((int) $period)).' TAHUN : '.$year,
            SpjPeriodicReportRegistry::SCOPE_QUARTERLY => 'TRIWULAN : '.($roman[(int) $period] ?? (string) $period).' TAHUN : '.$year,
            SpjPeriodicReportRegistry::SCOPE_SEMESTER => 'SEMESTER : '.($roman[(int) $period] ?? (string) $period).' TAHUN : '.$year,
            default => 'TAHUN : '.$year,
        };

        $signedDate = '';
        try {
            if (filled($summary['date_to'] ?? null)) {
                $signedDate = Carbon::parse((string) $summary['date_to'])->translatedFormat('d F Y');
            }
        } catch (\Throwable) {
            $signedDate = '';
        }

        $villageDistrict = collect([
            trim((string) ($school->desa ?? '')) ?: null,
            filled($school->district ?? null) ? 'Kec. '.$school->district : null,
        ])->filter()->implode(', ');

        return [
            'title' => $isBhp
                ? 'REKAPITULASI REALISASI BELANJA DANA BOSP ( BARANG HABIS PAKAI )'
                : 'REKAPITULASI REALISASI BELANJA DANA BOSP ( BARANG MODAL / ASET )',
            'tag' => $isBhp ? 'BHP' : 'BMA',
            'periodLine' => $periodLine,
            'villageDistrict' => $villageDistrict !== '' ? $villageDistrict : '-',
            'total' => (float) array_sum(array_map(fn (array $row): float => (float) ($row['amount'] ?? 0), $rows)),
            'signedPlace' => filled($school->district ?? null) ? 'Kec. '.$school->district : '',
            'signedDate' => $signedDate,
        ];
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function kertasKerjaColumns(): array
    {
        return [
            ['key' => 'code', 'label' => 'Kode Rekening', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Uraian', 'type' => 'text'],
            ['key' => 'anggaran', 'label' => 'Anggaran', 'type' => 'money'],
            ['key' => 'realisasi', 'label' => 'Realisasi', 'type' => 'money'],
            ['key' => 'sisa', 'label' => 'Sisa', 'type' => 'money'],
            ['key' => 'persen', 'label' => '%', 'type' => 'text'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function kertasKerjaRows(): array
    {
        return array_map(fn (array $row): array => [
            'code' => $row['code'],
            'name' => $row['name'],
            'anggaran' => $row['anggaran'],
            'realisasi' => $row['realisasi'],
            'sisa' => $row['sisa'] ?? '',
            'persen' => $row['persen'],
            'row_class' => ($row['bold'] ?? false) ? 'kk-bold' : '',
        ], $this->kertasKerjaData()['rincian']);
    }

    /**
     * Nama rekening kanonis Bagan Akun Standar untuk simpul tampilan
     * Lembar Kertas Kerja (mengikuti dokumen resmi Dinas).
     *
     * @return array<string,string>
     */
    private function kertasKerjaAccountNames(): array
    {
        return [
            '5' => 'BELANJA',
            '5.1' => 'BELANJA OPERASI',
            '5.1.01' => 'BELANJA PEGAWAI',
            '5.1.02' => 'BELANJA BARANG DAN JASA',
            '5.1.02.01' => 'BELANJA BARANG',
            '5.1.02.02' => 'BELANJA JASA',
            '5.1.02.03' => 'BELANJA PEMELIHARAAN',
            '5.1.02.04' => 'BELANJA PERJALANAN DINAS',
            '5.2' => 'BELANJA MODAL',
            '5.2.01' => 'BELANJA MODAL TANAH',
            '5.2.02' => 'BELANJA MODAL PERALATAN DAN MESIN',
            '5.2.03' => 'BELANJA MODAL GEDUNG DAN BANGUNAN',
            '5.2.04' => 'BELANJA MODAL JALAN, JARINGAN, DAN IRIGASI',
            '5.2.05' => 'BELANJA MODAL ASET TETAP LAINNYA',
            '5.2.06' => 'BELANJA MODAL ASET LAINNYA',
        ];
    }

    /**
     * Semester (1/2) pecahan rapbs_periode: dari koordinat semester,
     * fallback bulan, fallback triwulan. Null bila tak terkoordinat.
     */
    /**
     * Aturan sub-rincian Kertas Kerja dari tabel account_hierarchies
     * (baris definisi group_key terisi pada database sekolah aktif);
     * bila tabel/kolom/barisnya belum ada, memakai aturan bawaan.
     *
     * @return array<string,array{display:list<string>,lainnya:string,match:list<array{0:string,1:list<string>,2:list<string>}>}>
     */
    private function kertasKerjaSubRules(): array
    {
        try {
            $schema = Schema::connection('school');
            if ($schema->hasTable('account_hierarchies') && $schema->hasColumn('account_hierarchies', 'group_key')) {
                $rows = DB::connection('school')->table('account_hierarchies')
                    ->whereNotNull('group_key')
                    ->get(['account_name', 'group_key', 'parent_code', 'match_keywords', 'match_codes', 'sort_order', 'check_order'])
                    ->map(fn ($row): array => (array) $row)
                    ->all();
                if ($rows !== []) {
                    $rules = KertasKerjaAccountGroups::rulesFromDefinitions($rows);
                    if ($rules !== []) {
                        return $rules;
                    }
                }
            }
        } catch (\Throwable) {
            // Database sekolah belum siap: pakai aturan bawaan.
        }

        return KertasKerjaAccountGroups::defaultRules();
    }

    /**
     * Bulan (1-12) pecahan rapbs_periode: dari koordinat bulan,
     * fallback triwulan (bulan pertamanya), fallback semester
     * (bulan pertamanya). Null bila tak terkoordinat.
     */
    private function kertasKerjaFractionMonth(array $fraction): ?int
    {
        $month = (int) ($fraction['__MONTH_NUMBER'] ?? 0);
        if ($month >= 1 && $month <= 12) {
            return $month;
        }
        $quarter = (int) ($fraction['__QUARTER_NUMBER'] ?? 0);
        if ($quarter >= 1 && $quarter <= 4) {
            return (($quarter - 1) * 3) + 1;
        }
        $semester = (int) ($fraction['__SEMESTER_NUMBER'] ?? 0);
        if ($semester === 1 || $semester === 2) {
            return (($semester - 1) * 6) + 1;
        }

        return null;
    }

    /**
     * Lembar Kertas Kerja Unit Kerja (model dokumen Dinas): rincian
     * anggaran vs realisasi per kode rekening + rencana pelaksanaan
     * anggaran per ember sub-periode. Tersedia untuk scope tahunan,
     * semester, dan triwulan.
     *
     * Aturan nilai:
     * - anggaran per rekening dari snapshot revisi disahkan terakhir
     *   (pola yang sama dengan RPD); kode lebih dalam dari 4 segmen
     *   digulung ke induk 4 segmennya;
     * - scope tahunan: anggaran Tabel 1 adalah pagu tahunan snapshot;
     *   scope semester/triwulan: anggaran Tabel 1 adalah jumlah
     *   pecahan arkas_mirror_rapbs_periode yang bulannya masuk
     *   cakupan periode (preseden RPD — baris tanpa pecahan
     *   terkoordinat tidak ikut);
     * - Tabel 2 membagi periode ke ember: tahunan = Tahap I/II
     *   (semester), semester = dua triwulannya, triwulan = tiga
     *   bulannya; anggaran ember dari pecahan per bulan, realisasi
     *   ember dari bulan tanggal transaksi;
     * - realisasi belanja dari baris kas BELANJA induk pada bulan
     *   cakupan (anak pajak dikeluarkan seperti Laporan BHP/BMA),
     *   bruto JUMLAH per KODE_REKENING, cocok sumber dana terpilih;
     * - realisasi pendapatan = Terima Dana BOS distinct
     *   (bukti+tanggal+nominal) seperti BPK/rekap BOSP;
     * - anggaran pendapatan per ember mengikuti total belanja per
     *   ember (anggaran berimbang, seperti dokumen aslinya).
     *
     * @return array<string,mixed>
     */
    private function kertasKerjaData(): array
    {
        $scope = $this->kkScope;
        $period = $this->kkPeriod;
        $cacheKey = $scope.'|'.($period ?? '-').'|'.implode(',', $this->fundFilterIds());
        if ($this->kertasKerjaCache !== null && $this->kertasKerjaCacheKey === $cacheKey) {
            return $this->kertasKerjaCache;
        }
        $this->kertasKerjaCacheKey = $cacheKey;

        $yearModel = FiscalYear::query()->with('fundSource')->find($this->context->fiscalYearId());
        $year = (int) ($yearModel?->year ?: now()->year);
        $school = $this->context->school();
        $fundName = $this->fundSelectionLabel((string) ($yearModel?->fundSource?->name ?? $yearModel?->fund_source ?? 'Dana BOSP'));

        $isAnnual = $scope === SpjPeriodicReportRegistry::SCOPE_ANNUAL;
        $months = $this->registry->periodMonths($scope, $period);
        if ($months === []) {
            $months = range(1, 12);
        }

        // Ember sub-periode untuk Tabel 2.
        $roman = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];
        if ($isAnnual) {
            $buckets = [range(1, 6), range(7, 12)];
            $bucketLabels = ['Tahap I', 'Tahap II'];
        } elseif ($scope === SpjPeriodicReportRegistry::SCOPE_SEMESTER) {
            $firstQuarter = ((int) $period - 1) * 2 + 1;
            $buckets = [range($months[0], $months[0] + 2), range($months[0] + 3, $months[0] + 5)];
            $bucketLabels = ['Triwulan '.$roman[$firstQuarter], 'Triwulan '.$roman[$firstQuarter + 1]];
        } else {
            $buckets = array_map(fn (int $month): array => [$month], $months);
            $bucketLabels = array_map(fn (int $month): string => $this->registry->monthName($month), $months);
        }
        $bucketCount = count($buckets);
        $bucketOf = function (int $month) use ($buckets): ?int {
            foreach ($buckets as $index => $bucketMonths) {
                if (in_array($month, $bucketMonths, true)) {
                    return $index;
                }
            }

            return null;
        };
        $zeros = array_fill(0, $bucketCount, 0.0);

        /** @var array<string,float> $anggaranLeafFull */
        $anggaranLeafFull = [];
        /** @var array<string,float> $anggaranLeafScoped */
        $anggaranLeafScoped = [];
        /** @var array<string,string> $namaRekening */
        $namaRekening = [];
        /** @var array<string,list<float>> $anggaranBucket */
        $anggaranBucket = ['5.1' => $zeros, '5.2' => $zeros];

        foreach ($this->budgetRowsForSelectedFunds($year) as $row) {
            $code = trim((string) ($row['account_code'] ?? ''));
            if ($code === '' || ! str_starts_with($code, '5')) {
                continue;
            }
            $anggaranLeafFull[$code] = ($anggaranLeafFull[$code] ?? 0.0) + (float) ($row['amount'] ?? 0);
            $name = trim((string) ($row['account_name'] ?? ''));
            if ($name !== '' && ! isset($namaRekening[$code])) {
                $namaRekening[$code] = $name;
            }
            $group = str_starts_with($code, '5.1') ? '5.1' : (str_starts_with($code, '5.2') ? '5.2' : null);
            foreach ((array) ($row['periods'] ?? []) as $fraction) {
                if (! is_array($fraction)) {
                    continue;
                }
                $fractionMonth = $this->kertasKerjaFractionMonth($fraction);
                if ($fractionMonth === null) {
                    continue;
                }
                $fractionAmount = (float) (ArkasMirrorResolver::field($fraction, ['JUMLAH', 'AMOUNT', 'JUMLAH_TOTAL']) ?? 0);
                if (in_array($fractionMonth, $months, true)) {
                    $anggaranLeafScoped[$code] = ($anggaranLeafScoped[$code] ?? 0.0) + $fractionAmount;
                }
                $bucketIndex = $bucketOf($fractionMonth);
                if ($group !== null && $bucketIndex !== null) {
                    $anggaranBucket[$group][$bucketIndex] += $fractionAmount;
                }
            }
        }

        $anggaranLeaf = $isAnnual ? $anggaranLeafFull : $anggaranLeafScoped;

        /** @var array<string,float> $realisasiLeaf */
        $realisasiLeaf = [];
        /** @var array<string,list<float>> $realisasiBucket */
        $realisasiBucket = ['5.1' => $zeros, '5.2' => $zeros];
        /** @var list<float> $terimaBucket */
        $terimaBucket = $zeros;
        $terimaTotal = 0.0;

        $recordsQuery = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year]);
        if (! $isAnnual) {
            $placeholders = implode(',', array_fill(0, count($months), '?'));
            $recordsQuery->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months);
        }
        $records = $recordsQuery
            ->orderByRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI')")
            ->orderBy('id')
            ->get(['payload'])
            ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER));

        $receivedKeys = [];
        foreach ($records as $payload) {
            if (! $this->kasMatchesFunds($payload)) {
                continue;
            }
            $amount = (float) ($payload['JUMLAH'] ?? 0);
            $month = (int) substr((string) ($payload['TANGGAL_TRANSAKSI'] ?? ''), 5, 2);
            $bucketIndex = $bucketOf($month);
            if ((string) ($payload['REK_BKU'] ?? '') === 'Terima Dana BOS') {
                $key = (string) ($payload['NO_BUKTI'] ?? '').'|'.(string) ($payload['TANGGAL_TRANSAKSI'] ?? '').'|'.$amount;
                if (! isset($receivedKeys[$key])) {
                    $receivedKeys[$key] = true;
                    $terimaTotal += $amount;
                    if ($bucketIndex !== null) {
                        $terimaBucket[$bucketIndex] += $amount;
                    }
                }

                continue;
            }
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'BELANJA') {
                continue;
            }
            if ($this->itemRecapIsTaxChild($payload)) {
                continue;
            }
            $code = trim((string) ($payload['KODE_REKENING'] ?? ''));
            if ($code === '' || ! str_starts_with($code, '5')) {
                continue;
            }
            $realisasiLeaf[$code] = ($realisasiLeaf[$code] ?? 0.0) + $amount;
            if ($bucketIndex !== null) {
                $group = str_starts_with($code, '5.1') ? '5.1' : (str_starts_with($code, '5.2') ? '5.2' : null);
                if ($group !== null) {
                    $realisasiBucket[$group][$bucketIndex] += $amount;
                }
            }
        }

        // Simpul tampilan: semua awalan kode daun sampai 4 segmen.
        $canonical = $this->kertasKerjaAccountNames();
        $nodeCodes = [];
        foreach (array_keys($anggaranLeaf + $realisasiLeaf) as $code) {
            $segments = explode('.', $code);
            $depth = min(4, count($segments));
            for ($d = 1; $d <= $depth; $d++) {
                $nodeCodes[implode('.', array_slice($segments, 0, $d))] = true;
            }
        }
        $sumUnder = function (array $leaf, string $node): float {
            $total = 0.0;
            foreach ($leaf as $code => $value) {
                if ($code === $node || str_starts_with($code, $node.'.')) {
                    $total += $value;
                }
            }

            return $total;
        };
        $nodes = [];
        foreach (array_keys($nodeCodes) as $node) {
            $anggaran = $sumUnder($anggaranLeaf, $node);
            $realisasi = $sumUnder($realisasiLeaf, $node);
            if ($anggaran <= 0 && $realisasi <= 0) {
                continue;
            }
            $name = $canonical[$node] ?? $namaRekening[$node] ?? null;
            if ($name === null) {
                foreach ($namaRekening as $code => $leafName) {
                    if (str_starts_with($code, $node.'.')) {
                        $name = $leafName;
                        break;
                    }
                }
            }
            $nodes[] = [
                'code' => $node,
                'name' => mb_strtoupper((string) ($name ?? $node)),
                'level' => substr_count($node, '.'),
                'anggaran' => $anggaran,
                'realisasi' => $realisasi,
            ];
        }
        usort($nodes, fn (array $a, array $b): int => strcmp($a['code'], $b['code']));

        $totalAnggaran = $sumUnder($anggaranLeaf, '5');
        $totalRealisasi = $sumUnder($realisasiLeaf, '5');

        $buatBaris = function (string $code, string $name, int $level, float $anggaran, float $realisasi, bool $bold, bool $section = false): array {
            return [
                'code' => $code,
                'name' => $name,
                'level' => $level,
                'anggaran' => $anggaran,
                'realisasi' => $realisasi,
                'sisa' => $anggaran - $realisasi,
                'persen' => $anggaran > 0 ? number_format($realisasi / $anggaran * 100, 1, ',', '.').'%' : '-',
                'bold' => $bold,
                'section' => $section,
            ];
        };

        // Sub-rincian di dalam induk 5.1.02.01 (Belanja Barang) dan
        // 5.1.02.02 (Belanja Jasa): rekening rincian di bawah induk
        // dikelompokkan mengikuti definisi pada tabel
        // account_hierarchies (baris group_key terisi; fallback aturan
        // bawaan KertasKerjaAccountGroups). Kode hierarki tidak
        // berubah — sub adalah penjabaran isi induk, dan sisa yang
        // tidak cocok masuk baris Lainnya agar jumlah sub selalu
        // sama dengan induknya.
        $subRules = $this->kertasKerjaSubRules();
        $subsByParent = [];
        foreach ($subRules as $parentCode => $rule) {
            $buckets = [];
            foreach (array_keys($anggaranLeaf + $realisasiLeaf) as $leafCode) {
                if ($leafCode !== $parentCode && ! str_starts_with($leafCode, $parentCode.'.')) {
                    continue;
                }
                $leafName = mb_strtolower((string) ($namaRekening[$leafCode] ?? ''));
                $bucketName = $rule['lainnya'];
                foreach ($rule['match'] as [$candidate, $keywords, $prefixes]) {
                    $matched = false;
                    foreach ($keywords as $keyword) {
                        if ($leafName !== '' && str_contains($leafName, $keyword)) {
                            $matched = true;
                            break;
                        }
                    }
                    if (! $matched) {
                        foreach ($prefixes as $prefix) {
                            if (str_starts_with($leafCode, $prefix.'.') || $leafCode === $prefix) {
                                $matched = true;
                                break;
                            }
                        }
                    }
                    if ($matched) {
                        $bucketName = $candidate;
                        break;
                    }
                }
                $buckets[$bucketName]['anggaran'] = ($buckets[$bucketName]['anggaran'] ?? 0.0) + ($anggaranLeaf[$leafCode] ?? 0.0);
                $buckets[$bucketName]['realisasi'] = ($buckets[$bucketName]['realisasi'] ?? 0.0) + ($realisasiLeaf[$leafCode] ?? 0.0);
            }
            $ordered = [];
            foreach ([...$rule['display'], $rule['lainnya']] as $bucketName) {
                $bucket = $buckets[$bucketName] ?? null;
                if ($bucket !== null && ($bucket['anggaran'] > 0 || $bucket['realisasi'] > 0)) {
                    $ordered[] = ['name' => $bucketName, 'anggaran' => $bucket['anggaran'], 'realisasi' => $bucket['realisasi']];
                }
            }
            if ($ordered !== []) {
                $subsByParent[$parentCode] = $ordered;
            }
        }

        $rincian = [];
        $rincian[] = $buatBaris('', 'PENDAPATAN', 0, $totalAnggaran, $terimaTotal, true, true);
        $rincian[] = $buatBaris('', mb_strtoupper($fundName), 1, $totalAnggaran, $terimaTotal, false);
        $rincian[] = $buatBaris('', 'JUMLAH PENDAPATAN', 0, $totalAnggaran, $terimaTotal, true);
        foreach ($nodes as $node) {
            $rincian[] = $buatBaris($node['code'], $node['name'], $node['level'], $node['anggaran'], $node['realisasi'], $node['level'] <= 1);
            foreach ($subsByParent[$node['code']] ?? [] as $sub) {
                $subRow = $buatBaris('', $sub['name'], $node['level'] + 1, $sub['anggaran'], $sub['realisasi'], false);
                $subRow['sub'] = true;
                $rincian[] = $subRow;
            }
        }
        $rincian[] = $buatBaris('', 'JUMLAH BELANJA', 0, $totalAnggaran, $totalRealisasi, true);
        $surplus = $terimaTotal - $totalRealisasi;
        $rincian[] = [
            'code' => '', 'name' => 'SURPLUS / (DEFISIT)', 'level' => 0,
            'anggaran' => 0.0, 'realisasi' => $surplus, 'sisa' => null, 'persen' => '-',
            'bold' => true, 'section' => false,
        ];

        $belanjaAnggaranBucket = [];
        for ($i = 0; $i < $bucketCount; $i++) {
            $belanjaAnggaranBucket[] = $anggaranBucket['5.1'][$i] + $anggaranBucket['5.2'][$i];
        }
        $tahap = [
            ['no' => '1', 'name' => 'Pendapatan', 'anggaran' => $belanjaAnggaranBucket, 'realisasi' => $terimaBucket],
            ['no' => '2.1', 'name' => 'Belanja Operasi', 'anggaran' => $anggaranBucket['5.1'], 'realisasi' => $realisasiBucket['5.1']],
            ['no' => '2.2', 'name' => 'Belanja Modal', 'anggaran' => $anggaranBucket['5.2'], 'realisasi' => $realisasiBucket['5.2']],
            ['no' => '3.1', 'name' => 'Penerimaan Pembiayaan', 'anggaran' => $zeros, 'realisasi' => $zeros],
            ['no' => '4.1', 'name' => 'Pengeluaran Pembiayaan', 'anggaran' => $zeros, 'realisasi' => $zeros],
        ];

        $periodLine = match ($scope) {
            SpjPeriodicReportRegistry::SCOPE_QUARTERLY => 'TRIWULAN : '.($roman[(int) $period] ?? (string) $period).' TAHUN : '.$year,
            SpjPeriodicReportRegistry::SCOPE_SEMESTER => 'SEMESTER : '.($roman[(int) $period] ?? (string) $period).' TAHUN : '.$year,
            default => '',
        };

        $regency = trim((string) ($school->regency ?? ''));

        return $this->kertasKerjaCache = [
            'pemerintah' => 'PEMERINTAH '.mb_strtoupper($regency !== '' ? $regency : 'Kabupaten/Kota'),
            'urusan' => '1.01 - PENDIDIKAN',
            'organisasi' => trim((string) ($school->npsn ?? '').' - '.mb_strtoupper((string) ($school->name ?? ''))),
            'tahun' => $year,
            'periodLine' => $periodLine,
            'emberLabel' => $bucketLabels,
            'rincian' => $rincian,
            'tahap' => $tahap,
            'signedPlace' => filled($school->district ?? null) ? 'Kec. '.$school->district : (string) ($school->desa ?? ''),
            'signedDate' => Carbon::create($year, max($months), 1)->endOfMonth()->translatedFormat('d F Y'),
        ];
    }

    /**
     * Kategori belanja Dinas dari kode rekening (diverifikasi terhadap contoh
     * resmi triwulan/semester/tahunan). Kembali [grup, kunci] atau null bila
     * tak terpetakan (tidak dihitung di kategori agar total teraudit).
     *
     * @return array{0:string,1:string}|null
     */
    private function bpkBelanjaCategory(string $rekening): ?array
    {
        $code = strtoupper(trim($rekening, '.'));

        if (str_starts_with($code, '5.1.02.04')) {
            return ['op', 'perjalanan'];
        }
        if ($code === '5.1.02.02.01.0063') {
            return ['op', 'koran'];
        }
        // Konsumsi memakai pembeda yang sama dengan Laporan BHP
        // (itemRecapIsKonsumsi): 0052 Mamin Rapat, 0053 Jamuan Tamu,
        // 0055 Mamin Fasilitas Pelayanan Urusan Pendidikan, 0056
        // Urusan Kesehatan, 0057 Urusan Sosial, 0058 Aktivitas
        // Lapangan. Pasangan 0052 + 0055 juga ketetapan pengguna pada
        // grup Konsumsi Kertas Kerja dan
        // RpdDisbursementService::CONSUMPTION_CODES; keluarga lengkap
        // disamakan atas keputusan pengguna 2026-12-05. 0054 (Penambah
        // Daya Tahan Tubuh) bukan makanan/minuman dan tetap barang.
        if ($this->itemRecapIsKonsumsi($code)) {
            return ['op', 'makan'];
        }
        // Seluruh keluarga 5.1.02.02 adalah Belanja Jasa (aturan AMWAL
        // 2026-12-05), kecuali 0063 (telepon) yang masuk seksi Koran/
        // Listrik/Air/Telepon di atas. Sebelumnya hanya 0013/0031 dan
        // sub 02.04 yang diakui sebagai jasa sehingga kode jasa lain
        // (mis. 0026/0027/0030 di SDN 309 TW III 2026, Rp 7.050.000)
        // jatuh ke tangkapan umum Persediaan.
        if (str_starts_with($code, '5.1.02.02')) {
            return ['op', 'jasa'];
        }
        if (str_starts_with($code, '5.1.02.03')) {
            return ['op', 'pemeliharaan'];
        }
        if (str_starts_with($code, '5.2.02')) {
            return ['modal', 'B'];
        }
        if (str_starts_with($code, '5.2.05') || str_starts_with($code, '5.2.')) {
            return ['modal', 'E'];
        }
        if (str_starts_with($code, '5.1.') || str_starts_with($code, '5.2.')) {
            return ['op', 'persediaan'];
        }

        return null;
    }

    /** @return Collection<int,Transaction> */
    private function cashTransactions(Collection $transactions): Collection
    {
        return $transactions
            ->filter(fn (Transaction $transaction): bool => $transaction->payment_method === 'tunai')
            ->values();
    }

    /** @return Collection<int,Transaction> */
    private function bankTransactions(Collection $transactions): Collection
    {
        return $transactions
            ->filter(fn (Transaction $transaction): bool => in_array($transaction->payment_method, ['transfer_bank', 'siplah'], true))
            ->values();
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function ledgerColumns(): array
    {
        return [
            ['key' => 'no', 'label' => 'No', 'type' => 'integer'],
            ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text'],
            ['key' => 'evidence', 'label' => 'No. Bukti', 'type' => 'text'],
            ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
            ['key' => 'account', 'label' => 'Rekening', 'type' => 'text'],
            ['key' => 'recipient', 'label' => 'Penerima', 'type' => 'text'],
            ['key' => 'gross', 'label' => 'Pengeluaran Bruto', 'type' => 'money'],
            ['key' => 'tax', 'label' => 'Pajak', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Dibayarkan', 'type' => 'money'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function ledgerRows(Collection $transactions): array
    {
        return $transactions->values()->map(fn (Transaction $transaction, int $index): array => [
            'no' => $index + 1,
            'date' => $transaction->sourceDateString('transaction_date', 'd-m-Y') ?? '-',
            'evidence' => $transaction->sourceValue('no_bukti') ?: '-',
            'description' => $transaction->sourceValue('description') ?: '-',
            'account' => trim(($transaction->sourceValue('account_code') ?: '').' '.($transaction->sourceValue('account_name') ?: '')) ?: '-',
            'recipient' => $transaction->sourceValue('recipient_name') ?: '-',
            'gross' => (float) $transaction->sourceValue('gross_amount'),
            'tax' => (float) $transaction->sourceValue('tax_total'),
            'net' => (float) $transaction->sourceValue('net_amount'),
        ])->all();
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function bkuLedgerColumns(): array
    {
        return [
            ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text'],
            ['key' => 'activity', 'label' => 'Kode Kegiatan', 'type' => 'nowrap'],
            ['key' => 'account', 'label' => 'Kode Rekening', 'type' => 'nowrap'],
            ['key' => 'evidence', 'label' => 'No. Bukti', 'type' => 'text'],
            ['key' => 'description', 'label' => 'Uraian', 'type' => 'stacked'],
            ['key' => 'incoming', 'label' => 'Penerimaan', 'type' => 'money'],
            ['key' => 'outgoing', 'label' => 'Pengeluaran', 'type' => 'money'],
            ['key' => 'balance', 'label' => 'Saldo', 'type' => 'money'],
        ];
    }

    /**
     * Buku Kas Umum resmi dari baris mirror kas_umum (bukan agregat
     * transaksi): mencakup penerimaan BOS, belanja, pasangan Terima/Setor
     * pajak, tarik tunai/pergeseran, bunga/pajak bank, dan saldo awal —
     * dengan saldo berjalan seperti dokumen BKU ARKAS.
     *
     * Aturan sisi kas/bank mengikuti REK_BKU terverifikasi data nyata:
     * Tarik Tunai hanya mengurangi bank; Pergeseran Tunai menambah tunai;
     * Kas Keluar mengurangi tunai; Kas Keluar Non Tunai mengurangi bank;
     * Terima/Setor pajak saling meniadakan di sisi tunai.
     *
     * @return list<array<string,mixed>>
     */
    private function bkuLedgerRows(string $scope, ?int $period, bool $cashOnly = false): array
    {
        $months = $this->scopeMonths($scope, $period);
        if ($months === []) {
            return [];
        }

        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);
        $placeholders = implode(',', array_fill(0, count($months), '?'));

        $records = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
            ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
            ->orderByRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI')")
            ->orderBy('id')
            ->get(['source_key', 'payload'])
            ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER))
            ->values();

        // Konteks sumber dana aktif: baris milik dana lain (mis. Afirmasi
        // di tengah BKU Reguler) disaring di sini agar tidak tampil ganda
        // dan tidak menggeser saldo berjalan. Baris tanpa
        // ID_REF_SUMBER_DANA (data lama) tetap lolos seperti aturan BPK.
        $records = $records->filter(
            fn (array $payload): bool => $this->kasMatchesFunds($payload)
        )->values();

        // Baris backfill MIG-* (spj:backfill-mirror-from-local) yang sudah
        // dilengkapi baris PAJAK kanonis sync susulan dibuang di sini agar
        // tidak tampil sebagai baris kembar beruraian kosong; shortfall
        // murni (tanpa padanan kanonis) tetap dihitung sebagai Terima.
        // Cerminan dedup bayangan ArkasMirrorResolver::transactionSource.
        $records = $this->bkuDedupBackfillTax($records);

        $firstMonth = min($months);
        $openingBank = 0.0;
        $openingCash = 0.0;
        foreach ($records as $payload) {
            if ((int) substr((string) ($payload['TANGGAL_TRANSAKSI'] ?? ''), 5, 2) !== $firstMonth) {
                continue;
            }
            // Varian "Sisa" ARKAS (mis. "Saldo Awal Bank Sisa") diperlakukan
            // sama dengan bentuk dasarnya agar tidak hilang dari saldo.
            match ($this->bkuBaseRek((string) ($payload['REK_BKU'] ?? ''))) {
                'Saldo Awal Bank' => $openingBank += (float) ($payload['JUMLAH'] ?? 0),
                'Saldo Awal Tunai' => $openingCash += (float) ($payload['JUMLAH'] ?? 0),
                default => null,
            };
        }

        $bank = $openingBank;
        $cash = $openingCash;
        $rows = [];
        $totalIn = 0.0;
        $totalOut = 0.0;
        $this->bkuLineCount = 0;
        $kegiatanCache = [];
        $chainMaps = $this->bkuActivityChainMaps($records);
        $rkasMap = DB::connection('school')->table('arkas_rkas_items')
            ->pluck('activity_code', 'source_rapbs_id')
            ->mapWithKeys(fn ($code, $key): array => [strtoupper(trim((string) $key)) => (string) $code])
            ->all();
        $operatorMaps = $this->bkuOperatorMaps($records);
        $evidenceByKas = [];
        foreach ($records as $payload) {
            $kasKey = (string) ($payload['ID_KAS_UMUM'] ?? '');
            if ($kasKey !== '' && (string) ($payload['NO_BUKTI'] ?? '') !== '') {
                $evidenceByKas[$kasKey] = (string) $payload['NO_BUKTI'];
            }
        }

        $openingReks = $cashOnly ? ['Saldo Awal Tunai'] : ['Saldo Awal Bank', 'Saldo Awal Tunai'];
        $openingLines = [];
        foreach ($records as $payload) {
            if ((int) substr((string) ($payload['TANGGAL_TRANSAKSI'] ?? ''), 5, 2) === $firstMonth
                && in_array($this->bkuBaseRek((string) ($payload['REK_BKU'] ?? '')), $openingReks, true)) {
                $openingLines[] = $payload;
            }
        }
        foreach ($openingLines as $payload) {
            $amount = (float) ($payload['JUMLAH'] ?? 0);
            $totalIn += $amount;
            $rows[] = [
                'date' => $this->bkuDate($payload),
                'activity' => '-',
                'account' => '-',
                'evidence' => (string) ($payload['NO_BUKTI'] ?? '') ?: '-',
                'description' => $this->bkuDescription($payload, $operatorMaps),
                'incoming' => $amount,
                'outgoing' => 0.0,
                'balance' => $cashOnly ? $cash : $bank + $cash,
            ];
        }

        $kegiatanCache = [];
        $lines = [];
        $lineOrder = 0;
        foreach ($records as $payload) {
            $rek = (string) ($payload['REK_BKU'] ?? '');
            $baseRek = $this->bkuBaseRek($rek);
            if (in_array($baseRek, ['Saldo Awal Bank', 'Saldo Awal Tunai'], true)) {
                continue;
            }
            // Buku Pembantu Kas hanya mencatat sisi tunai.
            if ($cashOnly && ! in_array($baseRek, ['Pergeseran Tunai', 'Kas Keluar', 'Pajak Belanja Terima', 'Pajak Belanja Setor'], true)) {
                continue;
            }

            $amount = (float) ($payload['JUMLAH'] ?? 0);
            $incoming = 0.0;
            $outgoing = 0.0;

            match ($baseRek) {
                'Terima Dana BOS', 'Pajak Belanja Terima', 'Pergeseran Tunai', 'Bunga Bank' => [$incoming, $bank, $cash] = $this->bkuReceive($amount, $baseRek, $bank, $cash),
                'Kas Keluar', 'Kas Keluar Non Tunai', 'Pajak Belanja Setor', 'Tarik Tunai', 'Pajak Bunga' => [$outgoing, $bank, $cash] = $this->bkuSpend($amount, $baseRek, $bank, $cash),
                default => null,
            };

            $totalIn += $incoming;
            $totalOut += $outgoing;
            $parentKey = (string) ($payload['PARENT_ID_KAS_UMUM'] ?? '');
            $this->bkuLineCount++;
            $lines[] = [
                'order' => $lineOrder++,
                'rek' => $rek,
                'backfill' => $this->bkuIsBackfill($payload),
                'date' => $this->bkuDate($payload),
                'activity' => $this->bkuActivityCode($payload, $records, $kegiatanCache, $rkasMap, $chainMaps),
                'account' => (string) ($payload['KODE_REKENING'] ?? '') ?: '-',
                'evidence' => (string) ($payload['NO_BUKTI'] ?? ''),
                'parentEvidence' => $evidenceByKas[$parentKey] ?? '',
                'mirror' => $this->bkuMirrorUraian($payload),
                'mirrorUraian' => $this->bkuSourceUraian($payload),
                'description' => $this->bkuDescription($payload, $operatorMaps),
                'payment' => $this->bkuPaymentLine($payload, $operatorMaps),
                'item' => $this->bkuItemLine($payload, $operatorMaps),
                'incoming' => $incoming,
                'outgoing' => $outgoing,
                'balance' => $cashOnly ? $cash : $bank + $cash,
            ];
        }

        $rows = array_merge($rows, $this->bkuGroupedRows($lines));

        $rows[] = [
            'date' => '',
            'activity' => '',
            'account' => '',
            'evidence' => '',
            'description' => 'Jumlah',
            'incoming' => $totalIn,
            'outgoing' => $totalOut,
            'balance' => $cashOnly ? $cash : $bank + $cash,
        ];

        $this->bkuClosing = $cashOnly
            ? ['bank' => 0.0, 'cash' => $cash, 'total' => $cash]
            : ['bank' => $bank, 'cash' => $cash, 'total' => $bank + $cash];

        return $rows;
    }

    /** @return array{0:float,1:float,2:float} */
    private function bkuReceive(float $amount, string $rek, float $bank, float $cash): array
    {
        // Bunga bank masuk ke sisi bank seperti Terima Dana BOS.
        if ($rek === 'Terima Dana BOS' || $rek === 'Bunga Bank') {
            $bank += $amount;
        } else {
            $cash += $amount;
        }

        return [$amount, $bank, $cash];
    }

    /** @return array{0:float,1:float,2:float} */
    private function bkuSpend(float $amount, string $rek, float $bank, float $cash): array
    {
        // Pajak bunga dipotong dari sisi bank.
        if ($rek === 'Kas Keluar Non Tunai') {
            $bank -= $amount;
        } elseif ($rek === 'Tarik Tunai' || $rek === 'Pajak Bunga') {
            $bank -= $amount;
        } else {
            $cash -= $amount;
        }

        return [$amount, $bank, $cash];
    }

    private function bkuDate(array $payload): string
    {
        $raw = (string) ($payload['TANGGAL_TRANSAKSI'] ?? '');

        try {
            return $raw !== '' ? Carbon::parse($raw)->format('d-m-Y') : '-';
        } catch (\Throwable) {
            return '-';
        }
    }

    /**
     * Peta rantai kegiatan sekali query: periode → rapbs → ref_kode.
     * Menggantikan N query per baris pada laporan BKU.
     *
     * @param  Collection<int,array<string,mixed>>  $records
     * @return array{periode:array<string,string>,rapbs:array<string,string>,ref:array<string,string>}
     */
    private function bkuActivityChainMaps(Collection $records): array
    {
        $periodeIds = [];
        foreach ($records as $payload) {
            $id = (string) ($payload['ID_RAPBS_PERIODE'] ?? '');
            if ($id === '' && filled($payload['PARENT_ID_KAS_UMUM'] ?? null)) {
                $parent = $records->firstWhere('ID_KAS_UMUM', (string) $payload['PARENT_ID_KAS_UMUM']);
                $id = (string) (is_array($parent) ? ($parent['ID_RAPBS_PERIODE'] ?? '') : '');
            }
            if ($id !== '') {
                $periodeIds[$id] = true;
            }
        }

        $periodeMap = [];
        $rapbsIds = [];
        if ($periodeIds !== []) {
            $rows = DB::connection('school')->table('arkas_mirror_rapbs_periode')
                ->whereIn('source_key', array_keys($periodeIds))
                ->get(['source_key', 'payload']);
            foreach ($rows as $row) {
                $rapbsId = (string) (json_decode((string) ($row->payload ?? ''), true)['id_rapbs'] ?? '');
                $periodeMap[(string) $row->source_key] = $rapbsId;
                if ($rapbsId !== '') {
                    $rapbsIds[$rapbsId] = true;
                }
            }
        }

        $rapbsMap = [];
        $refKeys = [];
        if ($rapbsIds !== []) {
            $rows = DB::connection('school')->table('arkas_mirror_rapbs')
                ->whereIn('source_key', array_keys($rapbsIds))
                ->get(['source_key', 'payload']);
            foreach ($rows as $row) {
                $refKey = (string) (json_decode((string) ($row->payload ?? ''), true)['id_ref_kode'] ?? '');
                $rapbsMap[(string) $row->source_key] = $refKey;
                if ($refKey !== '') {
                    $refKeys[$refKey] = true;
                }
            }
        }

        $refMap = [];
        if ($refKeys !== []) {
            // source_key ref_kode berbentuk komposit
            // "id|tahun|sumber_dana|bentuk_pendidikan" sehingga whereIn
            // dengan id mentah tak pernah cocok; cocokkan prefix id.
            // Peta dikunci id_ref_kode mentah sesuai pemakaian di
            // bkuActivityCode().
            $query = DB::table('arkas_mirror_ref_kode');
            $query->where(function ($q) use ($refKeys): void {
                foreach (array_keys($refKeys) as $refId) {
                    $q->orWhere('source_key', 'like', $this->escapeLikePrefix((string) $refId).'|%');
                }
            });
            foreach ($query->get(['source_key', 'payload']) as $row) {
                $payload = json_decode((string) ($row->payload ?? ''), true) ?? [];
                $idRef = (string) (ArkasMirrorResolver::field($payload, ['ID_REF_KODE']) ?? '');
                if ($idRef !== '' && ! isset($refMap[$idRef])) {
                    $refMap[$idRef] = (string) (ArkasMirrorResolver::field($payload, ['ID_KODE']) ?? '');
                }
            }
        }

        return ['periode' => $periodeMap, 'rapbs' => $rapbsMap, 'ref' => $refMap];
    }

    /**
     * Kode kegiatan via rantai kas_umum → rapbs_periode → rapbs → ref_kode,
     * fallback ke snapshot RKAS (rkas_items.activity_code). Baris pajak
     * mengikuti induk belanjanya. Murni lookup array (nol query).
     *
     * @param  array<string,mixed>  $payload
     * @param  Collection<int,array<string,mixed>>  $records
     * @param  array<string,string>  $cache
     * @param  array<string,string>  $rkasMap
     * @param  array{periode:array<string,string>,rapbs:array<string,string>,ref:array<string,string>}  $chainMaps
     */
    private function bkuActivityCode(array $payload, Collection $records, array &$cache, array $rkasMap, array $chainMaps): string
    {
        $periodeId = (string) ($payload['ID_RAPBS_PERIODE'] ?? '');
        if ($periodeId === '' && filled($payload['PARENT_ID_KAS_UMUM'] ?? null)) {
            $parent = $records->firstWhere('ID_KAS_UMUM', (string) $payload['PARENT_ID_KAS_UMUM']);
            $periodeId = (string) (is_array($parent) ? ($parent['ID_RAPBS_PERIODE'] ?? '') : '');
        }
        if ($periodeId === '') {
            return '-';
        }
        if (isset($cache[$periodeId])) {
            return $cache[$periodeId];
        }

        $rapbsId = $chainMaps['periode'][$periodeId] ?? '';
        $code = $rapbsId !== '' ? ($rkasMap[strtoupper(trim($rapbsId))] ?? '') : '';
        if ($code === '' && $rapbsId !== '') {
            $refKey = $chainMaps['rapbs'][$rapbsId] ?? '';
            $code = $refKey !== '' ? ($chainMaps['ref'][$refKey] ?? '') : '';
        }

        return $cache[$periodeId] = $code !== '' ? $code : '-';
    }

    /** @return list<int> */
    private function scopeMonths(string $scope, ?int $period): array
    {
        return $this->registry->periodMonths($scope, $period);
    }

    /** @param array<string,mixed> $summary */
    private function bkuClosing(array $summary): array
    {
        $signedDate = '';
        $weekdayDate = '';
        try {
            if (filled($summary['date_to'] ?? null)) {
                $end = Carbon::parse((string) $summary['date_to']);
                $signedDate = $end->translatedFormat('d F Y');
                $weekdayDate = $end->translatedFormat('l d F Y');
            }
        } catch (\Throwable) {
            $signedDate = '';
            $weekdayDate = '';
        }

        return [
            ...$this->bkuClosing,
            'period_end' => (string) ($summary['date_to'] ?? ''),
            'period_label' => (string) ($summary['period_label'] ?? ''),
            'signed_date' => $signedDate,
            'weekday_date' => $weekdayDate,
        ];
    }

    /** @param array<string,mixed> $summary @return array{bulan:string,tahun:string} */
    private function bkuPeriodLabel(array $summary, int $year): array
    {
        $scope = (string) ($summary['scope'] ?? '');
        $period = (int) ($summary['period'] ?? 0);

        if ($scope === SpjPeriodicReportRegistry::SCOPE_MONTHLY && $period >= 1 && $period <= 12) {
            $bulan = mb_strtoupper(Carbon::create($year, $period, 1)->translatedFormat('F'));

            return ['bulan' => $bulan, 'tahun' => (string) $year];
        }

        return ['bulan' => mb_strtoupper((string) ($summary['period_label'] ?? '')), 'tahun' => (string) $year];
    }

    /**
     * @param  array<string,mixed>  $summary
     * @return array{periode:string,tanggal:string,jumlah_transaksi:int}
     */
    private function bkuMeta(array $summary, string $fundSource, int $year): array
    {
        $scope = (string) ($summary['scope'] ?? '');
        $period = (int) ($summary['period'] ?? 0);

        $periode = match ($scope) {
            SpjPeriodicReportRegistry::SCOPE_MONTHLY => $period >= 1 && $period <= 12
                ? ucwords(mb_strtolower(Carbon::create($year, $period, 1)->translatedFormat('F')))
                : (string) ($summary['period_label'] ?? ''),
            SpjPeriodicReportRegistry::SCOPE_QUARTERLY => $period >= 1 && $period <= 4 ? 'Triwulan '.$period : (string) ($summary['period_label'] ?? ''),
            SpjPeriodicReportRegistry::SCOPE_SEMESTER => $period >= 1 && $period <= 2 ? 'Semester '.$period : (string) ($summary['period_label'] ?? ''),
            default => 'Tahun '.$year,
        };

        $tanggal = '-';
        try {
            $from = filled($summary['date_from'] ?? null) ? Carbon::parse((string) $summary['date_from'])->format('d-m-Y') : '';
            $to = filled($summary['date_to'] ?? null) ? Carbon::parse((string) $summary['date_to'])->format('d-m-Y') : '';
            if ($from !== '' && $to !== '') {
                $tanggal = $from.' s.d. '.$to;
            }
        } catch (\Throwable) {
            $tanggal = '-';
        }

        return [
            'sumber_dana' => $fundSource,
            'tahun' => (string) $year,
            'periode' => $periode,
            'tanggal' => $tanggal,
            'jumlah_transaksi' => $this->bkuLineCount,
        ];
    }

    /** Jumlah baris transaksi BKU (tanpa saldo awal & baris jumlah). */
    private int $bkuLineCount = 0;

    /**
     * Peta isian operator per baris mirror (sekali query): rincian item
     * (deskripsi operator) dan transaksi (uraian pembayaran operator).
     *
     * @param  Collection<int,array<string,mixed>>  $records
     * @return array{items:array<string,array{item:string,payment:string}>,transactions:array<string,string>}
     */
    private function bkuOperatorMaps(Collection $records): array
    {
        $keys = $records->map(fn ($payload): string => (string) ($payload['ID_KAS_UMUM'] ?? ''))->filter()->unique()->values();

        $items = $keys->isEmpty() ? collect() : DB::connection('school')->table('transaction_items')
            ->whereIn('source_item_id', $keys->all())
            ->get(['source_item_id', 'item_description', 'transaction_id']);

        $transactionIds = $items->pluck('transaction_id')->filter()->unique()->values();
        $kasIds = $keys->diff($items->pluck('source_item_id'))->values();

        $transactions = collect();
        if ($transactionIds->isNotEmpty() || $kasIds->isNotEmpty()) {
            $transactions = Transaction::query()
                ->where(fn ($query) => $query
                    ->whereIn('id', $transactionIds->all())
                    ->orWhereIn('id_kas_umum', $kasIds->all()))
                ->get(['id', 'id_kas_umum', 'payment_description'])
                ->keyBy('id');
        }
        $transactionsByKas = [];
        foreach ($transactions as $transaction) {
            if (filled($transaction->id_kas_umum)) {
                $transactionsByKas[(string) $transaction->id_kas_umum] = (string) ($transaction->payment_description ?? '');
            }
        }

        $itemMap = [];
        foreach ($items as $item) {
            $payment = (string) ($transactions->get($item->transaction_id)->payment_description ?? '');
            $itemMap[(string) $item->source_item_id] = [
                'item' => (string) ($item->item_description ?? ''),
                'payment' => $payment,
            ];
        }

        // Baris pajak mengikuti induk belanjanya untuk konteks operator.
        $parents = [];
        foreach ($records as $payload) {
            $parentKey = (string) ($payload['PARENT_ID_KAS_UMUM'] ?? '');
            if ($parentKey !== '' && ! isset($transactionsByKas[$parentKey])) {
                $parents[] = $parentKey;
            }
        }
        if ($parents !== []) {
            $extra = Transaction::query()->whereIn('id_kas_umum', array_values(array_unique($parents)))
                ->get(['id_kas_umum', 'payment_description']);
            foreach ($extra as $transaction) {
                $transactionsByKas[(string) $transaction->id_kas_umum] = (string) ($transaction->payment_description ?? '');
            }
        }

        return ['items' => $itemMap, 'transactions' => $transactionsByKas];
    }

    /**
     * Kelompokkan per nomor bukti tanpa tergantung urutan baris: satu baris
     * induk (payment description tebal + subtotal + saldo) diikuti rincian
     * item (nominal di ujung uraian, tanpa nominal/saldo), lalu baris Terima
     * pajak dan Setor pajak milik bukti tersebut (nomor bukti diisikan dari
     * induk, walau baris pajak tidak bersebelahan dengan belanjanya).
     * Berlaku seragam untuk satu maupun banyak rincian.
     *
     * @param  list<array<string,mixed>>  $lines
     * @return list<array<string,mixed>>
     */
    private function bkuGroupedRows(array $lines): array
    {
        // Baris backfill (shortfall murni) menempel pada grup bukti miliknya
        // sendiri bila tautan induknya tidak ada di mirror.
        $taxGroupOf = fn (array $line): string => $line['parentEvidence'] !== ''
            ? $line['parentEvidence']
            : (($line['backfill'] ?? false) ? (string) ($line['evidence'] ?? '') : '');

        $itemGroups = [];
        $taxGroups = [];
        foreach ($lines as $line) {
            // Varian "Sisa" memakai bentuk dasarnya agar ikut kelompok bukti.
            if (in_array($this->bkuBaseRek((string) ($line['rek'] ?? '')), ['Kas Keluar', 'Kas Keluar Non Tunai'], true) && $line['evidence'] !== '') {
                $itemGroups[$line['evidence']][] = $line;
            } elseif (str_starts_with($line['rek'], 'Pajak Belanja ') && $taxGroupOf($line) !== '') {
                $slot = str_starts_with($line['rek'], 'Pajak Belanja Terima') ? 'terima' : 'setor';
                $taxGroups[$taxGroupOf($line)][$slot][] = $line;
            }
        }

        $rows = [];
        $emitted = [];
        foreach ($lines as $line) {
            $bukti = $line['evidence'];
            $isItem = in_array($this->bkuBaseRek((string) ($line['rek'] ?? '')), ['Kas Keluar', 'Kas Keluar Non Tunai'], true) && $bukti !== '';
            $isTax = str_starts_with($line['rek'], 'Pajak Belanja ');

            if ($isItem) {
                if (! isset($emitted[$bukti])) {
                    $emitted[$bukti] = true;
                    $rows = array_merge($rows, $this->bkuGroupRows(
                        $bukti,
                        $itemGroups[$bukti],
                        $taxGroups[$bukti]['terima'] ?? [],
                        $taxGroups[$bukti]['setor'] ?? []
                    ));
                }

                continue;
            }

            if ($isTax && $taxGroupOf($line) !== '' && isset($itemGroups[$taxGroupOf($line)])) {
                continue;
            }

            $rows[] = $this->bkuSingleRow($line);
        }

        return $rows;
    }

    /**
     * @param  list<array<string,mixed>>  $items
     * @param  list<array<string,mixed>>  $terima
     * @param  list<array<string,mixed>>  $setor
     * @return list<array<string,mixed>>
     */
    private function bkuGroupRows(string $bukti, array $items, array $terima, array $setor): array
    {
        $rows = [];
        $all = array_merge($items, $terima, $setor);
        $first = $all[0];
        $chronologicalLast = $all[0];
        foreach ($all as $member) {
            if ($member['order'] > $chronologicalLast['order']) {
                $chronologicalLast = $member;
            }
        }
        // Induk memakai uraian non-kosong pertama segrup (bukan baris
        // pertama buta): payment operator dulu, lalu uraian sumber
        // (URAIAN/URAIAN_PAJAK), terakhir label REK. Mencegah parent
        // kosong atau generik saat baris pertama grup kebetulan
        // beruraian kosong.
        $parentLabel = '-';
        foreach ($all as $member) {
            if ((string) ($member['payment'] ?? '') !== '') {
                $parentLabel = (string) $member['payment'];

                break;
            }
        }
        if ($parentLabel === '-') {
            foreach ($all as $member) {
                if ((string) ($member['mirrorUraian'] ?? '') !== '') {
                    $parentLabel = (string) $member['mirrorUraian'];

                    break;
                }
            }
        }
        if ($parentLabel === '-') {
            foreach ($all as $member) {
                if ((string) ($member['mirror'] ?? '') !== '') {
                    $parentLabel = (string) $member['mirror'];

                    break;
                }
            }
        }
        $rows[] = [
            'row_class' => 'bku-parent',
            'date' => $first['date'],
            'activity' => $first['activity'],
            'account' => $first['account'],
            'evidence' => $bukti,
            'description' => '<div><strong>'.e($parentLabel).'</strong></div>',
            'incoming' => array_sum(array_column($items, 'incoming')),
            'outgoing' => array_sum(array_column($items, 'outgoing')),
            'balance' => $chronologicalLast['balance'],
        ];

        $child = function (array $line, bool $withAmount) use ($bukti): array {
            $nominal = $line['incoming'] != 0.0 ? $line['incoming'] : $line['outgoing'];
            $label = $line['item'] !== '' ? $line['item'] : ((string) ($line['mirror'] ?? '') !== '' ? (string) $line['mirror'] : (string) ($line['rek'] ?? '-'));
            if ($label === '') {
                $label = '-';
            }

            return [
                'date' => $line['date'],
                'activity' => $line['activity'],
                'account' => $line['account'],
                'evidence' => $bukti,
                'description' => '<div>- '.e($label)
                    .($withAmount && $nominal != 0.0 ? ' <span style="float:right">'.number_format($nominal, 0, ',', '.').'</span>' : '').'</div>',
                'incoming' => $withAmount ? '' : $line['incoming'],
                'outgoing' => $withAmount ? '' : $line['outgoing'],
                'balance' => '',
            ];
        };

        foreach ($items as $line) {
            $rows[] = $child($line, true);
        }
        foreach (array_merge($terima, $setor) as $line) {
            $rows[] = $child($line, false);
        }

        return $rows;
    }

    /** @param array<string,mixed> $line @return array<string,mixed> */
    private function bkuSingleRow(array $line): array
    {
        return [
            'date' => $line['date'],
            'activity' => $line['activity'],
            'account' => $line['account'],
            'evidence' => $line['evidence'] !== '' ? $line['evidence'] : '-',
            'description' => $line['description'],
            'incoming' => $line['incoming'],
            'outgoing' => $line['outgoing'],
            'balance' => $line['balance'],
        ];
    }

    /**
     * Sel uraian bertingkat (HTML aman): baris pertama uraian pembayaran
     * operator (abu-abu), baris kedua deskripsi isian operator; fallback
     * ke uraian mirror (URAIAN, lalu URAIAN_PAJAK, lalu REK_BKU) bila
     * keduanya kosong agar sel tidak pernah kosong.
     *
     * @param  array<string,mixed>  $payload
     * @param  array{items:array<string,array{item:string,payment:string}>,transactions:array<string,string>}  $maps
     */
    private function bkuDescription(array $payload, array $maps): string
    {
        $payment = $this->bkuPaymentLine($payload, $maps);
        $operator = $this->bkuItemLine($payload, $maps);
        $mirror = $this->bkuMirrorUraian($payload);

        $html = '';
        if ($payment !== '') {
            $html .= '<div class="bku-sub">'.e($payment).'</div>';
        }
        $html .= '<div>'.e($operator !== '' ? $operator : ($mirror !== '' ? $mirror : '-')).'</div>';

        return $html;
    }

    /**
     * Bentuk dasar REK_BKU tanpa sufiks " Sisa" ARKAS (mis.
     * "Kas Keluar Sisa" → "Kas Keluar") agar varian sisa diperlakukan
     * sama dengan bentuk dasarnya pada pengelompokan dan hitung saldo.
     */
    private function bkuBaseRek(string $rek): string
    {
        $normalized = trim($rek);

        if (str_ends_with($normalized, ' Sisa')) {
            return trim(substr($normalized, 0, -5));
        }

        return $normalized;
    }

    /**
     * Escape wildcard LIKE untuk pencocokan prefix source_key komposit
     * ("id|tahun|sumber_dana|bentuk_pendidikan").
     */
    private function escapeLikePrefix(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Uraian sumber baris mirror: URAIAN dulu, lalu URAIAN_PAJAK (baris
     * pajak ARKAS menyimpan keterangannya di sana), lalu REK_BKU.
     *
     * @param  array<string,mixed>  $payload
     */
    private function bkuMirrorUraian(array $payload): string
    {
        $uraian = $this->bkuSourceUraian($payload);
        if ($uraian !== '') {
            return $uraian;
        }

        return trim((string) ($payload['REK_BKU'] ?? ''));
    }

    /**
     * Uraian sumber murni (tanpa fallback REK): URAIAN lalu URAIAN_PAJAK.
     *
     * @param  array<string,mixed>  $payload
     */
    private function bkuSourceUraian(array $payload): string
    {
        foreach (['URAIAN', 'URAIAN_PAJAK'] as $key) {
            $value = trim((string) ($payload[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * Baris backfill lokal dikenali dari prefix ID kanonisnya (sama dengan
     * ArkasMirrorResolver::isBackfillRow).
     *
     * @param  array<string,mixed>  $payload
     */
    private function bkuIsBackfill(array $payload): bool
    {
        return str_starts_with(strtoupper(trim((string) ($payload['ID_KAS_UMUM'] ?? ''))), 'MIG-');
    }

    /**
     * Keranjang jenis pajak satu baris (sama dengan klasifikasi
     * ArkasMirrorResolver::taxBucket).
     *
     * @param  array<string,mixed>  $payload
     */
    private function bkuTaxBucket(array $payload): string
    {
        if ((int) ($payload['IS_PPN'] ?? 0) === 1) {
            return 'ppn';
        }
        if ((int) ($payload['IS_PPH21'] ?? 0) === 1) {
            return 'pph21';
        }
        if ((int) ($payload['IS_PPH22'] ?? 0) === 1) {
            return 'pph22';
        }
        if ((int) ($payload['IS_PPH23'] ?? 0) === 1) {
            return 'pph23';
        }
        if ((int) ($payload['IS_PPH4'] ?? 0) === 1) {
            return 'pph4';
        }
        if ((int) ($payload['IS_SSPD'] ?? 0) === 1) {
            return 'sspd';
        }

        return '__unknown';
    }

    private function bkuTaxBucketLabel(string $bucket): string
    {
        return match ($bucket) {
            'ppn' => 'PPN',
            'pph21' => 'PPh 21',
            'pph22' => 'PPh 22',
            'pph23' => 'PPh 23',
            'pph4' => 'PPh 4(2)',
            'sspd' => 'SSPD',
            default => 'Pajak',
        };
    }

    /**
     * Buang baris PAJAK backfill MIG-* yang sudah dilengkapi baris PAJAK
     * kanonis (kunci: bukti + keranjang + nominal sama persis) agar tidak
     * tampil ganda/blank; shortfall murni ditulis ulang sebagai Terima
     * agar tetap terhitung seperti agregat resolver.
     *
     * @param  Collection<int,array<string,mixed>>  $records
     * @return Collection<int,array<string,mixed>>
     */
    private function bkuDedupBackfillTax(Collection $records): Collection
    {
        $evidenceByKas = [];
        foreach ($records as $payload) {
            $kasKey = (string) ($payload['ID_KAS_UMUM'] ?? '');
            if ($kasKey !== '' && (string) ($payload['NO_BUKTI'] ?? '') !== '') {
                $evidenceByKas[$kasKey] = (string) $payload['NO_BUKTI'];
            }
        }

        $amountKey = fn (array $payload): string => number_format((float) ($payload['JUMLAH'] ?? 0), 2, '.', '');

        $canonicalKeys = [];
        foreach ($records as $payload) {
            if ($this->bkuIsBackfill($payload)) {
                continue;
            }
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'PAJAK') {
                continue;
            }
            $baseRek = $this->bkuBaseRek((string) ($payload['REK_BKU'] ?? ''));
            if (! str_starts_with($baseRek, 'Pajak Belanja ')) {
                continue;
            }
            $slot = str_starts_with($baseRek, 'Pajak Belanja Terima') ? 'terima' : 'setor';
            $parentKey = (string) ($payload['PARENT_ID_KAS_UMUM'] ?? '');
            $group = $evidenceByKas[$parentKey] ?? (string) ($payload['NO_BUKTI'] ?? '');
            if ($group === '') {
                continue;
            }
            $canonicalKeys[$group.'|'.$slot.'|'.$this->bkuTaxBucket($payload).'|'.$amountKey($payload)] = true;
        }

        return $records->filter(function (array $payload) use ($canonicalKeys, $amountKey): bool {
            if (! $this->bkuIsBackfill($payload)) {
                return true;
            }
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'PAJAK') {
                return true;
            }
            $group = (string) ($payload['NO_BUKTI'] ?? '');
            if ($group === '') {
                return true;
            }
            $bucket = $this->bkuTaxBucket($payload);

            return ! isset($canonicalKeys[$group.'|terima|'.$bucket.'|'.$amountKey($payload)]);
        })->values()->map(function (array $payload): array {
            // Shortfall murni: baris MIG-T-* hanya membawa ID + JUMLAH +
            // flag; lengkapi tampilan Terima agar terhitung dan terbaca.
            // Label "(data lokal)" menandai angka yang hanya ada di
            // database lokal (tanpa padanan baris PAJAK ARKAS).
            if ($this->bkuIsBackfill($payload)
                && strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) === 'PAJAK'
                && trim((string) ($payload['REK_BKU'] ?? '')) === '') {
                $payload['REK_BKU'] = 'Pajak Belanja Terima';
                if (trim((string) ($payload['URAIAN'] ?? '')) === '' && trim((string) ($payload['URAIAN_PAJAK'] ?? '')) === '') {
                    $payload['URAIAN'] = 'Terima '.$this->bkuTaxBucketLabel($this->bkuTaxBucket($payload)).' (data lokal)';
                }
            }

            return $payload;
        });
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array{items:array<string,array{item:string,payment:string}>,transactions:array<string,string>}  $maps
     */
    private function bkuPaymentLine(array $payload, array $maps): string
    {
        $key = (string) ($payload['ID_KAS_UMUM'] ?? '');
        $payment = ($maps['items'][$key] ?? null)['payment'] ?? null;
        if ($payment === null || $payment === '') {
            $lookupKey = (string) ($payload['PARENT_ID_KAS_UMUM'] ?? '') !== ''
                ? (string) $payload['PARENT_ID_KAS_UMUM']
                : $key;
            $payment = $maps['transactions'][$lookupKey] ?? '';
        }

        return (string) $payment;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array{items:array<string,array{item:string,payment:string}>,transactions:array<string,string>}  $maps
     */
    private function bkuItemLine(array $payload, array $maps): string
    {
        $key = (string) ($payload['ID_KAS_UMUM'] ?? '');

        return (string) (($maps['items'][$key] ?? null)['item'] ?? '');
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function taxColumns(): array
    {
        return [
            ['key' => 'no', 'label' => 'No', 'type' => 'integer'],
            ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text'],
            ['key' => 'evidence', 'label' => 'No. Bukti', 'type' => 'text'],
            ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
            ['key' => 'siplah', 'label' => 'Siplah', 'type' => 'text'],
            ['key' => 'ppn', 'label' => 'PPN', 'type' => 'money'],
            ['key' => 'pph21', 'label' => 'PPh 21', 'type' => 'money'],
            ['key' => 'pph22', 'label' => 'PPh 22', 'type' => 'money'],
            ['key' => 'pph23', 'label' => 'PPh 23', 'type' => 'money'],
            ['key' => 'pph4', 'label' => 'PPh 4(2)', 'type' => 'money'],
            ['key' => 'sspd', 'label' => 'SSPD', 'type' => 'money'],
            ['key' => 'tax', 'label' => 'Total Pajak', 'type' => 'money'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function taxRows(Collection $transactions): array
    {
        return $transactions
            ->filter(fn (Transaction $transaction): bool => (float) $transaction->sourceValue('tax_total') > 0)
            ->values()
            ->map(fn (Transaction $transaction, int $index): array => [
                'no' => $index + 1,
                'date' => $transaction->sourceDateString('transaction_date', 'd-m-Y') ?? '-',
                'evidence' => $transaction->sourceValue('no_bukti') ?: '-',
                'description' => ($transaction->payment_description ?: null) ?? $transaction->sourceValue('description') ?: '-',
                'siplah' => $transaction->sourceValue('is_siplah') ? 'Ya' : 'Tidak',
                'ppn' => (float) $transaction->sourceValue('ppn'),
                'pph21' => (float) $transaction->sourceValue('pph21'),
                'pph22' => (float) $transaction->sourceValue('pph22'),
                'pph23' => (float) $transaction->sourceValue('pph23'),
                'pph4' => (float) $transaction->sourceValue('pph4'),
                'sspd' => (float) $transaction->sourceValue('sspd'),
                'tax' => (float) $transaction->sourceValue('tax_total'),
            ])->all();
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function activityColumns(): array
    {
        return [
            ['key' => 'no', 'label' => 'No', 'type' => 'integer'],
            ['key' => 'code', 'label' => 'Kode Kegiatan', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Kegiatan', 'type' => 'text'],
            ['key' => 'count', 'label' => 'Transaksi', 'type' => 'integer'],
            ['key' => 'gross', 'label' => 'Bruto', 'type' => 'money'],
            ['key' => 'tax', 'label' => 'Pajak', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Realisasi Netto', 'type' => 'money'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function activityRows(Collection $transactions): array
    {
        return $transactions
            ->groupBy(fn (Transaction $transaction): string => ($transaction->sourceValue('activity_code') ?: '-').'|'.($transaction->sourceValue('activity_name') ?: '-'))
            ->values()
            ->map(function (Collection $group, int $index): array {
                /** @var Transaction $first */
                $first = $group->first();

                return [
                    'no' => $index + 1,
                    'code' => $first->sourceValue('activity_code') ?: '-',
                    'name' => $first->sourceValue('activity_name') ?: '-',
                    'count' => $group->count(),
                    'gross' => (float) $group->sum(fn (Transaction $transaction): float => (float) $transaction->sourceValue('gross_amount')),
                    'tax' => (float) $group->sum(fn (Transaction $transaction): float => (float) $transaction->sourceValue('tax_total')),
                    'net' => (float) $group->sum(fn (Transaction $transaction): float => (float) $transaction->sourceValue('net_amount')),
                ];
            })
            ->sortBy('code')
            ->values()
            ->all();
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function accountColumns(): array
    {
        return [
            ['key' => 'no', 'label' => 'No', 'type' => 'integer'],
            ['key' => 'code', 'label' => 'Kode Rekening', 'type' => 'text'],
            ['key' => 'name', 'label' => 'Nama Rekening', 'type' => 'text'],
            ['key' => 'count', 'label' => 'Transaksi', 'type' => 'integer'],
            ['key' => 'gross', 'label' => 'Bruto', 'type' => 'money'],
            ['key' => 'tax', 'label' => 'Pajak', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Realisasi Netto', 'type' => 'money'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function accountRows(Collection $transactions): array
    {
        return $transactions
            ->groupBy(fn (Transaction $transaction): string => ($transaction->sourceValue('account_code') ?: '-').'|'.($transaction->sourceValue('account_name') ?: '-'))
            ->values()
            ->map(function (Collection $group, int $index): array {
                /** @var Transaction $first */
                $first = $group->first();

                return [
                    'no' => $index + 1,
                    'code' => $first->sourceValue('account_code') ?: '-',
                    'name' => $first->sourceValue('account_name') ?: '-',
                    'count' => $group->count(),
                    'gross' => (float) $group->sum(fn (Transaction $transaction): float => (float) $transaction->sourceValue('gross_amount')),
                    'tax' => (float) $group->sum(fn (Transaction $transaction): float => (float) $transaction->sourceValue('tax_total')),
                    'net' => (float) $group->sum(fn (Transaction $transaction): float => (float) $transaction->sourceValue('net_amount')),
                ];
            })
            ->sortBy('code')
            ->values()
            ->all();
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function rekapBospColumns(): array
    {
        // Grid 7x12 + footer dirender cabang khusus (bukan report-table generik).
        return [];
    }

    /** @return list<array<string,mixed>> */
    private function rekapBospRows(string $scope, ?int $period): array
    {
        return [];
    }

    /**
     * Grid + saldo REKAPITULASI REALISASI PENGGUNAAN DANA BOSP model ARKAS.
     *
     * Sel = jumlah BELANJA per (SNP, sub program) dari kode kegiatan baris
     * mirror. Penerimaan = Terima Dana BOS distinct (bukti+tanggal+nominal),
     * karena ARKAS menduplikasi baris terima per revisi anggaran.
     *
     * @return array{grid:array<int,array<int,float>>,rowTotals:array<int,float>,colTotals:array<int,float>,grand:float,unmapped:float,prev:float,received:float,used:float,closing:float}
     */
    private function rekapBospData(string $scope, ?int $period): array
    {
        $months = $this->scopeMonths($scope, $period);
        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);

        $grid = [];
        for ($row = 1; $row <= 7; $row++) {
            for ($col = 1; $col <= 12; $col++) {
                $grid[$row][$col] = 0.0;
            }
        }

        $activityMap = $this->rekapActivityMap();
        $receivedKeys = [];
        $received = 0.0;
        $used = 0.0;
        $unmapped = 0.0;

        if ($months !== []) {
            $placeholders = implode(',', array_fill(0, count($months), '?'));
            $records = DB::connection('school')->table('arkas_mirror_kas_umum')
                ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
                ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
                ->orderByRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI')")
                ->orderBy('id')
                ->get(['payload'])
                ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER))
                ->values();

            $records = $records->filter(
                fn (array $payload): bool => $this->kasMatchesFunds($payload)
            )->values();

            foreach ($records as $payload) {
                $amount = (float) ($payload['JUMLAH'] ?? 0);
                if (($payload['REK_BKU'] ?? '') === 'Terima Dana BOS') {
                    $key = (string) ($payload['NO_BUKTI'] ?? '').'|'.(string) ($payload['TANGGAL_TRANSAKSI'] ?? '').'|'.$amount;
                    if (! isset($receivedKeys[$key])) {
                        $receivedKeys[$key] = true;
                        $received += $amount;
                    }

                    continue;
                }
                if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'BELANJA') {
                    continue;
                }
                $used += $amount;
                $cell = BospRekapStandardMapper::cellForActivity($activityMap[(string) ($payload['ID_RAPBS'] ?? '')] ?? null);
                if ($cell === null) {
                    $unmapped += $amount;

                    continue;
                }
                $grid[$cell['row']][$cell['col']] += $amount;
            }
        }

        $prev = $this->rekapPreviousBalance($year, $months);

        $rowTotals = [];
        $colTotals = [];
        for ($col = 1; $col <= 12; $col++) {
            $colTotals[$col] = 0.0;
        }
        foreach ($grid as $row => $cols) {
            $rowTotals[$row] = array_sum($cols);
            foreach ($cols as $col => $value) {
                $colTotals[$col] += $value;
            }
        }

        return [
            'grid' => $grid,
            'rowTotals' => $rowTotals,
            'colTotals' => $colTotals,
            'grand' => array_sum($rowTotals),
            'unmapped' => $unmapped,
            'prev' => $prev,
            'received' => $received,
            'used' => $used,
            'closing' => $prev + $received - $used,
        ];
    }

    /**
     * ID_RAPBS -> kode kegiatan. Urutan: field langsung payload, tabel
     * legacy arkas_rkas_items, lalu ref_kode pusat.
     *
     * @return array<string,string>
     */
    private function rekapActivityMap(): array
    {
        $map = [];
        foreach (DB::connection('school')->table('arkas_mirror_rapbs')->get(['source_key', 'payload']) as $record) {
            $payload = array_change_key_case(json_decode((string) $record->payload, true) ?? [], CASE_UPPER);
            $code = trim((string) ($payload['KODE_KEGIATAN'] ?? ''), '.');
            if ($code !== '') {
                $map[(string) $record->source_key] = $code;
            }
        }

        if (Schema::connection('school')->hasTable('arkas_rkas_items')) {
            foreach (DB::connection('school')->table('arkas_rkas_items')->whereNotNull('activity_code')->get(['source_rapbs_id', 'activity_code']) as $row) {
                $code = trim((string) $row->activity_code, '.');
                if (! isset($map[(string) $row->source_rapbs_id]) && $code !== '') {
                    $map[(string) $row->source_rapbs_id] = $code;
                }
            }
        }

        $missingRef = [];
        foreach (DB::connection('school')->table('arkas_mirror_rapbs')->get(['source_key', 'payload']) as $record) {
            if (isset($map[(string) $record->source_key])) {
                continue;
            }
            $payload = array_change_key_case(json_decode((string) $record->payload, true) ?? [], CASE_UPPER);
            $refId = (string) ($payload['ID_REF_KODE'] ?? '');
            if ($refId !== '') {
                $missingRef[$refId][] = (string) $record->source_key;
            }
        }
        if ($missingRef !== [] && Schema::hasTable('arkas_mirror_ref_kode')) {
            // source_key ref_kode berbentuk komposit
            // "id|tahun|sumber_dana|bentuk_pendidikan" sehingga whereIn
            // dengan id mentah tak pernah cocok; cocokkan prefix id lalu
            // petakan kembali via ID_REF_KODE pada payload.
            $refQuery = DB::table('arkas_mirror_ref_kode');
            $refQuery->where(function ($q) use ($missingRef): void {
                foreach (array_keys($missingRef) as $refId) {
                    $q->orWhere('source_key', 'like', $this->escapeLikePrefix((string) $refId).'|%');
                }
            });
            foreach ($refQuery->orderBy('source_key')->get(['source_key', 'payload']) as $row) {
                $payload = json_decode((string) $row->payload, true) ?? [];
                $idRef = (string) (ArkasMirrorResolver::field($payload, ['ID_REF_KODE']) ?? '');
                if ($idRef === '' || ! isset($missingRef[$idRef])) {
                    continue;
                }
                $code = trim((string) (ArkasMirrorResolver::field($payload, ['ID_KODE']) ?? ''), '.');
                if ($code === '') {
                    continue;
                }
                foreach ($missingRef[$idRef] as $rapbsId) {
                    if (! isset($map[$rapbsId])) {
                        $map[$rapbsId] = $code;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * Saldo periode sebelumnya: penerimaan - penggunaan sejak awal tahun
     * anggaran sampai sebelum bulan pertama periode (penerimaan distinct
     * seperti periode berjalan).
     */
    private function rekapPreviousBalance(int $year, array $months): float
    {
        if ($months === []) {
            return 0.0;
        }
        $firstMonth = min($months);
        if ($firstMonth <= 1) {
            return 0.0;
        }

        $placeholders = implode(',', array_fill(0, $firstMonth - 1, '?'));
        $received = 0.0;
        $used = 0.0;
        $receivedKeys = [];
        $records = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
            ->whereRaw(
                "CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})",
                range(1, $firstMonth - 1)
            )
            ->get(['payload'])
            ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER))
            ->values();

        $records = $records->filter(
            fn (array $payload): bool => $this->kasMatchesFunds($payload)
        )->values();

        foreach ($records as $payload) {
            $amount = (float) ($payload['JUMLAH'] ?? 0);
            if (($payload['REK_BKU'] ?? '') === 'Terima Dana BOS') {
                $key = (string) ($payload['NO_BUKTI'] ?? '').'|'.(string) ($payload['TANGGAL_TRANSAKSI'] ?? '').'|'.$amount;
                if (! isset($receivedKeys[$key])) {
                    $receivedKeys[$key] = true;
                    $received += $amount;
                }

                continue;
            }
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) === 'BELANJA') {
                $used += $amount;
            }
        }

        return $received - $used;
    }

    /**
     * Judul resmi: PERIODE TANGGAL + label tahap/bulan/triwulan/semester/tahun.
     *
     * @param  array<string,mixed>  $summary
     * @return array{range:string,phase:string}
     */
    private function rekapBospTitle(array $summary, int $year): array
    {
        $range = '-';
        try {
            $from = filled($summary['date_from'] ?? null) ? Carbon::parse((string) $summary['date_from']) : null;
            $to = filled($summary['date_to'] ?? null) ? Carbon::parse((string) $summary['date_to']) : null;
            if ($from && $to) {
                $range = $from->translatedFormat('d F Y').' s/d '.$to->translatedFormat('d F Y');
            }
        } catch (\Throwable) {
            $range = '-';
        }

        $scope = (string) ($summary['scope'] ?? '');
        $period = (int) ($summary['period'] ?? 0);
        $phase = match ($scope) {
            SpjPeriodicReportRegistry::SCOPE_MONTHLY => $period >= 1 && $period <= 12
                ? mb_strtoupper(Carbon::create($year, $period, 1)->translatedFormat('F')).' TAHUN '.$year : 'TAHUN '.$year,
            SpjPeriodicReportRegistry::SCOPE_QUARTERLY => $period >= 1 && $period <= 4
                ? 'TRIWULAN '.$period.' TAHUN '.$year : 'TAHUN '.$year,
            SpjPeriodicReportRegistry::SCOPE_SEMESTER => $period >= 1 && $period <= 2
                ? 'TAHAP '.$period.' TAHUN '.$year : 'TAHUN '.$year,
            default => 'TAHUN '.$year,
        };

        return ['range' => $range, 'phase' => $phase];
    }

    /**
     * Grid REKAPITULASI A-1: 8 program resmi x jenis belanja.
     *
     * Aturan terverifikasi terhadap keluaran resmi TW IV 2024 (seluruh
     * angka cocok per baris): baris = segmen pertama kode kegiatan
     * (01–08); kolom Pegawai = sub-program 12 honorarium.
     *
     * Belanja Modal dipisah dari kode rekening (2026-10-20): 5.2.02.*
     * masuk Peralatan dan Mesin, 5.2 lainnya (mis. 5.2.05 buku/aset
     * tetap lainnya) masuk Aset Tetap Lainnya BOS. Seluruh baris modal
     * juga menambah kolom Jumlah. Bila kode rekening kosong, dipakai
     * fallback lama: kegiatan 05.02.* atau uraian mengandung "buku"
     * dianggap Aset Tetap Lainnya.
     *
     * @return array{rows:array<int,array{no:int,program:string,pegawai:float,barang_jasa:float,modal_mesin:float,modal_aset:float,modal_jumlah:float,total:float}>,totals:array{pegawai:float,barang_jasa:float,modal_mesin:float,modal_aset:float,modal_jumlah:float,grand:float},unmapped:float,unmappedCount:int}
     */
    private function bosA1Data(Collection $transactions): array
    {
        $rows = [];
        foreach (BospRekapStandardMapper::a1Programs() as $index => $program) {
            $rows[$index] = [
                'no' => $index,
                'program' => $program,
                'pegawai' => 0.0,
                'barang_jasa' => 0.0,
                'modal_mesin' => 0.0,
                'modal_aset' => 0.0,
                'modal_jumlah' => 0.0,
                'total' => 0.0,
            ];
        }

        $unmapped = 0.0;
        $unmappedCount = 0;
        foreach ($transactions as $transaction) {
            $code = $transaction->sourceValue('activity_code');
            $row = BospRekapStandardMapper::a1RowForActivity($code);
            $gross = (float) $transaction->sourceValue('gross_amount');
            if ($row === null) {
                $unmapped += $gross;
                $unmappedCount++;

                continue;
            }
            $accountCode = trim((string) $transaction->sourceValue('account_code'));
            $modalColumn = $this->a1ModalColumn($accountCode);
            if (BospRekapStandardMapper::a1IsHonor($code)) {
                $rows[$row]['pegawai'] += $gross;
            } elseif ($modalColumn === 'modal_mesin') {
                $rows[$row]['modal_mesin'] += $gross;
                $rows[$row]['modal_jumlah'] += $gross;
            } elseif ($modalColumn === 'modal_aset'
                || ($accountCode === '' && $this->a1IsAsetTetapLainnya($code, (string) $transaction->sourceValue('item_description')))) {
                $rows[$row]['modal_aset'] += $gross;
                $rows[$row]['modal_jumlah'] += $gross;
            } else {
                $rows[$row]['barang_jasa'] += $gross;
            }
            $rows[$row]['total'] += $gross;
        }

        $totals = ['pegawai' => 0.0, 'barang_jasa' => 0.0, 'modal_mesin' => 0.0, 'modal_aset' => 0.0, 'modal_jumlah' => 0.0, 'grand' => 0.0];
        foreach ($rows as $row) {
            $totals['pegawai'] += $row['pegawai'];
            $totals['barang_jasa'] += $row['barang_jasa'];
            $totals['modal_mesin'] += $row['modal_mesin'];
            $totals['modal_aset'] += $row['modal_aset'];
            $totals['modal_jumlah'] += $row['modal_jumlah'];
            $totals['grand'] += $row['total'];
        }

        return ['rows' => $rows, 'totals' => $totals, 'unmapped' => $unmapped, 'unmappedCount' => $unmappedCount];
    }

    /**
     * Grid Format BOS K-2: rencana anggaran per 8 program resmi x triwulan.
     *
     * Data diambil dari RkasReportService::build('tahunan') — baris level
     * 'program' membawa rincian triwulan 'tw' (1..4) dari periode mirror
     * ARKAS. Baris program dipetakan ke 1..8 via
     * BospRekapStandardMapper::a1RowForActivity() dari segmen pertama kode
     * kegiatan.
     *
     * Keterbatasan: bila mirror belum punya rincian periode (seluruh 'tw'
     * nol) padahal total tahunan ada, total tersebut ditampilkan di kolom
     * triwulan berjalan dan nol di triwulan lain.
     *
     * Kolom kumulatif: laporan triwulan N hanya memuat anggaran sampai
     * triwulan N (TW 1..N); kolom triwulan setelahnya bernilai 0, dan
     * "Jumlah" adalah penjumlahan kolom yang tampil (kumulatif), bukan
     * pagu tahunan penuh. Semua baris program 1.1–1.8 tetap ditampilkan.
     *
     * Versi semester memakai dua kolom (Semester I dan Semester II): periode
     * terpilih mengisi kolom semesternya sendiri dan semester setelahnya nol
     * (Semester I = TW I + TW II; Semester II = TW III + TW IV). Karena
     * kumulatif, laporan Semester II memuat Semester I + Semester II.
     *
     * @return array{programs:array<int,array{no:string,label:string,jumlah:float,tw:array<int,float>,semester:array<int,float>}>,totals:array{jumlah:float,tw:array<int,float>,semester:array<int,float>},scope:string,columns:string,group_label:string,period_row_label:string,period_label:string,period_range:string,quarter:int,quarter_label:string,month_range:string,has_data:bool}
     */
    private function k2Data(string $scope, ?int $period): array
    {
        $isSemester = $scope === SpjPeriodicReportRegistry::SCOPE_SEMESTER && $period >= 1 && $period <= 2;
        $isQuarterly = $scope === SpjPeriodicReportRegistry::SCOPE_QUARTERLY && $period >= 1 && $period <= 4;
        $isMonthly = $scope === SpjPeriodicReportRegistry::SCOPE_MONTHLY && $period >= 1 && $period <= 12;

        $programs = [];
        foreach (BospRekapStandardMapper::a1Programs() as $index => $label) {
            $programs[$index] = [
                'no' => '1.'.$index,
                'label' => $label,
                'jumlah' => 0.0,
                'tw' => [1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 0.0],
                'semester' => [1 => 0.0, 2 => 0.0],
            ];
        }

        // Triwulan terakhir yang sudah masuk periode terpilih: triwulan N
        // untuk scope triwulan, TW II/TW IV untuk semester I/II, dan
        // triwulan yang memuat bulan terpilih untuk scope bulanan (kolom TW
        // setelahnya nol, sama seperti scope triwulan).
        $quarter = $isSemester ? $period * 2 : ($isQuarterly ? $period : ($isMonthly ? intdiv($period - 1, 3) + 1 : 1));
        $hasData = false;

        $fundSourceId = $this->context->fundSourceId();
        if ($fundSourceId !== null && $fundSourceId > 0) {
            $rkas = $this->rkas->build('tahunan', [
                'school_id' => $this->context->schoolId(),
                'fiscal_year_id' => $this->context->fiscalYearId(),
                'fund_source_id' => $fundSourceId,
                'revision' => '',
            ]);
            if (is_array($rkas)) {
                foreach ($rkas['lines'] ?? [] as $line) {
                    if (($line['level'] ?? '') !== 'program') {
                        continue;
                    }
                    $row = BospRekapStandardMapper::a1RowForActivity((string) ($line['activity_code'] ?? ''));
                    if ($row === null) {
                        continue;
                    }
                    $hasData = true;
                    $tw = [1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 0.0];
                    foreach ([1, 2, 3, 4] as $q) {
                        $tw[$q] = (float) ($line['tw'][$q] ?? 0);
                    }
                    $jumlah = (float) ($line['jumlah'] ?? 0);
                    if (array_sum($tw) <= 0 && $jumlah > 0) {
                        $tw[$quarter] = $jumlah;
                    }
                    // Triwulan setelah periode terpilih belum dilaporkan:
                    // kolomnya tetap ada namun bernilai 0.
                    foreach ([1, 2, 3, 4] as $q) {
                        if ($q > $quarter) {
                            $tw[$q] = 0.0;
                        }
                    }
                    $semester = [1 => $tw[1] + $tw[2], 2 => $tw[3] + $tw[4]];
                    $programs[$row]['jumlah'] += $isSemester ? array_sum($semester) : array_sum($tw);
                    foreach ([1, 2, 3, 4] as $q) {
                        $programs[$row]['tw'][$q] += $tw[$q];
                    }
                    foreach ([1, 2] as $s) {
                        $programs[$row]['semester'][$s] += $semester[$s];
                    }
                }
            }
        }

        $totals = ['jumlah' => 0.0, 'tw' => [1 => 0.0, 2 => 0.0, 3 => 0.0, 4 => 0.0], 'semester' => [1 => 0.0, 2 => 0.0]];
        foreach ($programs as $program) {
            $totals['jumlah'] += $program['jumlah'];
            foreach ([1, 2, 3, 4] as $q) {
                $totals['tw'][$q] += $program['tw'][$q];
            }
            foreach ([1, 2] as $s) {
                $totals['semester'][$s] += $program['semester'][$s];
            }
        }

        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);
        $periodLabel = $isSemester
            ? $this->k2SemesterLabel($period)
            : ($isMonthly ? $this->registry->monthName($period) : $this->k2QuarterLabel($quarter));
        $periodRange = $isSemester
            ? $this->k2MonthRangeFromMonths((($period - 1) * 6) + 1, $period * 6, $year)
            : ($isMonthly ? $this->k2MonthRangeFromMonths($period, $period, $year) : $this->k2MonthRange($quarter, $year));

        return [
            'programs' => $programs,
            'totals' => $totals,
            'scope' => $scope,
            'columns' => $isSemester ? 'semester' : 'quarter',
            'group_label' => $isSemester ? 'Semester' : 'Triwulan',
            'period_row_label' => $isSemester ? 'Semester / Bulan' : 'Triwulan / Bulan',
            'period_label' => $periodLabel,
            'period_range' => $periodRange,
            'quarter' => $quarter,
            'quarter_label' => $periodLabel,
            'month_range' => $periodRange,
            'has_data' => $hasData,
        ];
    }

    /**
     * Data RINCIAN PENGGUNAAN DANA BOS (RPD BOS) resmi.
     *
     * Hierarki baris: "I PROGRAM SEKOLAH" -> 8 program (01.-08.) -> sub
     * (03.03.) -> kegiatan (03.03.14.) -> item rincian dengan Vol/Satuan/
     * Tarif Harga. Kolom "Jumlah" memakai alokasi periode terpilih dari
     * revisi disahkan terakhir; kolom bulan memakai realisasi BELANJA kas
     * umum per ID_RAPBS pada bulan triwulan berjalan.
     *
     * Jumlah/Vol/Satuan/Tarif mengikuti alokasi periode terpilih: pecahan
     * arkas_mirror_rapbs_periode pada snapshot (`periods`) yang bulannya
     * atau triwulannya cocok; jumlah dan volume dijumlahkan. Baris yang
     * punya pecahan periode terkoordinat tetapi tidak ada di periode
     * terpilih berjumlah nol dan tidak ditampilkan. Payload tahunan
     * arkas_mirror_rapbs (JUMLAH, VOLUME_TOTAL/VOLUME, SATUAN/UNIT,
     * HARGA_SATUAN) hanya
     * dipakai bila baris sama sekali tidak punya pecahan periode
     * terkoordinat. Tautan realisasi: kas_umum ID_RAPBS_PERIODE ->
     * rapbs_periode -> ID_RAPBS, fallback ID_RAPBS langsung dari baris
     * kas.
     *
     * @return array{rows:array<int,array{level:string,no:int,code:string,label:string,volume:float,unit:string,unit_price:float,jumlah:float,months:array<int,float>}>,totals:array{jumlah:float,months:array<int,float>},quarter:int,quarter_label:string,month_names:array<int,string>,month_range:string,has_data:bool}
     */
    private function rpdData(string $scope, ?int $period): array
    {
        // Triwulan yang dicakup periode terpilih: triwulan N untuk scope
        // triwulan, TW I–II / TW III–IV untuk semester I / II. Scope
        // bulanan: kolom realisasi hanya bulan terpilih; pecahan alokasi
        // cocok bila bulannya sama, atau triwulannya sama dengan triwulan
        // bulan terpilih bila pecahan hanya terkoordinat per triwulan.
        $isMonthly = $scope === SpjPeriodicReportRegistry::SCOPE_MONTHLY && $period >= 1 && $period <= 12;
        $quarters = match (true) {
            $scope === SpjPeriodicReportRegistry::SCOPE_QUARTERLY && $period >= 1 && $period <= 4 => [$period],
            $scope === SpjPeriodicReportRegistry::SCOPE_SEMESTER && $period >= 1 && $period <= 2 => $period === 1 ? [1, 2] : [3, 4],
            $isMonthly => [intdiv($period - 1, 3) + 1],
            default => [1],
        };
        $quarter = $quarters[0];
        $months = $isMonthly
            ? [$period]
            : range((($quarters[0] - 1) * 3) + 1, $quarters[count($quarters) - 1] * 3);
        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);
        $fundSourceId = (int) ($this->context->fundSourceId() ?? 0);

        $rows = [];
        $hasData = false;
        $totals = ['jumlah' => 0.0, 'months' => array_fill_keys($months, 0.0)];

        if ($this->fundFilterIds() !== []) {
            /** @var Collection<int,array> $budgetRows */
            $budgetRows = $this->budgetRowsForSelectedFunds($year);

            $realization = $this->rpdRealization($months, $year);

            // Kumpulkan item per hierarki: program -> sub -> kegiatan.
            /** @var array<int,array{subs:array<string,array{label:string,activities:array<string,array{label:string,items:array<int,array<string,mixed>}>}>}>} $tree */
            $tree = [];
            foreach ($budgetRows as $row) {
                $amount = (float) ($row['amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }
                $activityCode = trim((string) ($row['activity_code'] ?? ''), '.');
                $program = BospRekapStandardMapper::a1RowForActivity($activityCode);
                if ($program === null) {
                    continue;
                }
                $parts = array_values(array_filter(explode('.', $activityCode), fn (string $part): bool => $part !== ''));
                $subCode = count($parts) >= 2 ? $parts[0].'.'.$parts[1] : $parts[0];
                $subNo = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : 0;

                $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
                $rapbsId = (string) ($row['source_rapbs_id'] ?? '');
                $itemMonths = [];
                foreach ($months as $month) {
                    $itemMonths[$month] = (float) ($realization[$rapbsId][$month] ?? 0);
                }

                // Jumlah/Vol/Satuan/Tarif mengikuti alokasi periode terpilih
                // (arkas_mirror_rapbs_periode lewat snapshot `periods`).
                // Bila baris punya pecahan periode terkoordinat tetapi
                // tidak ada pada periode terpilih, nilainya nol/kosong —
                // bukan angka tahunan. Payload tahunan hanya fallback saat
                // baris sama sekali tidak punya pecahan periode terkoordinat.
                $periodAmount = 0.0;
                $periodVolume = 0.0;
                $periodUnit = '';
                $periodUnitPrice = 0.0;
                $hasCoordinatedPeriod = false;
                $hasPeriodMatch = false;
                foreach ((array) ($row['periods'] ?? []) as $periodRow) {
                    if (! is_array($periodRow)) {
                        continue;
                    }
                    $periodMonth = (int) ($periodRow['__MONTH_NUMBER'] ?? 0);
                    $periodQuarter = (int) ($periodRow['__QUARTER_NUMBER'] ?? 0);
                    if ($periodMonth > 0 || $periodQuarter > 0) {
                        $hasCoordinatedPeriod = true;
                    }
                    // Scope bulanan: pecahan berkoordinat bulan hanya cocok
                    // pada bulannya sendiri — triwulan yang diturunkan
                    // resolver dari bulan itu tidak boleh menarik pecahan
                    // bulan lain dalam triwulan yang sama (tanpa ini, RPD
                    // bulan 4/5/6 menjumlah seluruh pecahan triwulannya).
                    // Pecahan yang hanya berkoordinat triwulan (bulan 0)
                    // tetap cocok per triwulan.
                    $matchesPeriod = $isMonthly
                        ? ($periodMonth > 0
                            ? in_array($periodMonth, $months, true)
                            : in_array($periodQuarter, $quarters, true))
                        : (in_array($periodMonth, $months, true) || in_array($periodQuarter, $quarters, true));
                    if (! $matchesPeriod) {
                        continue;
                    }
                    $hasPeriodMatch = true;
                    $periodAmount += (float) (ArkasMirrorResolver::field($periodRow, ['JUMLAH', 'AMOUNT', 'JUMLAH_TOTAL']) ?? 0);
                    $periodVolume += (float) (ArkasMirrorResolver::field($periodRow, ['VOLUME', 'VOLUME_TOTAL']) ?? 0);
                    if ($periodUnit === '') {
                        $periodUnit = (string) (ArkasMirrorResolver::field($periodRow, ['SATUAN', 'UNIT']) ?? '');
                    }
                    if ($periodUnitPrice <= 0.0) {
                        $periodUnitPrice = (float) (ArkasMirrorResolver::field($periodRow, ['HARGA_SATUAN']) ?? 0);
                    }
                }
                $fallbackVolume = (float) (ArkasMirrorResolver::field($payload, ['VOLUME_TOTAL', 'VOLUME']) ?? 0);
                $fallbackUnit = (string) (ArkasMirrorResolver::field($payload, ['SATUAN', 'UNIT']) ?? '');
                $fallbackUnitPrice = (float) (ArkasMirrorResolver::field($payload, ['HARGA_SATUAN']) ?? 0);
                $itemVolume = $hasPeriodMatch ? $periodVolume : ($hasCoordinatedPeriod ? 0.0 : $fallbackVolume);
                $itemUnit = $hasPeriodMatch
                    ? ($periodUnit !== '' ? $periodUnit : $fallbackUnit)
                    : ($hasCoordinatedPeriod ? '' : $fallbackUnit);
                $itemUnitPrice = $hasPeriodMatch
                    ? ($periodUnitPrice > 0.0 ? $periodUnitPrice : $fallbackUnitPrice)
                    : ($hasCoordinatedPeriod ? 0.0 : $fallbackUnitPrice);
                $itemAmount = $hasPeriodMatch ? $periodAmount : ($hasCoordinatedPeriod ? 0.0 : $amount);
                // Baris tanpa alokasi pada periode terpilih tidak ditampilkan.
                if ($itemAmount <= 0) {
                    continue;
                }
                $hasData = true;

                $tree[$program] ??= ['subs' => []];
                $tree[$program]['subs'][$subCode] ??= [
                    'label' => BospRekapStandardMapper::k7SubProgramLabel($subNo),
                    'activities' => [],
                ];
                $tree[$program]['subs'][$subCode]['activities'][$activityCode] ??= [
                    'label' => trim((string) ($row['activity_name'] ?? '')) ?: $activityCode,
                    'items' => [],
                ];
                $tree[$program]['subs'][$subCode]['activities'][$activityCode]['items'][] = [
                    'uraian' => trim((string) ($row['description'] ?? '')) ?: trim((string) ($row['activity_name'] ?? '')),
                    'volume' => $itemVolume,
                    'unit' => $itemUnit,
                    'unit_price' => $itemUnitPrice,
                    'jumlah' => $itemAmount,
                    'months' => $itemMonths,
                ];
            }

            $programLabels = BospRekapStandardMapper::k7Programs();
            $headerRow = fn (string $level, string $code, string $label, float $jumlah, array $rowMonths): array => [
                'level' => $level,
                'no' => 0,
                'code' => $code,
                'label' => $label,
                'volume' => 0.0,
                'unit' => '',
                'unit_price' => 0.0,
                'jumlah' => $jumlah,
                'months' => $rowMonths,
            ];
            foreach ($programLabels as $programNo => $programLabel) {
                $programMonths = array_fill_keys($months, 0.0);
                $programJumlah = 0.0;
                $subRows = [];
                $subs = $tree[$programNo]['subs'] ?? [];
                uksort($subs, fn (string $a, string $b): int => strnatcasecmp($a, $b));
                foreach ($subs as $subCode => $sub) {
                    $subMonths = array_fill_keys($months, 0.0);
                    $subJumlah = 0.0;
                    $activityRows = [];
                    $activities = $sub['activities'];
                    uksort($activities, fn (string $a, string $b): int => strnatcasecmp($a, $b));
                    foreach ($activities as $activityCode => $activity) {
                        $activityMonths = array_fill_keys($months, 0.0);
                        $activityJumlah = 0.0;
                        $itemRows = [];
                        foreach ($activity['items'] as $item) {
                            $activityJumlah += $item['jumlah'];
                            foreach ($months as $month) {
                                $activityMonths[$month] += $item['months'][$month];
                            }
                            $itemRows[] = [
                                'level' => 'item',
                                'no' => 0,
                                'code' => $activityCode.'.',
                                'label' => $item['uraian'],
                                'volume' => $item['volume'],
                                'unit' => $item['unit'],
                                'unit_price' => $item['unit_price'],
                                'jumlah' => $item['jumlah'],
                                'months' => $item['months'],
                            ];
                        }
                        $subJumlah += $activityJumlah;
                        foreach ($months as $month) {
                            $subMonths[$month] += $activityMonths[$month];
                        }
                        $activityRows[] = $headerRow('activity', $activityCode.'.', $activity['label'], $activityJumlah, $activityMonths);
                        foreach ($itemRows as $itemRow) {
                            $activityRows[] = $itemRow;
                        }
                    }
                    $programJumlah += $subJumlah;
                    foreach ($months as $month) {
                        $programMonths[$month] += $subMonths[$month];
                    }
                    $subRows[] = $headerRow('sub', $subCode.'.', $sub['label'], $subJumlah, $subMonths);
                    foreach ($activityRows as $activityRow) {
                        $subRows[] = $activityRow;
                    }
                }
                $totals['jumlah'] += $programJumlah;
                foreach ($months as $month) {
                    $totals['months'][$month] += $programMonths[$month];
                }
                $rows[] = $headerRow('program', sprintf('%02d.', $programNo), $programLabel, $programJumlah, $programMonths);
                foreach ($subRows as $subRow) {
                    $rows[] = $subRow;
                }
            }
            // Nomor urut kolom No mengikuti urutan tampil.
            foreach ($rows as $index => $row) {
                $rows[$index]['no'] = $index + 1;
            }
        }

        $monthNames = RkasReportService::MONTH_NAMES;
        $isSemester = $scope === SpjPeriodicReportRegistry::SCOPE_SEMESTER && $period >= 1 && $period <= 2;
        $lastMonth = $months[count($months) - 1];

        // Semester memakai kolom triwulan (I-II / III-IV), bukan kolom bulan.
        $quarterNames = [];
        if ($isSemester) {
            foreach ($quarters as $coveredQuarter) {
                $quarterNames[$coveredQuarter] = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'][$coveredQuarter];
            }
            foreach ($rows as $index => $row) {
                $rows[$index]['quarters'] = $this->rpdQuarterSums($row['months'], $quarters);
            }
            $totals['quarters'] = $this->rpdQuarterSums($totals['months'], $quarters);
        }

        return [
            'rows' => $rows,
            'totals' => $totals,
            'quarter' => $quarter,
            'quarter_label' => $isSemester ? $this->k2SemesterLabel($period) : ($isMonthly ? $this->registry->monthName($period) : $this->k2QuarterLabel($quarter)),
            'period_row_label' => $isSemester ? 'SEMESTER' : ($isMonthly ? 'BULAN' : 'TRIWULAN'),
            'columns' => $isSemester ? 'quarter' : 'month',
            'quarter_names' => $quarterNames,
            'month_names' => array_combine($months, array_map(fn (int $m): string => $monthNames[$m - 1], $months)),
            'month_range' => $isMonthly
                ? 'BULAN '.mb_strtoupper($monthNames[$months[0] - 1]).' '.$year
                : 'BULAN '.mb_strtoupper($monthNames[$months[0] - 1]).' S.D '.mb_strtoupper($monthNames[$lastMonth - 1]).' '.$year,
            'has_data' => $hasData,
        ];
    }

    /**
     * Jumlah realisasi per triwulan dari peta bulan: [triwulan => jumlah].
     *
     * @param  array<int,float>  $months
     * @param  list<int>  $quarters
     * @return array<int,float>
     */
    private function rpdQuarterSums(array $months, array $quarters): array
    {
        $sums = [];
        foreach ($quarters as $quarter) {
            $sums[$quarter] = 0.0;
            foreach (range((($quarter - 1) * 3) + 1, $quarter * 3) as $month) {
                $sums[$quarter] += (float) ($months[$month] ?? 0);
            }
        }

        return $sums;
    }

    /**
     * Realisasi BELANJA kas umum per ID_RAPBS per bulan: [id_rapbs => [bulan => jumlah]].
     *
     * Tautan memakai rantai kanonis kas_umum.ID_RAPBS_PERIODE ->
     * rapbs_periode.ID_RAPBS, fallback ID_RAPBS langsung dari baris kas.
     *
     * @param  array<int>  $months
     * @return array<string,array<int,float>>
     */
    private function rpdRealization(array $months, int $year): array
    {
        $map = [];
        if ($months === []) {
            return $map;
        }

        $fundSourceId = $this->context->fundSourceId();
        $periodToRapbs = [];
        foreach (DB::connection('school')->table('arkas_mirror_rapbs_periode')->get(['payload']) as $record) {
            $payload = json_decode((string) $record->payload, true);
            if (! is_array($payload)) {
                continue;
            }
            $periodId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS_PERIODE']) ?? '');
            $rapbsId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS']) ?? '');
            if ($periodId !== '' && $rapbsId !== '') {
                $periodToRapbs[$periodId] = $rapbsId;
            }
        }

        $placeholders = implode(',', array_fill(0, count($months), '?'));
        $records = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
            ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
            ->get(['payload']);

        foreach ($records as $record) {
            $payload = array_change_key_case(json_decode((string) $record->payload, true) ?? [], CASE_UPPER);
            if (! $this->kasMatchesFunds($payload)) {
                continue;
            }
            if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) !== 'BELANJA') {
                continue;
            }
            $periodId = (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS_PERIODE']) ?? '');
            $rapbsId = $periodToRapbs[$periodId] ?? (string) (ArkasMirrorResolver::field($payload, ['ID_RAPBS']) ?? '');
            if ($rapbsId === '') {
                continue;
            }
            try {
                $month = (int) Carbon::parse((string) ($payload['TANGGAL_TRANSAKSI'] ?? ''))->month;
            } catch (\Throwable) {
                continue;
            }
            if (! in_array($month, $months, true)) {
                continue;
            }
            $map[$rapbsId] ??= array_fill_keys($months, 0.0);
            $map[$rapbsId][$month] += (float) ($payload['JUMLAH'] ?? 0);
        }

        return $map;
    }

    /**
     * Label triwulan gaya formulir resmi: "I ( Satu )".
     */
    private function k2QuarterLabel(int $quarter): string
    {
        $romans = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];
        $words = [1 => 'Satu', 2 => 'Dua', 3 => 'Tiga', 4 => 'Empat'];

        return ($romans[$quarter] ?? '-').' ( '.($words[$quarter] ?? '-').' )';
    }

    /**
     * Label semester gaya formulir resmi: "I ( Satu )".
     */
    private function k2SemesterLabel(int $semester): string
    {
        $romans = [1 => 'I', 2 => 'II'];
        $words = [1 => 'Satu', 2 => 'Dua'];

        return ($romans[$semester] ?? '-').' ( '.($words[$semester] ?? '-').' )';
    }

    /**
     * Rentang bulan triwulan gaya formulir resmi:
     * "01 Januari  s.d 31 Maret 2026".
     */
    private function k2MonthRange(int $quarter, int $year): string
    {
        return $this->k2MonthRangeFromMonths((($quarter - 1) * 3) + 1, $quarter * 3, $year);
    }

    /**
     * Rentang bulan gaya formulir resmi dari bulan awal sampai bulan akhir,
     * dipakai triwulan (3 bulan) dan semester (6 bulan):
     * "01 Januari  s.d 31 Maret 2026".
     */
    private function k2MonthRangeFromMonths(int $first, int $last, int $year): string
    {
        $months = RkasReportService::MONTH_NAMES;
        $lastDay = Carbon::create($year, $last, 1)?->endOfMonth()->day ?? 30;

        return sprintf('01 %s  s.d %02d %s %d', $months[$first - 1], $lastDay, $months[$last - 1], $year);
    }

    /**
     * Kolom Belanja Modal A-1 berdasarkan kode rekening: `5.2.02.*` =
     * Peralatan dan Mesin, `5.2` lainnya (mis. `5.2.05.*`) = Aset Tetap
     * Lainnya BOS. Kode selain `5.2` tidak mengisi kolom modal.
     */
    private function a1ModalColumn(string $accountCode): ?string
    {
        if (! str_starts_with($accountCode, '5.2')) {
            return null;
        }

        return str_starts_with($accountCode, '5.2.02') ? 'modal_mesin' : 'modal_aset';
    }

    /**
     * Deteksi Aset Tetap Lainnya BOS untuk A-1. Aturan terverifikasi dari
     * contoh resmi TW I 2026: belanja buku perpustakaan (kode 05.02.*)
     * masuk kolom Aset Tetap Lainnya BOS. Hanya dipakai bila kode rekening
     * transaksi kosong.
     */
    private function a1IsAsetTetapLainnya(?string $activityCode, string $description): bool
    {
        $code = trim(trim((string) $activityCode), '.');
        if (str_starts_with($code, '05.02')) {
            return true;
        }

        return (bool) preg_match('/\bbuku\b/i', $description);
    }

    /**
     * Rentang periode gaya kop resmi: "01 JANUARI - 31 MARET 2024".
     *
     * @return array{range:string,place:string,signed_date:string}
     */
    private function bosA1Title(array $summary): array
    {
        $range = '-';
        $signedDate = '-';
        try {
            $from = filled($summary['date_from'] ?? null) ? Carbon::parse((string) $summary['date_from']) : null;
            $to = filled($summary['date_to'] ?? null) ? Carbon::parse((string) $summary['date_to']) : null;
            if ($from && $to) {
                $range = mb_strtoupper($from->translatedFormat('d F')).' - '.mb_strtoupper($to->translatedFormat('d F Y'));
                $signedDate = $to->translatedFormat('d F Y');
            }
        } catch (\Throwable) {
            $range = '-';
            $signedDate = '-';
        }

        $school = $this->context->school();
        $place = trim((string) ($school->desa ?? '')) ?: trim((string) ($school->district ?? '')) ?: '-';

        return ['range' => $range, 'place' => $place, 'signed_date' => $signedDate];
    }

    /**
     * Data REGISTER PENUTUPAN KAS Formulir BOS-K7B.
     *
     * D = total penerimaan ledger (termasuk saldo awal), K = total
     * pengeluaran, A = saldo buku, B = saldo kas fisik (bank + tunai dari
     * BKU; rincian pecahan uang kertas/logam diisi manual saat opname
     * karena tidak tersedia di mirror).
     *
     * @param  array<string,mixed>  $summary
     * @return array{closing_date:string,weekday_date:string,prev_closing:string,total_in:float,total_out:float,book:float,bank:float,cash:float,securities:float,diff:float,paper:list<array{label:string,denom:float}>,coins:list<array{label:string,denom:float}>}
     */
    private function k7bData(string $scope, ?int $period, array $summary): array
    {
        $rows = $this->bkuLedgerRows($scope, $period);
        $total = end($rows);
        $totalIn = (float) (is_array($total) ? ($total['incoming'] ?? 0) : 0);
        $totalOut = (float) (is_array($total) ? ($total['outgoing'] ?? 0) : 0);
        $bank = (float) $this->bkuClosing['bank'];
        $cash = (float) $this->bkuClosing['cash'];
        $book = (float) (is_array($total) ? ($total['balance'] ?? $bank + $cash) : $bank + $cash);

        $closingDate = '-';
        $weekdayDate = '-';
        $prevClosing = '-';
        try {
            if (filled($summary['date_to'] ?? null)) {
                $end = Carbon::parse((string) $summary['date_to']);
                $closingDate = $end->translatedFormat('d F Y');
                $weekdayDate = $end->translatedFormat('l, d F Y');
            }
            if (filled($summary['date_from'] ?? null)) {
                $prevClosing = Carbon::parse((string) $summary['date_from'])->subDay()->translatedFormat('d F Y');
            }
        } catch (\Throwable) {
            $closingDate = '-';
            $weekdayDate = '-';
        }

        return [
            'closing_date' => $closingDate,
            'weekday_date' => $weekdayDate,
            'prev_closing' => $prevClosing,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'book' => $book,
            'bank' => $bank,
            'cash' => $cash,
            'securities' => 0.0,
            'diff' => $book - ($bank + $cash),
            'paper' => [
                ['label' => 'Rp 100.000', 'denom' => 100000],
                ['label' => 'Rp 50.000', 'denom' => 50000],
                ['label' => 'Rp 20.000', 'denom' => 20000],
                ['label' => 'Rp 10.000', 'denom' => 10000],
                ['label' => 'Rp 5.000', 'denom' => 5000],
                ['label' => 'Rp 2.000', 'denom' => 2000],
                ['label' => 'Rp 1.000', 'denom' => 1000],
            ],
            'coins' => [
                ['label' => 'Rp 1.000', 'denom' => 1000],
                ['label' => 'Rp 500', 'denom' => 500],
                ['label' => 'Rp 200', 'denom' => 200],
                ['label' => 'Rp 100', 'denom' => 100],
            ],
        ];
    }

    /**
     * Data BERITA ACARA PEMERIKSAAN KAS Formulir BOS-K7C.
     *
     * Angka mengikuti K7B/BKU periode yang sama; nomor SK tidak tersedia
     * di skema sehingga memakai placeholder untuk diisi manual.
     *
     * @param  array<string,mixed>  $summary
     * @return array{weekday_date:string,closing_date:string,cash:float,bank:float,securities:float,total:float,book:float,diff:float}
     */
    private function k7cData(string $scope, ?int $period, array $summary): array
    {
        $k7b = $this->k7bData($scope, $period, $summary);

        return [
            'weekday_date' => $k7b['weekday_date'],
            'closing_date' => $k7b['closing_date'],
            'cash' => $k7b['cash'],
            'bank' => $k7b['bank'],
            'securities' => 0.0,
            'total' => $k7b['cash'] + $k7b['bank'],
            'book' => $k7b['book'],
            'diff' => $k7b['diff'],
        ];
    }

    /**
     * Data Formulir BOS-K7: Realisasi Penggunaan Dana Tiap Jenis Anggaran.
     *
     * Struktur mengikuti formulir resmi (terverifikasi terhadap contoh
     * TW II 2025): kop identitas sekolah + kotak "Formulir Bos-K7", tabel
     * 9 kolom (No. Kode | Uraian Kegiatan | Jumlah | Rutin | BOS
     * Pusat/Provinsi/Kab-Kota | Bantuan Lain | Sumber Pendapatan Lainnya)
     * dengan baris bernomor 1,2,3,4,5,8,9,10,11, hierarki A (penerimaan:
     * saldo awal, rutin, BOS, bantuan lain, sumber pendapatan lainnya,
     * total) -> B/I (Program Sekolah: 8 program -> sub-program -> kegiatan
     * dari kode kegiatan transaksi) -> II (total penggunaan) -> C
     * (sisa = I-II), lalu blok tanda tangan Komite/Kepala Sekolah/
     * Bendahara.
     *
     * Nominal penggunaan memakai gross_amount seperti A-1 agar konsisten
     * antar laporan. Transaksi tanpa kode kegiatan 01-08 dilaporkan
     * sebagai unmapped (tidak masuk JUMLAH).
     *
     * @param  array<string,mixed>  $summary
     * @return array{title:array{heading:string,year_line:string,range_line:string},fund_column:string,rows:list<array{kind:string,code:string,label:string,bold:bool,zero_dash:bool,amounts:array<string,float>}>,unmapped:float,unmappedCount:int,place:string,signed_date:string}
     */
    private function k7Data(string $scope, ?int $period, Collection $transactions, array $summary): array
    {
        $months = $this->scopeMonths($scope, $period);
        $fiscalYear = FiscalYear::query()->find($this->context->fiscalYearId());
        $year = (int) ($fiscalYear?->year ?: now()->year);
        $fundName = (string) ($fiscalYear?->fundSource?->name ?? $fiscalYear?->fund_source ?? '');
        $fundColumn = $this->k7FundColumn($fundName);

        $zero = fn (): array => [
            'jumlah' => 0.0, 'rutin' => 0.0, 'pusat' => 0.0, 'provinsi' => 0.0,
            'kab_kota' => 0.0, 'bantuan_lain' => 0.0, 'sumber_lainnya' => 0.0,
        ];

        // ---- A. Penerimaan dari mirror kas umum ----
        $receipts = $this->k7Receipts($months, $year);
        // Aturan domain: Pendapatan Rutin dikosongkan pada K7.
        $receipts['rutin'] = 0.0;
        // Aturan domain: penerimaan BOS triwulan = penerimaan Tahap / 2,
        // hanya untuk BOSP Reguler. Fund source lain (mis. BOP/BOSDA) tidak dibagi 2.
        // Tahap 1 = bulan 1-6 (TW I-II), Tahap 2 = bulan 7-12 (TW III-IV).
        if ($scope === 'triwulan' && $period !== null && $period >= 1 && $period <= 4
            && str_contains(mb_strtolower(trim($fundName)), 'bosp')) {
            $tahapMonths = $period <= 2 ? [1, 2, 3, 4, 5, 6] : [7, 8, 9, 10, 11, 12];
            $tahapReceipts = $this->k7Receipts($tahapMonths, $year);
            $receipts['bos'] = $tahapReceipts['bos'] / 2;
        }
        $in = $zero();
        $in['rutin'] += $receipts['rutin'];
        $in['bantuan_lain'] += $receipts['bantuan_lain'];
        $in['sumber_lainnya'] += $receipts['sumber_lainnya'];
        $in[$fundColumn] += $receipts['saldo_awal'] + $receipts['bos'];
        $in['jumlah'] = $in['rutin'] + $in['pusat'] + $in['provinsi'] + $in['kab_kota'] + $in['bantuan_lain'] + $in['sumber_lainnya'];

        $rows = [];
        $add = function (string $kind, string $code, string $label, array $amounts, bool $bold, bool $zeroDash = true) use (&$rows): void {
            $rows[] = [
                'kind' => $kind, 'code' => $code, 'label' => $label,
                'amounts' => $amounts, 'bold' => $bold, 'zero_dash' => $zeroDash,
            ];
        };

        $add('section', 'A', 'Penerimaan Terdiri Dari', $in, true);
        $detail = function (string $label, float $value, string $column) use ($add, $zero): void {
            $amounts = $zero();
            $amounts['jumlah'] = $value;
            $amounts[$column] = $value;
            $add('detail', '', $label, $amounts, false);
        };
        $detail('Saldo Awal', $receipts['saldo_awal'], $fundColumn);
        $detail('Pendapatan Rutin', $receipts['rutin'], 'rutin');
        $detail('Bantuan Operasional Sekolah', $receipts['bos'], $fundColumn);
        $detail('Bantuan Lain', $receipts['bantuan_lain'], 'bantuan_lain');
        $detail('Sumber Pendapatan Lainnya', $receipts['sumber_lainnya'], 'sumber_lainnya');
        $add('detail', '', 'Total Penerimaan', $in, false);

        // ---- B/I. Penggunaan dana per hierarki kegiatan ----
        $add('section', 'B', 'Penggunaan Dana :', $zero(), true, false);
        [$usage, $unmapped, $unmappedCount] = $this->k7UsageHierarchy($transactions);

        $out = $zero();
        $out[$fundColumn] = $usage['total'];
        $out['jumlah'] = $usage['total'];
        $add('section', 'I', 'Program Sekolah', $out, true);

        foreach (BospRekapStandardMapper::k7Programs() as $programNo => $programLabel) {
            $program = $usage['programs'][$programNo] ?? ['total' => 0.0, 'subs' => []];
            $programAmounts = $zero();
            $programAmounts[$fundColumn] = $program['total'];
            $programAmounts['jumlah'] = $program['total'];
            // Label resmi K7 untuk program 04 (contoh resmi TW I 2026).
            if ($programNo === 4) {
                $programLabel = 'Standar Tenaga Kependidikan';
            }
            $add('program', sprintf('%02d.', $programNo), $programLabel, $programAmounts, true);
            foreach ($program['subs'] as $subNo => $sub) {
                $subAmounts = $zero();
                $subAmounts[$fundColumn] = $sub['total'];
                $subAmounts['jumlah'] = $sub['total'];
                $add('sub', sprintf('%02d.%02d.', $programNo, $subNo), $sub['label'], $subAmounts, true);
                foreach ($sub['activities'] as $activityCode => $activity) {
                    $activityAmounts = $zero();
                    $activityAmounts[$fundColumn] = $activity['total'];
                    $activityAmounts['jumlah'] = $activity['total'];
                    $add('activity', $activityCode.'.', $activity['label'], $activityAmounts, false);
                }
            }
        }

        // ---- II. Total & C. Sisa ----
        $add('section', '', 'Total Penggunaan Dana', $out, true);
        $rest = $zero();
        foreach (['rutin', 'pusat', 'provinsi', 'kab_kota', 'bantuan_lain', 'sumber_lainnya'] as $column) {
            $rest[$column] = $in[$column] - $out[$column];
        }
        $rest['jumlah'] = $in['jumlah'] - $out['jumlah'];
        $add('section', 'C', 'Sisa Dana = I - II (Pengembalian)', $rest, true);

        $signed = $this->bosA1Title($summary);

        return [
            'title' => $this->k7Title($summary, $scope, $period, $year),
            'fund_column' => $fundColumn,
            'rows' => $rows,
            'unmapped' => $unmapped,
            'unmappedCount' => $unmappedCount,
            'place' => $signed['place'],
            'signed_date' => $signed['signed_date'],
        ];
    }

    /**
     * Judul kop resmi K7: "Realisasi Penggunaan Dana Tiap Jenis Anggaran /
     * Tahun Anggaran 2025 / Periode Tanggal 01 April S/D 30 Juni 2025
     * ( Triwulan II )".
     *
     * @param  array<string,mixed>  $summary
     * @return array{heading:string,year_line:string,range_line:string}
     */
    private function k7Title(array $summary, string $scope, ?int $period, int $year): array
    {
        $fromLabel = '-';
        $toLabel = '-';
        try {
            if (filled($summary['date_from'] ?? null)) {
                $fromLabel = Carbon::parse((string) $summary['date_from'])->translatedFormat('d F');
            }
            if (filled($summary['date_to'] ?? null)) {
                $toLabel = Carbon::parse((string) $summary['date_to'])->translatedFormat('d F Y');
            }
        } catch (\Throwable) {
            // Label tetap '-' bila tanggal periode tidak valid.
        }

        return [
            'heading' => 'Realisasi Penggunaan Dana Tiap Jenis Anggaran',
            'year_line' => 'Tahun Anggaran '.$year,
            'range_line' => 'Periode Tanggal '.$fromLabel.' S/D '.$toLabel.' ( '.$this->k7PeriodQualifier($scope, $period, $year).' )',
        ];
    }

    /** Kualifikasi periode gaya formulir: Triwulan II, Semester I, Bulan April, Tahun 2025. */
    private function k7PeriodQualifier(string $scope, ?int $period, int $year): string
    {
        $roman = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];

        return match ($scope) {
            SpjPeriodicReportRegistry::SCOPE_QUARTERLY => 'Triwulan '.($roman[$period ?? 0] ?? (string) $period),
            SpjPeriodicReportRegistry::SCOPE_SEMESTER => 'Semester '.($roman[$period ?? 0] ?? (string) $period),
            SpjPeriodicReportRegistry::SCOPE_MONTHLY => ($period >= 1 && $period <= 12)
                ? 'Bulan '.Carbon::create($year, $period, 1)->translatedFormat('F')
                : 'Bulanan',
            default => 'Tahun '.$year,
        };
    }

    /**
     * Kolom sumber dana K7 untuk nama fund source aktif. BOSP/BOS Reguler/
     * Kinerja (APBN) -> Pusat; BOSDA/BOP daerah mengikuti namanya;
     * default Pusat.
     */
    private function k7FundColumn(string $fundName): string
    {
        $name = mb_strtolower(trim($fundName));

        if (str_contains($name, 'provinsi')) {
            return 'provinsi';
        }
        if (str_contains($name, 'kab') || str_contains($name, 'kota') || str_contains($name, 'daerah')) {
            return 'kab_kota';
        }
        if (str_contains($name, 'bantuan lain')) {
            return 'bantuan_lain';
        }
        if (str_contains($name, 'rutin')) {
            return 'rutin';
        }
        if (str_contains($name, 'lainnya') || str_contains($name, 'pendapatan lain')) {
            return 'sumber_lainnya';
        }

        return 'pusat';
    }

    /**
     * Rincian penerimaan K7 dari mirror kas umum periode: saldo_awal
     * (bank+tunai bulan pertama), rutin (bunga bank), bos (Terima Dana BOS,
     * distinct bukti+tanggal+nominal seperti BPK), bantuan_lain (Terima
     * *Bantuan*), sumber_lainnya (penerimaan masuk lain). Transfer internal
     * (Setor/Tarik Tunai, Pergeseran Tunai) bukan penerimaan baru dan
     * dikecualikan.
     *
     * @return array{saldo_awal:float,rutin:float,bos:float,bantuan_lain:float,sumber_lainnya:float}
     */
    private function k7Receipts(array $months, int $year): array
    {
        $out = ['saldo_awal' => 0.0, 'rutin' => 0.0, 'bos' => 0.0, 'bantuan_lain' => 0.0, 'sumber_lainnya' => 0.0];
        if ($months === []) {
            return $out;
        }

        $firstMonth = min($months);
        $placeholders = implode(',', array_fill(0, count($months), '?'));
        $records = DB::connection('school')->table('arkas_mirror_kas_umum')
            ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
            ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
            ->get(['payload'])
            ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER))
            ->values();
        $records = $records->filter(
            fn (array $payload): bool => $this->kasMatchesFunds($payload)
        )->values();
        $records = $this->bkuDedupBackfillTax($records);

        $receivedKeys = [];
        foreach ($records as $payload) {
            $baseRek = $this->bkuBaseRek((string) ($payload['REK_BKU'] ?? ''));
            $amount = (float) ($payload['JUMLAH'] ?? 0);
            $month = (int) substr((string) ($payload['TANGGAL_TRANSAKSI'] ?? ''), 5, 2);
            if (! in_array($month, $months, true)) {
                continue;
            }
            if ($month === $firstMonth && in_array($baseRek, ['Saldo Awal Bank', 'Saldo Awal Tunai'], true)) {
                $out['saldo_awal'] += $amount;

                continue;
            }
            if ($baseRek === 'Terima Dana BOS') {
                $key = (string) ($payload['NO_BUKTI'] ?? '').'|'.(string) ($payload['TANGGAL_TRANSAKSI'] ?? '').'|'.$amount;
                if (! isset($receivedKeys[$key])) {
                    $receivedKeys[$key] = true;
                    $out['bos'] += $amount;
                }

                continue;
            }
            if ($baseRek === 'Bunga Bank') {
                $out['rutin'] += $amount;

                continue;
            }
            if (in_array($baseRek, ['Setor Tunai', 'Tarik Tunai', 'Pergeseran Tunai', 'Kas Keluar', 'Kas Keluar Non Tunai', 'Pajak Belanja Setor', 'Pajak Belanja Terima', 'Pajak Bunga'], true)) {
                continue;
            }
            if (str_starts_with($baseRek, 'Terima')) {
                if (str_contains(mb_strtolower($baseRek), 'bantuan')) {
                    $out['bantuan_lain'] += $amount;
                } else {
                    $out['sumber_lainnya'] += $amount;
                }

                continue;
            }
        }

        return $out;
    }

    /**
     * Hierarki penggunaan K7 dari transaksi periode: 8 program ->
     * sub-program (segmen 2 kode kegiatan) -> kegiatan (kode penuh).
     * Label program dari BospRekapStandardMapper::k7Programs(), label sub
     * dari k7SubProgramLabel(), label kegiatan dari activity_name mirror.
     *
     * @return array{0:array{total:float,programs:array<int,array{total:float,subs:array<int,array{total:float,label:string,activities:array<string,array{total:float,label:string}>}>}>},1:float,2:int}
     */
    private function k7UsageHierarchy(Collection $transactions): array
    {
        $programs = [];
        foreach (array_keys(BospRekapStandardMapper::k7Programs()) as $programNo) {
            $programs[$programNo] = ['total' => 0.0, 'subs' => []];
        }
        $total = 0.0;
        $unmapped = 0.0;
        $unmappedCount = 0;

        foreach ($transactions as $transaction) {
            $code = trim(trim((string) $transaction->sourceValue('activity_code')), '.');
            $gross = (float) $transaction->sourceValue('gross_amount');
            $program = BospRekapStandardMapper::a1RowForActivity($code);
            if ($program === null) {
                $unmapped += $gross;
                $unmappedCount++;

                continue;
            }
            $parts = array_values(array_filter(explode('.', $code), fn (string $part): bool => $part !== ''));
            $sub = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : 0;

            $activityName = trim((string) $transaction->sourceValue('activity_name'));
            if ($activityName === '') {
                $activityName = $code;
            }

            $programs[$program]['total'] += $gross;
            $total += $gross;
            if (! isset($programs[$program]['subs'][$sub])) {
                $programs[$program]['subs'][$sub] = [
                    'total' => 0.0,
                    'label' => BospRekapStandardMapper::k7SubProgramLabel($sub),
                    'activities' => [],
                ];
            }
            $programs[$program]['subs'][$sub]['total'] += $gross;
            if (! isset($programs[$program]['subs'][$sub]['activities'][$code])) {
                $programs[$program]['subs'][$sub]['activities'][$code] = ['total' => 0.0, 'label' => $activityName];
            }
            $programs[$program]['subs'][$sub]['activities'][$code]['total'] += $gross;
        }

        foreach ($programs as &$program) {
            ksort($program['subs']);
            foreach ($program['subs'] as &$sub) {
                ksort($sub['activities']);
            }
            unset($sub);
        }
        unset($program);

        return [['total' => $total, 'programs' => $programs], $unmapped, $unmappedCount];
    }

    /**
     * Data SPTJM: identitas penanda tangan + nominal periode dari mirror
     * (penerimaan distinct seperti rekap; penggunaan = jumlah BELANJA).
     *
     * @param  array<string,mixed>  $summary
     * @return array{year:int,fund:string,period_label:string,received:float,used:float,range:string,place:string,signed_date:string}
     */
    private function sptjmData(string $scope, ?int $period, array $summary): array
    {
        $year = (int) (FiscalYear::query()->find($this->context->fiscalYearId())?->year ?: now()->year);
        $fundSource = (string) (FiscalYear::query()->find($this->context->fiscalYearId())?->fundSource?->name ?? '-');

        $months = $this->scopeMonths($scope, $period);
        $received = 0.0;
        $used = 0.0;

        if ($months !== []) {
            $placeholders = implode(',', array_fill(0, count($months), '?'));
            $records = DB::connection('school')->table('arkas_mirror_kas_umum')
                ->whereRaw("CAST(strftime('%Y', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) = ?", [$year])
                ->whereRaw("CAST(strftime('%m', json_extract(payload, '\$.TANGGAL_TRANSAKSI')) AS INTEGER) IN ({$placeholders})", $months)
                ->orderByRaw("json_extract(payload, '\$.TANGGAL_TRANSAKSI')")
                ->orderBy('id')
                ->get(['payload'])
                ->map(fn ($row): array => array_change_key_case(json_decode((string) $row->payload, true) ?? [], CASE_UPPER))
                ->values();

            $records = $records->filter(
                fn (array $payload): bool => $this->kasMatchesFunds($payload)
            )->values();

            $receivedKeys = [];
            foreach ($records as $payload) {
                $amount = (float) ($payload['JUMLAH'] ?? 0);
                if (($payload['REK_BKU'] ?? '') === 'Terima Dana BOS') {
                    $key = (string) ($payload['NO_BUKTI'] ?? '').'|'.(string) ($payload['TANGGAL_TRANSAKSI'] ?? '').'|'.$amount;
                    if (! isset($receivedKeys[$key])) {
                        $receivedKeys[$key] = true;
                        $received += $amount;
                    }

                    continue;
                }
                if (strtoupper((string) ($payload['KATEGORI_BKU'] ?? '')) === 'BELANJA') {
                    $used += $amount;
                }
            }
        }

        $title = $this->bosA1Title($summary);
        $school = $this->context->school();
        $place = trim((string) ($school->desa ?? '')) ?: trim((string) ($school->district ?? '')) ?: '-';

        return [
            'year' => $year,
            'fund' => $fundSource,
            'period_label' => (string) ($summary['period_label'] ?? ''),
            'received' => $received,
            'used' => $used,
            'range' => $title['range'],
            'place' => $place,
            'signed_date' => $title['signed_date'],
        ];
    }

    /** @return list<array{key:string,label:string,type:string}> */
    private function recapColumns(): array
    {
        return [
            ['key' => 'no', 'label' => 'No', 'type' => 'integer'],
            ['key' => 'date', 'label' => 'Tanggal', 'type' => 'text'],
            ['key' => 'evidence', 'label' => 'No. Bukti', 'type' => 'text'],
            ['key' => 'activity', 'label' => 'Kegiatan', 'type' => 'text'],
            ['key' => 'account', 'label' => 'Rekening', 'type' => 'text'],
            ['key' => 'description', 'label' => 'Uraian', 'type' => 'text'],
            ['key' => 'gross', 'label' => 'Bruto', 'type' => 'money'],
            ['key' => 'tax', 'label' => 'Pajak', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Netto', 'type' => 'money'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function recapRows(Collection $transactions): array
    {
        return $transactions->values()->map(fn (Transaction $transaction, int $index): array => [
            'no' => $index + 1,
            'date' => $transaction->sourceDateString('transaction_date', 'd-m-Y') ?? '-',
            'evidence' => $transaction->sourceValue('no_bukti') ?: '-',
            'activity' => trim(($transaction->sourceValue('activity_code') ?: '').' '.($transaction->sourceValue('activity_name') ?: '')) ?: '-',
            'account' => trim(($transaction->sourceValue('account_code') ?: '').' '.($transaction->sourceValue('account_name') ?: '')) ?: '-',
            'description' => $transaction->sourceValue('description') ?: '-',
            'gross' => (float) $transaction->sourceValue('gross_amount'),
            'tax' => (float) $transaction->sourceValue('tax_total'),
            'net' => (float) $transaction->sourceValue('net_amount'),
        ])->all();
    }

    /** @return list<string> */
    private function statement(string $reportKey, string $periodLabel): array
    {
        return match ($reportKey) {
            'sptjm' => [
                "Dengan ini menyatakan bahwa penggunaan dana pada {$periodLabel} telah dicatat berdasarkan transaksi pada konteks sekolah, tahun anggaran, dan sumber dana aktif.",
                'Seluruh bukti pengeluaran, pemotongan pajak, dan dokumen pendukung menjadi bagian yang tidak terpisahkan dari pertanggungjawaban periode ini.',
            ],
            'k7b' => [
                "Register penutupan kas {$periodLabel} merangkum transaksi, nilai bruto, pajak, dan nilai yang dibayarkan pada periode laporan.",
                'Saldo fisik kas dan bank tetap harus dicocokkan dengan rekening koran/buku kas yang dikuasai bendahara pada tanggal penutupan.',
            ],
            'k7c' => [
                "Pada akhir {$periodLabel} dilakukan pemeriksaan atas pencatatan transaksi dan pertanggungjawaban kas berdasarkan data yang tersedia pada APP-SPJ.",
                'Hasil pemeriksaan ditandatangani setelah nilai pada laporan ini dicocokkan dengan bukti fisik dan saldo aktual.',
            ],
            'berita_acara_rekonsiliasi' => [
                "Berita acara rekonsiliasi {$periodLabel} dibuat berdasarkan pencocokan data transaksi, nilai bruto, pajak, dan realisasi netto pada konteks aktif.",
                'Lampiran rincian transaksi digunakan sebagai dasar penelusuran bila terdapat perbedaan dengan catatan eksternal.',
            ],
            default => [],
        };
    }

    private function orientation(string $presentation): string
    {
        return in_array($presentation, ['ledger', 'cash_ledger', 'bank_ledger', 'tax', 'transaction_recap', 'bku_ledger', 'bpk_bos', 'bos_a1', 'k2', 'rpd', 'rekap_bosp', 'item_recap'], true)
            ? 'landscape'
            : 'portrait';
    }

    /**
     * BKU resmi memakai kertas F4/Folio; A-1 yang lebar ikut folio; laporan lain tetap A4.
     */
    private function paper(string $presentation): string
    {
        return in_array($presentation, ['bku_ledger', 'cash_ledger', 'bpk_bos', 'bos_a1', 'k2', 'rpd'], true) ? 'folio' : 'a4';
    }

    /**
     * Label judul dinas: TRIWULAN I–IV / SEMESTER I–II / BULAN / TAHUN.
     *
     * @param  array<string,mixed>  $summary
     * @return array{title:string}
     */
    private function bpkTitle(array $summary, int $year): array
    {
        $scope = (string) ($summary['scope'] ?? '');
        $period = (int) ($summary['period'] ?? 0);
        $roman = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];

        if ($scope === SpjPeriodicReportRegistry::SCOPE_MONTHLY && $period >= 1 && $period <= 12) {
            $label = 'BULAN '.mb_strtoupper(Carbon::create($year, $period, 1)->translatedFormat('F')).' TAHUN '.$year;
        } elseif ($scope === SpjPeriodicReportRegistry::SCOPE_QUARTERLY && $period >= 1 && $period <= 4) {
            $label = 'TRIWULAN '.$roman[$period].' TAHUN '.$year;
        } elseif ($scope === SpjPeriodicReportRegistry::SCOPE_SEMESTER && $period >= 1 && $period <= 2) {
            $label = 'SEMESTER '.$roman[$period].' TAHUN '.$year;
        } else {
            $label = 'TAHUN '.$year;
        }

        return ['title' => 'REKAP REALISASI PENGGUNAAN DANA BOSP '.$label];
    }

    /**
     * Nama sekolah versi kop Dinas: prefix UPTD untuk SD/SMP Negeri.
     */
    private function bpkSchoolName(?string $name): string
    {
        $upper = mb_strtoupper((string) $name);

        if (preg_match('/^(SD|SMP)\b/i', (string) $name) === 1 && ! str_starts_with($upper, 'UPTD')) {
            return 'UPTD '.$upper;
        }

        return $upper;
    }

    private function fileName(string $label, string $periodLabel): string
    {
        $value = strtoupper($label.'-'.$periodLabel);
        $value = preg_replace('/[^A-Z0-9]+/', '-', $value) ?: 'LAPORAN-PERIODE';

        return trim($value, '-');
    }
}
