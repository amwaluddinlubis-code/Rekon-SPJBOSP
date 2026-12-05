<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot persen serapan tahun basis per baris rencana
     * (realisasi BKU ÷ pagu item tahun lalu × 100) saat rekomendasi
     * disalin. Null berarti data serapan tidak tersedia untuk item
     * itu (tidak ada realisasi BELANJA sama sekali pada tahun basis
     * atau pagu item 0) — item tanpa angka tidak diberi penanda.
     * Item dengan 0.00 adalah penanda visual "serapan 0%" agar
     * operator mempertimbangkan membuangnya; tidak otomatis dibuang.
     */
    public function up(): void
    {
        Schema::connection('school')->table('rkas_plan_items', function (Blueprint $table): void {
            $table->decimal('absorption_percent', 5, 2)->nullable()->after('source_unit_price');
        });
    }

    public function down(): void
    {
        Schema::connection('school')->table('rkas_plan_items', function (Blueprint $table): void {
            $table->dropColumn('absorption_percent');
        });
    }
};
