<?php

namespace App\Services;

use App\Models\RkasPlan;
use App\Models\RkasPlanItem;
use App\Models\School;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Drawing as SharedDrawing;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Ekspor XLSX rencana RKAS tahun berikutnya dalam satu berkas
 * dua sheet: "Rencana RKAS {tahun}" bentuk Kertas Kerja
 * (kop, hierarki Program/Sub/Kegiatan/item, kolom bulan +
 * akumulasi triwulan, ringkasan juknis, tanda tangan) dan
 * "Input ARKAS" bentuk datar siap salin manual ke ARKAS
 * Online. Subtotal/total ditulis sebagai rumus Excel; semua
 * sel teks ditulis literal agar string diawali "=" tidak
 * menjadi formula (pelajaran audit 2026-09-29). Rencana draf
 * berpenanda "DRAF — BELUM FINAL" pada judul sheet pertama.
 */
class RkasPlanExcelService
{
    /** Kolom uang pada sheet Kertas Kerja: Jumlah, 12 bulan, TW1–TW4. */
    private const MONEY_COLUMNS = [8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24];

    private const LAST_COLUMN = 24;

    public function __construct(private readonly RkasPlanJuknisMapper $juknis) {}

    public function export(RkasPlan $plan, School $school, ?object $profile): string
    {
        $plan->loadMissing(['items' => fn ($query) => $query->orderBy('sort_order')->orderBy('id'), 'fiscalYear', 'fundSource']);

        $book = new Spreadsheet;
        $this->worksheetSheet($book->getActiveSheet(), $plan, $school, $profile);
        $this->inputArkasSheet($book->createSheet(), $plan);

        $temporaryPath = tempnam(sys_get_temp_dir(), 'rkas-rencana-');
        if ($temporaryPath === false) {
            throw new \RuntimeException('File sementara ekspor rencana RKAS tidak dapat dibuat.');
        }

        $path = $temporaryPath.'.xlsx';
        try {
            (new Xlsx($book))->save($path);
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        } finally {
            @unlink($temporaryPath);
            $book->disconnectWorksheets();
        }

        return $path;
    }

    private function worksheetSheet(Worksheet $sheet, RkasPlan $plan, School $school, ?object $profile): void
    {
        $year = (int) ($plan->fiscalYear?->year ?? 0);
        $sheet->setTitle(mb_substr('Rencana RKAS '.$year, 0, 31));
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_FOLIO);
        $sheet->getPageSetup()->setFitToWidth(1);
        $sheet->getPageSetup()->setFitToHeight(0);
        $sheet->getPageSetup()->setFitToPage(true);
        $sheet->getPageSetup()->setHorizontalCentered(true);
        $sheet->getPageMargins()->setTop(0.35);
        $sheet->getPageMargins()->setBottom(0.55);
        $sheet->getPageMargins()->setLeft(0.25);
        $sheet->getPageMargins()->setRight(0.25);
        $this->configureColumnWidths($sheet);

        $lastLetter = $this->col(self::LAST_COLUMN);
        $row = $this->insertLetterhead($sheet, $school) ? 2 : 1;

        $sheet->mergeCells("A{$row}:{$lastLetter}{$row}");
        $this->setCellValue($sheet, "A{$row}", 'RENCANA KERJA DAN ANGGARAN SEKOLAH (RKAS)');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $row++;
        $sheet->mergeCells("A{$row}:{$lastLetter}{$row}");
        $this->setCellValue($sheet, "A{$row}", 'TAHUN ANGGARAN : '.$year);
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $row++;
        if ($plan->isDraft()) {
            $sheet->mergeCells("A{$row}:{$lastLetter}{$row}");
            $this->setCellValue($sheet, "A{$row}", 'DRAF — BELUM FINAL');
            $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(12)->getColor()->setRGB('C00000');
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $row++;
        }
        $row++;

