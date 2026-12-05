<?php

namespace App\Services;

use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Prioritas Rapor Pendidikan pada rencana RKAS (Tahap 6):
 * impor file Excel hasil aplikasi rekomendasi RKT/RKJP/ARKAS
 * (sheet "ARKAS"), pencocokan baris rekomendasi ke item
 * draf, penanda priority_flag, daftar usulan yang belum ada
 * di draf, toggle penanda manual, dan ringkasan prioritas.
 *
 * Keluaran aplikasi rekomendasi tidak membawa kode kegiatan
 * maupun kode rekening — kolom "Kegiatan ARKAS" berisi nama
 * kegiatan. Karena itu pencocokan memakai kemiripan nama
 * kegiatan + kemiripan uraian; kolom kode (bila kelak ada)
 * dipakai sebagai penguat. Penanda bersifat informatif:
 * tidak mengubah angka item, tidak memengaruhi validasi
 * triwulan/juknis, dan tidak memblokir finalisasi.
 */
class RkasPlanRaporService
{
    /** Nama bulan Indonesia → nomor bulan (1–12). */
    private const MONTHS = [
        'januari' => 1, 'februari' => 2, 'maret' => 3, 'april' => 4,
        'mei' => 5, 'juni' => 6, 'juli' => 7, 'agustus' => 8,
        'september' => 9, 'oktober' => 10, 'november' => 11, 'desember' => 12,
    ];

    public function __construct(
        private readonly OperationalAuditService $audit,
    ) {}

