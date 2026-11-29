<?php

namespace App\Services;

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
 * Ekspor xlsx dokumen RPD Pengajuan meniru tata letak format
 * dinas (satu sheet): total kategori, rekap, dan Tunai/Non Tunai
 * ditulis sebagai RUMUS Excel seperti berkas aslinya, dan kolom
 * Nomor VA/Rekening + Nama Rekening Penerima pada baris rincian
 * diberi isian oranye FFC000 — penanda kolom input pada format
 * dinas — agar softcopy yang dibawa ke dinas dikenali persis.
 */
class RpdDisbursementExcelService
{
    /**
     * @param  array<string,mixed>  $payload  Keluaran documentPayload() controller RPD.
     */
    public function export(array $payload): string
    {
        $document = $payload['document'];
        $school = $payload['school'];
        $profile = $payload['profile'];
        $year = $payload['year'];
        $recap = $payload['recap'];
        $categories = $payload['categories'];
        $monthNames = $payload['monthNames'];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('RPD');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4);

        foreach (['A' => 5, 'B' => 17, 'C' => 10, 'D' => 44, 'E' => 24, 'F' => 28, 'G' => 16, 'H' => 12] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        // Kop surat sekolah (pengaturan) menempati baris 1; seluruh
        // isi di bawahnya bergeser satu baris. Tanpa kop, tata
        // letak persis seperti sebelumnya. Semua rumus di bawah
        // diturunkan dari $headerRow/$row sehingga ikut bergeser.
        $kopOffset = $this->insertLetterhead($sheet, $school) ? 1 : 0;

        $sheet->mergeCells('A'.(1 + $kopOffset).':H'.(1 + $kopOffset));
        $sheet->setCellValue('A'.(1 + $kopOffset), 'FORMAT RINCIAN PENGGUNAAN DANA (RPD) DANA BOS');
        $sheet->getStyle('A'.(1 + $kopOffset))->getFont()->setBold(true)->setSize(13);
        $sheet->getStyle('A'.(1 + $kopOffset))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->mergeCells('A'.(2 + $kopOffset).':H'.(2 + $kopOffset));
        $sheet->setCellValue('A'.(2 + $kopOffset), 'TRIWULAN '.$document->quarter_label);
        $sheet->mergeCells('A'.(3 + $kopOffset).':H'.(3 + $kopOffset));
        $sheet->setCellValue('A'.(3 + $kopOffset), 'TAHUN ANGGARAN '.$year->year);
        foreach ([2 + $kopOffset, 3 + $kopOffset] as $titleRow) {
            $sheet->getStyle('A'.$titleRow)->getFont()->setBold(true)->setSize(12);
            $sheet->getStyle('A'.$titleRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        $sheet->setCellValue('A'.(5 + $kopOffset), 'Nama Sekolah');
        $sheet->setCellValue('C'.(5 + $kopOffset), $school->name);
        $sheet->mergeCells('A'.(6 + $kopOffset).':B'.(6 + $kopOffset));
        $sheet->setCellValue('A'.(6 + $kopOffset), 'NPSN');
        $sheet->setCellValue('C'.(6 + $kopOffset), $school->npsn);
        $sheet->setCellValue('A'.(7 + $kopOffset), 'Desa / Kecamatan');
        $sheet->setCellValue('C'.(7 + $kopOffset), trim(($school->desa ?? '').' / '.($school->district ?? ''), ' /'));
        $sheet->setCellValue('A'.(8 + $kopOffset), 'Kabupaten / Provinsi');
        $sheet->setCellValue('C'.(8 + $kopOffset), trim(($school->regency ?? '').' / '.($school->province ?? ''), ' /'));

        $headerRow = 10 + $kopOffset;
        foreach (['A' => 'NO', 'B' => 'Kebutuhan', 'D' => 'Rincian Belanja Kegiatan', 'E' => 'Nomor Virtual Account / Nomor Rekening', 'F' => 'Nama Rekening Penerima', 'G' => 'Jumlah', 'H' => 'Keterangan'] as $column => $label) {
            $sheet->setCellValue($column.$headerRow, $label);
        }
        $sheet->mergeCells('B'.$headerRow.':C'.$headerRow);
        $sheet->getStyle('A'.$headerRow.':H'.$headerRow)->getFont()->setBold(true);
        $sheet->getStyle('A'.$headerRow.':H'.$headerRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

        $months = $document->months();
        $needs = $document->monthNeeds();
        $row = $headerRow;
        foreach ($months as $i => $month) {
            $row++;
            $sheet->setCellValue('A'.$row, $i + 1);
            $sheet->mergeCells('B'.$row.':C'.$row);
            $sheet->setCellValue('B'.$row, 'RKAS Bulan '.$monthNames[$month - 1].' '.$year->year);
            $sheet->setCellValue('G'.$row, $needs[$i]);
        }
        $firstMonthRow = $headerRow + 1;
        $row++;
        $totalNeedsRow = $row;
        $sheet->mergeCells('B'.$row.':C'.$row);
        $sheet->setCellValue('B'.$row, 'TOTAL');
        $sheet->setCellValue('G'.$row, '=SUM(G'.$firstMonthRow.':G'.($row - 1).')');
        $sheet->getStyle('A'.$row.':H'.$row)->getFont()->setBold(true);

        $row++;
        foreach ($months as $month) {
            $row++;
            $sheet->mergeCells('B'.$row.':C'.$row);
            $sheet->setCellValue('B'.$row, 'Lampiran Kebutuhan Bulan '.$monthNames[$month - 1].' :');
            $sheet->getStyle('B'.$row)->getFont()->setBold(true);
        }

        $paymentLabel = fn (string $type): string => $type === 'tunai' ? 'Tunai' : 'Non Tunai';
        $categoryRows = [];
        $cashCells = [];
        $nonCashCells = [];

        foreach ($categories as $key => $category) {
            $group = $recap['categories'][$key];
            $row++;
            $categoryRows[$key] = $row;
            // Nomor kategori ("1.1" dst) WAJIB tipe teks: sebagai angka,
            // Excel menampilkannya berubah menjadi koma ("1,1").
            $sheet->setCellValueExplicit('A'.$row, $category['no'], DataType::TYPE_STRING);
            $sheet->mergeCells('B'.$row.':C'.$row);
            $sheet->setCellValue('B'.$row, $category['name']);
            $sheet->setCellValue('D'.$row, $category['sub']);
            $sheet->getStyle('A'.$row.':H'.$row)->getFont()->setBold(true);
            $types = collect($group['plans'])->pluck('payment_type')->unique();
            if ($types->count() === 1) {
                $sheet->setCellValue('H'.$row, $paymentLabel($types->first()));
            }
            $firstDetailRow = $row + 1;
            foreach ($group['plans'] as $plan) {
                $row++;
                $sheet->setCellValue('D'.$row, $plan->description);
                $sheet->setCellValue('E'.$row, $plan->recipient_account_number);
                $sheet->setCellValue('F'.$row, $plan->recipient_account_name);
                $sheet->getStyle('E'.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFC000');
                $sheet->getStyle('F'.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFC000');
                $sheet->setCellValue('G'.$row, (float) $plan->amount);
                $sheet->setCellValue('H'.$row, $paymentLabel($plan->payment_type));
                if ($plan->isCash()) {
                    $cashCells[] = 'G'.$row;
                } else {
                    $nonCashCells[] = 'G'.$row;
                }
            }
            if ($group['plans'] === []) {
                $sheet->setCellValue('G'.$categoryRows[$key], 0);
            } else {
                $sheet->setCellValue('G'.$categoryRows[$key], '=SUM(G'.$firstDetailRow.':G'.$row.')');
            }
        }

        $recapRows = [];
        $recapNo = 9;
        foreach ($categories as $key => $category) {
            $row++;
            $recapRows[] = $row;
            $sheet->setCellValueExplicit('A'.$row, '1.'.$recapNo, DataType::TYPE_STRING);
            $recapNo++;
            $sheet->mergeCells('B'.$row.':C'.$row);
            $sheet->setCellValue('B'.$row, $category['rekap']);
            $sheet->setCellValue('G'.$row, '=G'.$categoryRows[$key]);
        }
        $row++;
        $totalRow = $row;
        $sheet->mergeCells('A'.$row.':E'.$row);
        $sheet->setCellValue('A'.$row, 'TOTAL');
        $sheet->setCellValue('G'.$row, '=SUM(G'.$recapRows[0].':G'.$recapRows[count($recapRows) - 1].')');
        $sheet->getStyle('A'.$row.':H'.$row)->getFont()->setBold(true);

        $row++;
        $cashRow = $row;
        $sheet->setCellValueExplicit('A'.$row, '1.17', DataType::TYPE_STRING);
        $sheet->mergeCells('B'.$row.':C'.$row);
        $sheet->setCellValue('B'.$row, 'Tunai');
        $sheet->setCellValue('G'.$row, $cashCells === [] ? 0 : '='.implode('+', $cashCells));
        $row++;
        $nonCashRow = $row;
        $sheet->setCellValueExplicit('A'.$row, '1.18', DataType::TYPE_STRING);
        $sheet->mergeCells('B'.$row.':C'.$row);
        $sheet->setCellValue('B'.$row, 'Non Tunai');
        $sheet->setCellValue('G'.$row, $nonCashCells === [] ? 0 : '='.implode('+', $nonCashCells));
        $row++;
        $grandRow = $row;
        $sheet->mergeCells('B'.$row.':C'.$row);
        $sheet->setCellValue('B'.$row, 'GRAND TOTAL');
        $sheet->setCellValue('G'.$row, '=G'.$cashRow.'+G'.$nonCashRow);
        $sheet->getStyle('A'.$row.':H'.$row)->getFont()->setBold(true);

        // Bingkai + format angka untuk seluruh tabel utama.
        $sheet->getStyle('A'.$headerRow.':H'.$grandRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('G'.$firstMonthRow.':G'.$grandRow)->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle('D'.$headerRow.':D'.$grandRow)->getAlignment()->setWrapText(true);

        // Tanda tangan: kolom tanda tangan dikosongkan (ditandatangani
        // di atas cetakan final); hanya nama + NIP pejabat yang tercetak.
        $row += 2;
        $signDate = $document->sign_date
            ? $document->sign_date->day.' '.$monthNames[$document->sign_date->month - 1].' '.$document->sign_date->year
            : '....................';
        $sheet->setCellValue('F'.$row, ($document->sign_place ?: '').',   '.$signDate);
        $row++;
        $sheet->setCellValue('F'.$row, 'Kepala Sekolah');
        $row += 4;
        $sheet->setCellValue('F'.$row, $profile->principal_name ?? '');
        $sheet->getStyle('F'.$row)->getFont()->setBold(true)->setUnderline(true);
        $row++;
        $sheet->setCellValue('F'.$row, 'NIP.  '.($profile->principal_nip ?? ''));

        $row += 2;
        $sheet->setCellValue('A'.$row, 'catatan :');
        foreach ([
            'di isi sesuai  Bulan Kwintansinya',
            'Persediaan di isi semua dengan Barang Habis Pakai',
            'Total Perjalanan Dinas di isi dengan Nama Orang yang Pergi Perjalanan Dinas',
            'Total Pemeliharaan di isi dengan Kegiatan Pemeliharaan Sekolahnya',
            'Total Koran,Listrik, Air Telepon di isi dengan Tagihan Koran, Listrik, air ',
            'Total Makan dan Minum di isi dengan kegiatan Konsumsi kegiatan',
            'Total Jasa Kantor di isi dengan upah Tukang,  Gaji Honorer, Upah Semprot rumput, dll',
        ] as $note) {
            $row++;
            $sheet->mergeCells('A'.$row.':H'.$row);
            $sheet->setCellValue('A'.$row, $note);
        }

        $row += 2;
        $sheet->setCellValue('C'.$row, 'Ketentuan :');
        foreach ([
            'Harap Membawa Softcopy RPD ini',
            'Persediaan Secara Non Tunai',
            'Perjalanan Dinas Secara Non Tunai',
            'Pemeliharaan Secara diharapkan Non Tunai bisa Juga Tunai',
            'Koran,Listrik, Air Telepon diharapkan Non Tunai bisa Juga Tunai',
            'Makan dan Minum diharapkan Non Tunai bisa Juga Tunai',
            'Jasa Kantor Secara Non Tunai',
        ] as $rule) {
            $row++;
            $sheet->mergeCells('C'.$row.':H'.$row);
            $sheet->setCellValue('C'.$row, $rule);
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'spj-rpd-');
        if ($temporaryPath === false) {
            throw new \RuntimeException('File sementara Excel RPD tidak dapat dibuat.');
        }
        $path = $temporaryPath.'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    /**
     * Sisipkan gambar kop surat sekolah (pengaturan) selebar
     * kolom A:H pada baris 1, pola SpjTemplateService::
     * fillExcelLetterhead. Mengembalikan false bila sekolah
     * belum mengunggah kop atau gambar tidak terbaca — ekspor
     * tetap berjalan tanpa kop.
     */
    private function insertLetterhead(Worksheet $sheet, mixed $school): bool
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
        for ($column = 1; $column <= 8; $column++) {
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
}