        $fundName = (string) ($plan->fundSource?->name ?? $plan->fiscalYear?->fund_source ?? '');
        $paguCell = null;
        foreach ([
            ['NPSN', (string) ($school->npsn ?? '')],
            ['Nama Sekolah', (string) ($school->name ?? '')],
            ['Alamat', trim((string) ($school->address ?? '')) !== '' ? (string) $school->address : '-'],
            ['Kabupaten', trim((string) ($school->regency ?? '')) !== '' ? (string) $school->regency : '-'],
            ['Provinsi', trim((string) ($school->province ?? '')) !== '' ? (string) $school->province : '-'],
            ['Sumber Dana', $fundName],
            ['Total Pagu', (float) $plan->pagu],
            ['Target per Triwulan (Pagu/4)', $plan->quarterTarget()],
        ] as [$label, $value]) {
            $this->setCellValue($sheet, "A{$row}", $label);
            $this->setCellValue($sheet, "B{$row}", ':');
            $this->setCellValue($sheet, "C{$row}", $value);
            if (is_numeric($value)) {
                $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode('#,##0');
            }
            if ($label === 'Total Pagu') {
                $paguCell = 'C'.$row;
            }
            $row++;
        }
        $row++;

        $this->setCellValue($sheet, "A{$row}", 'BELANJA');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;

        $headerRow = $row;
        $headers = ['No. Urut', 'Kode Rekening', 'Kode Kegiatan', 'Uraian', 'Volume', 'Satuan', 'Harga Satuan', 'Jumlah'];
        foreach (RkasReportService::MONTH_NAMES as $monthName) {
            $headers[] = $monthName;
        }
        array_push($headers, 'Triwulan I', 'Triwulan II', 'Triwulan III', 'Triwulan IV');
        foreach ($headers as $index => $header) {
            $this->setCellValue($sheet, $this->col($index + 1).$row, $header);
        }
        $this->headerRow($sheet, $row, self::LAST_COLUMN);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($row, $row);
        $row++;

        $tree = $this->buildTree($plan);
        $programRows = [];
        $componentCells = [];
        $number = 0;
        foreach ($tree as $program) {
            $programRow = $row;
            $programRows[] = $programRow;
            $this->groupRow($sheet, $row, $program['code'], $program['name'], 'program');
            $row++;
            $subRows = [];
            foreach ($program['subs'] as $sub) {
                $subRow = $row;
                $subRows[] = $subRow;
                $this->groupRow($sheet, $row, $sub['code'], $sub['name'], 'subprogram');
                $row++;
                $activityRows = [];
                foreach ($sub['activities'] as $activity) {
                    $activityRow = $row;
                    $activityRows[] = $activityRow;
                    $this->groupRow($sheet, $row, $activity['code'], $activity['name'], 'activity');
                    $row++;
                    $itemRows = [];
                    foreach ($activity['items'] as $item) {
                        $number++;
                        $this->itemRow($sheet, $row, $number, $item);
                        $itemRows[] = $row;
                        $component = $this->juknis->effectiveComponent($item) ?? '';
                        $componentCells[$component][] = 'H'.$row;
                        $row++;
                    }
                    $this->sumIntoRow($sheet, $activityRow, $itemRows);
                }
                $this->sumIntoRow($sheet, $subRow, $activityRows);
            }
            $this->sumIntoRow($sheet, $programRow, $subRows);
        }

        $totalRow = $row;
        $this->setCellValue($sheet, "D{$row}", 'JUMLAH');
        $this->sumIntoRow($sheet, $row, $programRows);
        $this->totalRowStyle($sheet, $row);
        $row++;

        $targetRow = $row;
        $this->setCellValue($sheet, "D{$row}", 'Target per Triwulan (Pagu/4)');
        $this->setCellValue($sheet, "H{$row}", (float) $plan->pagu);
        for ($quarter = 1; $quarter <= 4; $quarter++) {
            $this->setCellValue($sheet, $this->col(20 + $quarter).$row, $plan->quarterTarget());
        }
        $this->borderRow($sheet, $row, self::LAST_COLUMN);
        $this->moneyFormatRow($sheet, $row);
        $row++;