    /**
     * Baca baris rekomendasi dari file Excel hasil aplikasi
     * rekomendasi (sheet ARKAS). Parser toleran: sheet
     * dicari dari nama "ARKAS" atau dari header "Uraian
     * Kegiatan ARKAS"; baris header dideteksi pada 15 baris
     * pertama; kolom dipetakan dari label header; baris
     * TOTAL dan baris tanpa uraian dilewati.
     *
     * @return array<int, array{benahi:?string, penjelasan:?string, kegiatan:?string, uraian:string, bulan:?string, jumlah:?float, satuan:?string, harga:?float, activity_code:?string, account_code:?string}>
     *
     * @throws ValidationException
     */
    public function parseRecommendationFile(string $path): array
    {
        if (! is_file($path)) {
            throw ValidationException::withMessages([
                'rapor' => 'File rekomendasi Rapor Pendidikan tidak ditemukan.',
            ]);
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $workbook = $reader->load($path);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'rapor' => 'File tidak dapat dibaca sebagai Excel. Unggah file .xlsx hasil aplikasi rekomendasi RKT/RKJP/ARKAS.',
            ]);
        }

        try {
            $sheet = $this->findArkasSheet($workbook->getAllSheets());
            if ($sheet === null) {
                throw ValidationException::withMessages([
                    'rapor' => 'Sheet ARKAS tidak ditemukan pada file. Unggah file hasil aplikasi rekomendasi yang berisi sheet ARKAS.',
                ]);
            }

            [$headerRow, $columns] = $this->detectHeader($sheet);
            if ($headerRow === null || ! isset($columns['uraian'])) {
                throw ValidationException::withMessages([
                    'rapor' => 'Kolom "Uraian Kegiatan ARKAS" tidak ditemukan pada sheet ARKAS. Periksa kembali file hasil aplikasi rekomendasi.',
                ]);
            }

            $rows = [];
            $highestRow = $sheet->getHighestRow();
            for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
                $uraian = $this->cellText($sheet, $row, $columns['uraian']);
                if ($uraian === null || $uraian === '' || $this->normalizeText($uraian) === 'total') {
                    continue;
                }
                $kegiatan = isset($columns['kegiatan']) ? $this->cellText($sheet, $row, $columns['kegiatan']) : null;
                if ($kegiatan !== null && $this->normalizeText($kegiatan) === 'total') {
                    continue;
                }

                $rows[] = [
                    'benahi' => isset($columns['benahi']) ? $this->cellText($sheet, $row, $columns['benahi']) : null,
                    'penjelasan' => isset($columns['penjelasan']) ? $this->cellText($sheet, $row, $columns['penjelasan']) : null,
                    'kegiatan' => $kegiatan,
                    'uraian' => $uraian,
                    'bulan' => isset($columns['bulan']) ? $this->cellText($sheet, $row, $columns['bulan']) : null,
                    'jumlah' => isset($columns['jumlah']) ? $this->cellNumber($sheet, $row, $columns['jumlah']) : null,
                    'satuan' => isset($columns['satuan']) ? $this->cellText($sheet, $row, $columns['satuan']) : null,
                    'harga' => isset($columns['harga']) ? $this->cellNumber($sheet, $row, $columns['harga']) : null,
                    'activity_code' => isset($columns['activity_code']) ? $this->cellText($sheet, $row, $columns['activity_code']) : null,
                    'account_code' => isset($columns['account_code']) ? $this->cellText($sheet, $row, $columns['account_code']) : null,
                ];
            }
        } finally {
            $workbook->disconnectWorksheets();
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'rapor' => 'Tidak ada baris rekomendasi yang terbaca pada sheet ARKAS.',
            ]);
        }

        return $rows;
    }

    /**
     * Impor file rekomendasi: cocokkan tiap baris ke item
     * draf, tandai item yang cocok sebagai prioritas rapor
     * (angka item tidak berubah), dan kembalikan baris yang
     * belum ada di draf sebagai usulan.
     *
     * @return array{rows:int, matched:int, flagged:int, unmatched:array<int, array{benahi:?string, penjelasan:?string, kegiatan:?string, uraian:string, bulan:?string, jumlah:?float, satuan:?string, harga:?float, activity_code:?string, account_code:?string}>}
     *
     * @throws ValidationException
     */
    public function importAndFlag(RkasPlan $plan, string $path, int $actorId): array
    {
        $this->assertDraft($plan, 'diimpor rekomendasi rapornya');
        $plan->loadMissing('items');

        $rows = $this->parseRecommendationFile($path);

        $matched = 0;
        $flagged = 0;
        $unmatched = [];
        foreach ($rows as $row) {
            $item = $this->bestMatch($plan, $row);
            if ($item === null) {
                $unmatched[] = $row;

                continue;
            }
            $matched++;
            if (! $item->priority_flag) {
                $item->priority_flag = true;
                $item->save();
                $flagged++;
            }
        }

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'rapor_import',
            'Mengimpor '.count($rows).' baris rekomendasi Rapor Pendidikan: '.$matched.' cocok dengan item draf ('.
            $flagged.' item baru ditandai prioritas), '.count($unmatched).' belum ada di draf.',
        );

        return [
            'rows' => count($rows),
            'matched' => $matched,
            'flagged' => $flagged,
            'unmatched' => $unmatched,
        ];
    }

    /**
     * Hidup/matikan penanda prioritas rapor satu item secara
     * manual (cadangan untuk sekolah tanpa aplikasi
     * rekomendasi). Hanya pada rencana draft.
     *
     * @throws ValidationException
     */
    public function togglePriority(RkasPlanItem $item, int $actorId): RkasPlanItem
    {
        $item->loadMissing('plan');
        $plan = $item->plan;
        $this->assertDraft($plan, 'diubah penanda prioritasnya');

        $item->priority_flag = ! $item->priority_flag;
        $item->save();

        $this->audit->record(
            $plan->fiscal_year_id,
            'rkas_plan',
            $plan->id,
            'item_priority',
            ($item->priority_flag ? 'Menandai' : 'Menghapus penanda').' prioritas Rapor Pendidikan pada item "'.
            $item->description.'" di rencana RKAS.',
        );

        return $item;
    }

    /**
     * Ringkasan item prioritas rapor pada rencana: jumlah
     * item, nilai total, dan persentase terhadap pagu.
     *
     * @return array{items:int, amount:float, percent:float}
     */
    public function prioritySummary(RkasPlan $plan): array
    {
        $plan->loadMissing('items');
        $flagged = $plan->items->where('priority_flag', true);
        $amount = $flagged->sum(fn (RkasPlanItem $item): float => $item->totalAmount());
        $pagu = (float) $plan->pagu;

        return [
            'items' => $flagged->count(),
            'amount' => (float) $amount,
            'percent' => $pagu > 0 ? (float) $amount / $pagu * 100 : 0.0,
        ];
    }

    /** Nomor bulan (1–12) dari nama bulan Indonesia, atau null. */
    public function monthNumber(?string $monthName): ?int
    {
        if ($monthName === null) {
            return null;
        }

        return self::MONTHS[$this->normalizeText($monthName)] ?? null;
    }

    /**
     * Item draf yang paling cocok untuk satu baris
     * rekomendasi, atau null bila tidak ada yang melewati
     * ambang kemiripan. Pencocokan tidak mengubah angka
     * item apa pun.
     *
     * @param  array{kegiatan:?string, uraian:string, activity_code:?string, account_code:?string}  $row
     */
    private function bestMatch(RkasPlan $plan, array $row): ?RkasPlanItem
    {
        $best = null;
        $bestScore = 0.0;
        foreach ($plan->items as $item) {
            $uraianScore = $this->textSimilarity($row['uraian'], (string) $item->description);
            $kegiatanScore = $row['kegiatan'] !== null && $row['kegiatan'] !== ''
                ? $this->textSimilarity($row['kegiatan'], (string) $item->activity_name)
                : 0.0;
            $codeMatch = ($row['activity_code'] !== null && $row['activity_code'] !== ''
                    && trim($row['activity_code'], '.') === trim((string) $item->activity_code, '.'))
                || ($row['account_code'] !== null && $row['account_code'] !== ''
                    && trim($row['account_code']) === trim((string) $item->account_code));

            $isMatch = $uraianScore >= 0.6
                || ($kegiatanScore >= 0.6 && $uraianScore >= 0.34)
                || ($codeMatch && $uraianScore >= 0.34);
            if (! $isMatch) {
                continue;
            }

            $score = $uraianScore * 0.7 + $kegiatanScore * 0.3 + ($codeMatch ? 0.2 : 0.0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $item;
            }
        }

        return $best;
    }

    /**
     * Kemiripan dua teks: Jaccard atas himpunan kata sesudah
     * normalisasi (huruf kecil, non-alfanumerik menjadi
     * spasi). Teks yang sama persis sesudah normalisasi = 1.
     */
    private function textSimilarity(string $a, string $b): float
    {
        $normalizedA = $this->normalizeText($a);
        $normalizedB = $this->normalizeText($b);
        if ($normalizedA === '' || $normalizedB === '') {
            return 0.0;
        }
        if ($normalizedA === $normalizedB) {
            return 1.0;
        }

        $tokensA = array_unique(explode(' ', $normalizedA));
        $tokensB = array_unique(explode(' ', $normalizedB));
        $intersection = count(array_intersect($tokensA, $tokensB));
        $union = count(array_unique(array_merge($tokensA, $tokensB)));

        return $union > 0 ? $intersection / $union : 0.0;
    }

    private function normalizeText(string $text): string
    {
        $normalized = mb_strtolower(trim($text));
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? '');
    }

    /**
     * Sheet ARKAS: utamakan nama sheet "ARKAS"; cadangan
     * sheet mana pun yang memuat header uraian ARKAS.
     *
     * @param  array<int, Worksheet>  $sheets
     */
    private function findArkasSheet(array $sheets): ?Worksheet
    {
        foreach ($sheets as $sheet) {
            if (mb_strtolower(trim($sheet->getTitle())) === 'arkas') {
                return $sheet;
            }
        }
        foreach ($sheets as $sheet) {
            [$headerRow] = $this->detectHeader($sheet);
            if ($headerRow !== null) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * Deteksi baris header dan peta kolom dari label header
     * pada 15 baris pertama sheet.
     *
     * @return array{0:?int, 1:array<string, int>}
     */
    private function detectHeader(Worksheet $sheet): array
    {
        $labels = [
            'benahi' => ['kegiatan benahi'],
            'penjelasan' => ['penjelasan implementasi kegiatan'],
            'kegiatan' => ['kegiatan arkas'],
            'uraian' => ['uraian kegiatan arkas', 'uraian belanja', 'uraian'],
            'bulan' => ['bulan dianggarkan', 'bulan'],
            'jumlah' => ['jumlah', 'volume'],
            'satuan' => ['satuan'],
            'harga' => ['harga satuan rp', 'harga satuan'],
            'total' => ['total rp', 'total'],
            'activity_code' => ['kode kegiatan'],
            'account_code' => ['kode rekening'],
        ];

        $highestColumn = $sheet->getHighestColumn();
        for ($row = 1; $row <= 15; $row++) {
            $columns = [];
            $values = $sheet->rangeToArray('A'.$row.':'.$highestColumn.$row, null, true, false)[0] ?? [];
            foreach ($values as $index => $value) {
                if (! is_string($value) && ! is_numeric($value)) {
                    continue;
                }
                $normalized = $this->normalizeText((string) $value);
                if ($normalized === '') {
                    continue;
                }
                foreach ($labels as $key => $candidates) {
                    if (in_array($normalized, $candidates, true) && ! isset($columns[$key])) {
                        $columns[$key] = $index + 1;
                    }
                }
            }
            if (isset($columns['uraian']) && (isset($columns['kegiatan']) || isset($columns['jumlah']) || isset($columns['harga']))) {
                return [$row, $columns];
            }
        }

        return [null, []];
    }

    private function cellText(Worksheet $sheet, int $row, int $column): ?string
    {
        $value = $sheet->getCell([$column, $row])->getValue();
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function cellNumber(Worksheet $sheet, int $row, int $column): ?float
    {
        $value = $sheet->getCell([$column, $row])->getValue();
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $clean = preg_replace('/[^\d,.-]/', '', trim($value)) ?? '';
        if ($clean === '' || $clean === '-') {
            return null;
        }
        if (str_contains($clean, ',')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) === 1) {
            $clean = str_replace('.', '', $clean);
        }

        return is_numeric($clean) ? (float) $clean : null;
    }

    /** @throws ValidationException */
    private function assertDraft(RkasPlan $plan, string $verb): void
    {
        if (! $plan->isDraft()) {
            throw ValidationException::withMessages([
                'plan' => 'Rencana berstatus final terkunci dan tidak dapat '.$verb.'; buka kembali terlebih dahulu.',
            ]);
        }
    }
}
