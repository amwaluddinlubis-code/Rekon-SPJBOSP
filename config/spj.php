<?php

return [
    'arkas_bridge_command' => env('SPJ_ARKAS_BRIDGE_COMMAND'),
    'siplah' => [
        // Server-side client resmi SIPLah; cookie sesi tidak pernah dikirim ke browser.
        'api_base' => env('SPJ_SIPLAH_API_BASE', 'https://siplah.tokoladang.co.id/api'),
        'document_base' => env('SPJ_SIPLAH_DOCUMENT_BASE', 'https://api-siplah.tokoladang.co.id'),
        'allowed_document_hosts' => ['api-siplah.tokoladang.co.id'],
        'timeout' => (int) env('SPJ_SIPLAH_TIMEOUT', 20),
        'max_pull_pages' => (int) env('SPJ_SIPLAH_MAX_PULL_PAGES', 10),
        'detail_fill_limit' => (int) env('SPJ_SIPLAH_DETAIL_FILL_LIMIT', 200),
        'detail_fill_delay_ms' => (int) env('SPJ_SIPLAH_DETAIL_FILL_DELAY_MS', 250),
        'detail_fill_budget_seconds' => (int) env('SPJ_SIPLAH_DETAIL_FILL_BUDGET_SECONDS', 18),
        'pairing_ttl_minutes' => (int) env('SPJ_SIPLAH_PAIRING_TTL_MINUTES', 10),
        'pending_ttl_minutes' => (int) env('SPJ_SIPLAH_PENDING_TTL_MINUTES', 10),
        'detail_refresh_minutes' => (int) env('SPJ_SIPLAH_DETAIL_REFRESH_MINUTES', 10),
    ],
    'xlsx_pdf_renderer' => env('SPJ_XLSX_PDF_RENDERER', 'libreoffice'),
    /*
    | Batas waktu eksekusi (detik) untuk endpoint render dokumen berat
    | (preview/unduh PDF & Excel paket). Pipeline PhpSpreadsheet + LibreOffice
    | (timeout proses 120s) lebih lama dari max_execution_time PHP default
    | 30 detik; tanpa pengecualian ini request mati sebelum konversi selesai.
    */
    'document_render_time_limit' => (int) env('SPJ_DOCUMENT_RENDER_TIME_LIMIT', 180),
    'school_mode' => env('SPJ_SCHOOL_MODE', 'single-school'),
    'fiscal_year_mode' => env('SPJ_FISCAL_YEAR_MODE', 'single-year'),
    'backup_retention' => (int) env('SPJ_BACKUP_RETENTION', 30),
    'data_path' => env('SPJ_DATA_PATH', storage_path('app')),
    /*
    | Root folder database sekolah. Bila SPJ_DATA_PATH sudah menunjuk
    | langsung ke folder school-databases* (mis. .../school-databases-arkas-mirror),
    | pakai apa adanya; bila menunjuk parent, append /school-databases.
    */
    'databases_root' => (function (): string {
        $base = rtrim((string) env('SPJ_DATA_PATH', storage_path('app')), '/\\');

        return str_starts_with(strtolower(basename($base)), 'school-databases')
            ? $base
            : $base.DIRECTORY_SEPARATOR.'school-databases';
    })(),
    'database_manager_sensitive_columns' => [
        'password',
        'token',
        'secret',
        'key',
        'credential',
    ],
    /*
    | Lebar kolom (persen, array) untuk laporan cetak Laporan Periode.
    | Kustomisasi cukup dari kunci ini tanpa mengubah Blade; kunci yang tidak
    | diisi memakai nilai default pada partial masing-masing.
    */
    'periodic_report_column_widths' => [
        'rekap_bosp' => [
            'no' => '4%',
            'standar_nasional' => '16%',
            'sub_program' => '8%',
            'jumlah' => '8%',
            'identity' => ['20%', '80%'],
            'meta' => ['25%', '75%'],
        ],
        'bpk_bos' => [
            'meta' => ['30%', '70%'],
            'table' => ['6%', '40%', '12%', '14%', '14%', '14%'],
            'signature' => ['50%', '50%'],
        ],
        'item_recap' => [
            'identity' => ['85%', '15%'],
            'table' => ['8%', '8%', '12%', '7%', '9%', '25%', '6%', '6%', '8%', '11%'],
            'signature' => ['50%', '50%'],
        ],
        'kertas_kerja' => [
            'rincian' => ['11%', '31%', '15%', '15%', '14%', '14%'],
            'tahap' => ['6%', '22%', '12%', '12%', '12%', '12%', '12%', '12%'],
            'tahap_bulan' => ['5%', '15%', '10%', '10%', '10%', '10%', '10%', '10%', '10%', '10%'],
            'signature' => ['50%', '50%'],
        ],
    ],
];
