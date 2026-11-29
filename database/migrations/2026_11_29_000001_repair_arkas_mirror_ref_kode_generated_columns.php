<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repair: pastikan kolom generated sx_* pada mirror ref_kode pusat ada.
 *
 * Migrasi 2026_09_19_000002/000003 memasang kolom ini, tetapi pola insiden
 * 2026-09-25 menunjukkan tabel mirror bisa terbentuk ulang (restore
 * cadangan / pembuatan ulang) sesudah migrasi tercatat jalan, sehingga
 * kolom generated hilang dan resolver jatuh ke fallback pindai-penuh
 * per baris (audit performance 2026-11-29). Migrasi ini idempoten:
 * kolom/indeks hanya ditambah bila belum ada, definisi persis keadaan
 * akhir 000003 (payload ref_kode berkunci lowercase).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('arkas_mirror_ref_kode')) {
            return;
        }

        $columns = [
            'sx_id_kode' => fn (Blueprint $table) => $table->string('sx_id_kode', 64)->nullable()->virtualAs("json_extract(payload, '$.id_kode')"),
            'sx_tahun' => fn (Blueprint $table) => $table->integer('sx_tahun')->nullable()->virtualAs("CAST(json_extract(payload, '$.tahun') AS INTEGER)"),
            'sx_id_ref_kode' => fn (Blueprint $table) => $table->string('sx_id_ref_kode', 64)->nullable()->virtualAs("json_extract(payload, '$.id_ref_kode')"),
        ];

        foreach ($columns as $column => $definition) {
            if (! Schema::hasColumn('arkas_mirror_ref_kode', $column)) {
                Schema::table('arkas_mirror_ref_kode', $definition);
            }
        }

        $existingIndexes = DB::table('sqlite_master')
            ->where('type', 'index')
            ->where('tbl_name', 'arkas_mirror_ref_kode')
            ->pluck('name')
            ->all();

        foreach (['sx_id_kode', 'sx_tahun', 'sx_id_ref_kode'] as $column) {
            if (! in_array('arkas_mirror_ref_kode_'.$column.'_index', $existingIndexes, true)) {
                Schema::table('arkas_mirror_ref_kode', function (Blueprint $table) use ($column): void {
                    $table->index($column);
                });
            }
        }
    }

    public function down(): void
    {
        // Repair migration is intentionally irreversible: kolom generated
        // adalah bagian dari skema kanonis mirror ref_kode.
    }
};