        $this->setCellValue($sheet, "D{$row}", 'Selisih (Jumlah − Target)');
        foreach (array_merge([8], [21, 22, 23, 24]) as $column) {
            $letter = $this->col($column);
            $this->setFormula($sheet, $letter.$row, "={$letter}{$totalRow}-{$letter}{$targetRow}");
        }
        $this->borderRow($sheet, $row, self::LAST_COLUMN);
        $this->moneyFormatRow($sheet, $row);
        $row += 2;

        $row = $this->juknisBlock($sheet, $plan, $row, (string) $paguCell, $componentCells);
        $row += 2;
        $row = $this->signatureBlock($sheet, $school, $profile, $row);

        $sheet->getStyle('D1:D'.max(1, $row - 1))->getAlignment()->setWrapText(true);
        $sheet->getPageSetup()->setPrintArea('A1:'.$lastLetter.$row);
        $footTag = str_replace('&', '&&', 'Rencana RKAS '.$year.' - NPSN : '.(string) ($school->npsn ?? '').', '.(string) ($school->name ?? ''));
        $sheet->getHeaderFooter()->setOddFooter('&L&8 '.$footTag.'&R&8 Halaman &P dari &N');
    }

    private function inputArkasSheet(Worksheet $sheet, RkasPlan $plan): void
    {
        $sheet->setTitle('Input ARKAS');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4);
        $sheet->getPageSetup()->setFitToWidth(1);
        $sheet->getPageSetup()->setFitToHeight(0);
        $sheet->getPageSetup()->setFitToPage(true);

        foreach (['A' => 30, 'B' => 30, 'C' => 34, 'D' => 20, 'E' => 44, 'F' => 12, 'G' => 10, 'H' => 14, 'I' => 16, 'J' => 12, 'K' => 12] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $headers = ['Program', 'Sub Program', 'Kegiatan', 'Kode Rekening', 'Uraian', 'Volume', 'Satuan', 'Harga Satuan', 'Jumlah', 'Bulan', 'Triwulan'];
        foreach ($headers as $index => $header) {
            $this->setCellValue($sheet, $this->col($index + 1).'1', $header);
        }
        $this->headerRow($sheet, 1, 11);
        $sheet->setAutoFilter('A1:K1');
        $sheet->freezePane('A2');

        $row = 2;
        foreach ($plan->items as $item) {
            for ($month = 1; $month <= 12; $month++) {
                $volume = $item->monthVolume($month);
                if ($volume <= 0) {
                    continue;
                }
                $this->setCellValue($sheet, "A{$row}", $this->codeName((string) $item->program_code, (string) $item->program_name));
                $this->setCellValue($sheet, "B{$row}", $this->codeName((string) $item->sub_program_code, (string) $item->sub_program_name));
                $this->setCellValue($sheet, "C{$row}", $this->codeName((string) $item->activity_code, (string) $item->activity_name));
                $this->setCellValue($sheet, "D{$row}", (string) $item->account_code);
                $this->setCellValue($sheet, "E{$row}", (string) $item->description);
                $this->setCellValue($sheet, "F{$row}", $volume);
                $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('#,##0.##');
                $this->setCellValue($sheet, "G{$row}", (string) $item->unit);
                $this->setCellValue($sheet, "H{$row}", (float) $item->unit_price);
                $sheet->getStyle("H{$row}")->getNumberFormat()->setFormatCode('#,##0');
                $this->setFormula($sheet, "I{$row}", "=F{$row}*H{$row}");
                $sheet->getStyle("I{$row}")->getNumberFormat()->setFormatCode('#,##0');
                $this->setCellValue($sheet, "J{$row}", RkasReportService::MONTH_NAMES[$month - 1]);
                $this->setCellValue($sheet, "K{$row}", 'Triwulan '.(int) ceil($month / 3));
                $this->borderRow($sheet, $row, 11);
                $row++;
            }
        }

        $sheet->getStyle('E1:E'.max(1, $row - 1))->getAlignment()->setWrapText(true);
    }

    private function itemRow(Worksheet $sheet, int $row, int $number, RkasPlanItem $item): void
    {
        $this->setCellValue($sheet, "A{$row}", $number);
        $this->setCellValue($sheet, "B{$row}", (string) $item->account_code);
        $this->setCellValue($sheet, "C{$row}", (string) $item->activity_code);
        $this->setCellValue($sheet, "D{$row}", (string) $item->description);

        $totalVolume = 0.0;
        for ($month = 1; $month <= 12; $month++) {
            $totalVolume += $item->monthVolume($month);
            $this->setCellValue($sheet, $this->col(8 + $month).$row, $item->monthAmount($month));
        }
        $this->setCellValue($sheet, "E{$row}", $totalVolume);
        $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('#,##0.##');
        $this->setCellValue($sheet, "F{$row}", (string) $item->unit);
        $this->setCellValue($sheet, "G{$row}", (float) $item->unit_price);

        for ($quarter = 1; $quarter <= 4; $quarter++) {
            $firstMonth = ($quarter - 1) * 3 + 1;
            $cells = [];
            for ($offset = 0; $offset < 3; $offset++) {
                $cells[] = $this->col(8 + $firstMonth + $offset).$row;
            }
            $this->setFormula($sheet, $this->col(20 + $quarter).$row, '='.implode('+', $cells));
        }
        $this->setFormula($sheet, "H{$row}", "=U{$row}+V{$row}+W{$row}+X{$row}");

        $this->moneyFormatRow($sheet, $row);
        $this->borderRow($sheet, $row, self::LAST_COLUMN);
    }

    private function groupRow(Worksheet $sheet, int $row, string $code, string $name, string $level): void
    {
        $this->setCellValue($sheet, "C{$row}", $code);
        $this->setCellValue($sheet, "D{$row}", $name);
        $sheet->getStyle('A'.$row.':'.$this->col(self::LAST_COLUMN).$row)->getFont()->setBold(true);
        $fill = match ($level) {
            'program' => 'F8D7DA',
            'subprogram' => 'D4EDDA',
            default => 'FFF3CD',
        };
        $sheet->getStyle('A'.$row.':'.$this->col(self::LAST_COLUMN).$row)->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fill);
        $this->borderRow($sheet, $row, self::LAST_COLUMN);
    }

    /**
     * Isi kolom uang satu baris dengan rumus penjumlahan sel
     * baris-baris sumber (subtotal kelompok / total keseluruhan).
     *
     * @param  array<int, int>  $sourceRows
     */
    private function sumIntoRow(Worksheet $sheet, int $row, array $sourceRows): void
    {
        foreach (self::MONEY_COLUMNS as $column) {
            $letter = $this->col($column);
            if ($sourceRows === []) {
                $this->setCellValue($sheet, $letter.$row, 0);

                continue;
            }
            $cells = array_map(fn (int $sourceRow): string => $letter.$sourceRow, $sourceRows);
            $this->setFormula($sheet, $letter.$row, '='.implode('+', $cells));
        }
        $this->moneyFormatRow($sheet, $row);
    }

    private function totalRowStyle(Worksheet $sheet, int $row): void
    {
        $sheet->getStyle('A'.$row.':'.$this->col(self::LAST_COLUMN).$row)->getFont()->setBold(true);
        $sheet->getStyle('A'.$row.':'.$this->col(self::LAST_COLUMN).$row)->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E3E5');
        $this->borderRow($sheet, $row, self::LAST_COLUMN);
    }

    /**
     * Blok ringkasan juknis: jumlah per komponen sebagai rumus
     * atas sel Jumlah item berkomponen itu, persentase sebagai
     * rumus terhadap sel pagu, status dari ringkasan mapper.
     *
     * @param  array<string, array<int, string>>  $componentCells
     */
    private function juknisBlock(Worksheet $sheet, RkasPlan $plan, int $row, string $paguCell, array $componentCells): int
    {
        $summary = $this->juknis->summary($plan);

        $this->setCellValue($sheet, "A{$row}", 'Ringkasan Juknis');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;
        foreach (['A' => 'Komponen', 'B' => 'Jumlah', 'C' => 'Persentase', 'D' => 'Batas', 'E' => 'Status'] as $column => $label) {
            $this->setCellValue($sheet, $column.$row, $label);
        }
        $sheet->getStyle("A{$row}:E{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:E{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $this->borderRow($sheet, $row, 5);
        $row++;

        foreach ($summary['components'] as $component => $componentRow) {
            $this->setCellValue($sheet, "A{$row}", $componentRow['label']);
            $cells = $componentCells[$component] ?? [];
            if ($cells === []) {
                $this->setCellValue($sheet, "B{$row}", 0);
            } else {
                $this->setFormula($sheet, "B{$row}", '='.implode('+', $cells));
            }
            $sheet->getStyle("B{$row}")->getNumberFormat()->setFormatCode('#,##0');
            $this->setFormula($sheet, "C{$row}", "=IF({$paguCell}=0,0,B{$row}/{$paguCell})");
            $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode('0.00%');
            $limit = rtrim(rtrim(number_format((float) $componentRow['limit'], 2, ',', '.'), '0'), ',');
            $this->setCellValue($sheet, "D{$row}", ($componentRow['direction'] === 'min' ? 'min ' : 'maks ').$limit.'%');
            $this->setCellValue($sheet, "E{$row}", $componentRow['violated']
                ? ($componentRow['direction'] === 'min' ? 'Di bawah batas — finalisasi terblokir' : 'Melebihi batas — finalisasi terblokir')
                : 'Sesuai');
            $this->borderRow($sheet, $row, 5);
            $row++;
        }

        $this->setCellValue($sheet, "A{$row}", 'Di luar tiga komponen');
        $cells = $componentCells[''] ?? [];
        if ($cells === []) {
            $this->setCellValue($sheet, "B{$row}", 0);
        } else {
            $this->setFormula($sheet, "B{$row}", '='.implode('+', $cells));
        }
        $sheet->getStyle("B{$row}")->getNumberFormat()->setFormatCode('#,##0');
        $this->setFormula($sheet, "C{$row}", "=IF({$paguCell}=0,0,B{$row}/{$paguCell})");
        $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode('0.00%');
        $this->setCellValue($sheet, "D{$row}", '-');
        $this->setCellValue($sheet, "E{$row}", 'Tidak dihitung ke batas mana pun');
        $this->borderRow($sheet, $row, 5);
        $row++;

        $this->setCellValue($sheet, "A{$row}", $summary['passes']
            ? 'Juknis lulus: ketiga komponen dalam batas.'
            : 'Juknis dilanggar: '.implode(' ', $summary['violations']).' Rencana tidak dapat difinalkan selama pelanggaran ini ada.');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;

        return $row;
    }

    private function signatureBlock(Worksheet $sheet, School $school, ?object $profile, int $row): int
    {
        $lastLetter = $this->col(self::LAST_COLUMN);
        $third = (int) floor(self::LAST_COLUMN / 3);
        $treasurerStart = self::LAST_COLUMN - 2;

        $place = trim((string) ($school->district ?? ''));
        $placeDate = ($place !== '' ? $place.', ' : '').now()->translatedFormat('d F Y');
        $sheet->mergeCells($this->col($treasurerStart).$row.':'.$lastLetter.$row);
        $this->setCellValue($sheet, $this->col($treasurerStart).$row, $placeDate);
        $sheet->getStyle($this->col($treasurerStart).$row.':'.$lastLetter.$row)
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $row++;
        $this->setCellValue($sheet, 'A'.$row, 'Komite Sekolah');
        $this->setCellValue($sheet, $this->col($third).$row, 'Kepala Sekolah');
        $this->setCellValue($sheet, $this->col($treasurerStart).$row, 'Bendahara Sekolah');
        $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getFont()->setBold(true);
        $row += 10;

        $committeeStart = 1;
        $principalStart = $third;
        $this->setCellValue($sheet, $this->col($committeeStart).$row, (string) ($profile->committee_name ?? ''));
        $this->setCellValue($sheet, $this->col($principalStart).$row, (string) ($profile->principal_name ?? ''));
        $this->setCellValue($sheet, $this->col($treasurerStart).$row, (string) ($profile->treasurer_name ?? ''));
        foreach ([
            [$committeeStart, $principalStart - 1],
            [$principalStart, $treasurerStart - 1],
            [$treasurerStart, self::LAST_COLUMN],
        ] as [$start, $end]) {
            $lineEnd = (int) floor(($start + $end) / 2);
            $sheet->getStyle($this->col($start).$row.':'.$this->col($lineEnd).$row)
                ->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);
        }
        $this->addSignatureDrawing($sheet, (string) ($profile->committee_signature_path ?? ''), $this->col($committeeStart), $row - 5, 'Komite');
        $this->addSignatureDrawing($sheet, (string) ($profile->principal_signature_path ?? ''), $this->col($principalStart), $row - 5, 'Kepala Sekolah');
        $this->addSignatureDrawing($sheet, (string) ($profile->treasurer_signature_path ?? ''), $this->col($treasurerStart), $row - 5, 'Bendahara');
        $sheet->getStyle("A{$row}:{$lastLetter}{$row}")->getFont()->setBold(true);
        $row++;
        if (trim((string) ($profile->principal_nip ?? '')) !== '') {
            $this->setCellValue($sheet, $this->col($principalStart).$row, 'NIP: '.$profile->principal_nip);
        }
        if (trim((string) ($profile->treasurer_nip ?? '')) !== '') {
            $this->setCellValue($sheet, $this->col($treasurerStart).$row, 'NIP: '.$profile->treasurer_nip);
        }

        return $row;
    }

    /**
     * Pohon Program → Sub Program → Kegiatan → item dari
     * snapshot hierarki pada baris rencana (pola editor).
     *
     * @return array<int, array{code:string, name:string, subs:array<int, array{code:string, name:string, activities:array<int, array{code:string, name:string, items:array<int, RkasPlanItem>}>}>}>
     */
    private function buildTree(RkasPlan $plan): array
    {
        $tree = [];
        foreach ($plan->items as $item) {
            $programCode = (string) $item->program_code;
            $subCode = (string) $item->sub_program_code;
            $activityCode = (string) $item->activity_code;

            if (! isset($tree[$programCode])) {
                $tree[$programCode] = ['code' => $programCode, 'name' => (string) $item->program_name, 'subs' => []];
            }
            if (! isset($tree[$programCode]['subs'][$subCode])) {
                $tree[$programCode]['subs'][$subCode] = ['code' => $subCode, 'name' => (string) $item->sub_program_name, 'activities' => []];
            }
            if (! isset($tree[$programCode]['subs'][$subCode]['activities'][$activityCode])) {
                $tree[$programCode]['subs'][$subCode]['activities'][$activityCode] = ['code' => $activityCode, 'name' => (string) $item->activity_name, 'items' => []];
            }
            $tree[$programCode]['subs'][$subCode]['activities'][$activityCode]['items'][] = $item;
        }

        foreach ($tree as &$program) {
            foreach ($program['subs'] as &$sub) {
                $sub['activities'] = array_values($sub['activities']);
            }
            $program['subs'] = array_values($program['subs']);
        }

        return array_values($tree);
    }

    private function codeName(string $code, string $name): string
    {
        $code = trim($code);
        $name = trim($name);

        return $code !== '' && $name !== '' ? $code.' — '.$name : ($code !== '' ? $code : $name);
    }

    /**
     * Sisipkan gambar kop surat sekolah (pengaturan) selebar
     * seluruh kolom pada baris 1, pola
     * RpdDisbursementExcelService::insertLetterhead.
     * Mengembalikan false bila sekolah belum mengunggah kop
     * atau gambar tidak terbaca — ekspor tetap berjalan.
     */
    private function insertLetterhead(Worksheet $sheet, School $school): bool
    {
        $relativePath = $school->letterhead_path ?? null;
        $disk = Storage::disk('local');
        if (blank($relativePath) || ! $disk->exists($relativePath)) {
            return false;
        }
        $path = $disk->path($relativePath);
        $dimensions = @getimagesize($path);
        if (! is_array($dimensions) || ($dimensions[0] ?? 0) < 1 || ($dimensions[1] ?? 0) < 1) {
            return false;
        }

        $defaultFont = $sheet->getParent()->getDefaultStyle()->getFont();
        $targetWidth = 0;
        for ($column = 1; $column <= self::LAST_COLUMN; $column++) {
            $letter = Coordinate::stringFromColumnIndex($column);
            $columnWidth = $sheet->getColumnDimension($letter)->getWidth();
            $targetWidth += SharedDrawing::cellDimensionToPixels($columnWidth > 0 ? $columnWidth : 8.43, $defaultFont);
        }
        $targetWidth = max(1, $targetWidth - 4);
        $targetHeight = max(1, (int) round($targetWidth * $dimensions[1] / $dimensions[0]));

        $drawing = new Drawing;
        $drawing->setPath($path);
        $drawing->setWidth($targetWidth);
        $drawing->setResizeProportional(true);
        $drawing->setCoordinates('A1');
        $drawing->setOffsetX(0);
        $drawing->setOffsetY(0);
        $drawing->setWorksheet($sheet);

        $sheet->getRowDimension(1)->setRowHeight(SharedDrawing::pixelsToPoints($targetHeight) + 4);

        return true;
    }

    private function addSignatureDrawing(Worksheet $sheet, string $path, string $coordinate, int $row, string $name): void
    {
        $disk = Storage::disk('local');
        if (trim($path) === '' || ! $disk->exists($path)) {
            return;
        }

        try {
            $drawing = new Drawing;
            $drawing->setName('Tanda tangan '.$name);
            $drawing->setDescription('Tanda tangan '.$name);
            $drawing->setPath($disk->path($path));
            $drawing->setHeight(45);
            $drawing->setCoordinates($coordinate.$row);
            $drawing->setWorksheet($sheet);
        } catch (\Throwable) {
            // File tanda tangan opsional; ekspor tetap dibuat tanpa gambar.
        }
    }

    private function configureColumnWidths(Worksheet $sheet): void
    {
        $widths = [7, 18, 14, 38, 10, 9, 13, 15];
        for ($month = 0; $month < 12; $month++) {
            $widths[] = 11;
        }
        array_push($widths, 13, 13, 13, 13);

        foreach ($widths as $index => $width) {
            $sheet->getColumnDimension($this->col($index + 1))->setAutoSize(false)->setWidth($width);
        }
    }

    private function moneyFormatRow(Worksheet $sheet, int $row): void
    {
        foreach (self::MONEY_COLUMNS as $column) {
            $sheet->getStyle($this->col($column).$row)->getNumberFormat()->setFormatCode('#,##0');
        }
        $sheet->getStyle('G'.$row)->getNumberFormat()->setFormatCode('#,##0');
    }

    private function headerRow(Worksheet $sheet, int $row, int $cols): void
    {
        $sheet->getStyle('A'.$row.':'.$this->col($cols).$row)->getFont()->setBold(true);
        $sheet->getStyle('A'.$row.':'.$this->col($cols).$row)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);
        $this->borderRow($sheet, $row, $cols);
    }

    private function borderRow(Worksheet $sheet, int $row, int $cols): void
    {
        $sheet->getStyle('A'.$row.':'.$this->col($cols).$row)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    }

    private function col(int $index): string
    {
        $letters = '';
        while ($index > 0) {
            $index--;
            $letters = chr(65 + ($index % 26)).$letters;
            $index = intdiv($index, 26);
        }

        return $letters;
    }

    private function setCellValue(object $sheet, string $coordinate, mixed $value): void
    {
        if (is_string($value)) {
            $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);

            return;
        }

        $sheet->setCellValue($coordinate, $value);
    }

    private function setFormula(object $sheet, string $coordinate, string $formula): void
    {
        $sheet->setCellValue($coordinate, $formula);
    }
}
