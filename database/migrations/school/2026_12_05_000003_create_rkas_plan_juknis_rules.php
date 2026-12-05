<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Aturan pemetaan rekening → komponen juknis untuk validasi
     * Perencanaan RKAS (Tahap 4): Honor maks 20% (pola kode
     * 5.1.02.02.01.002X), Pemeliharaan Sarpras maks 20%
     * (5.1.02.03.*), Penyediaan Buku bersifat Modal min 20%
     * (5.2.05.XX.XX.XX) — keputusan Wilda 2026-12-05. Aturan
     * disimpan sebagai baris yang dapat diedit tanpa mengubah
     * kode (pola account_hierarchies/KertasKerjaGroupManager);
     * nilai bawaan diisi di sini. Kolom juknis_component pada
     * item yang sudah ada diisi ulang (backfill) agar rencana
     * lama ikut tervalidasi.
     */
    public function up(): void
    {
        Schema::connection('school')->create('rkas_plan_juknis_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('component', 20);
            $table->string('label');
            $table->string('match_type', 10)->default('prefix');
            $table->string('pattern', 40);
            $table->decimal('limit_percent', 5, 2)->default(20);
            $table->string('direction', 3)->default('max');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['component', 'sort_order']);
        });

        $now = now();
        DB::connection('school')->table('rkas_plan_juknis_rules')->insert([
            [
                'component' => 'honor',
                'label' => 'Honor',
                'match_type' => 'prefix',
                'pattern' => '5.1.02.02.01.002',
                'limit_percent' => 20,
                'direction' => 'max',
                'sort_order' => 10,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'component' => 'pemeliharaan',
                'label' => 'Pemeliharaan Sarpras',
                'match_type' => 'prefix',
                'pattern' => '5.1.02.03',
                'limit_percent' => 20,
                'direction' => 'max',
                'sort_order' => 20,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'component' => 'buku_modal',
                'label' => 'Penyediaan Buku (Modal)',
                'match_type' => 'prefix',
                'pattern' => '5.2.05',
                'limit_percent' => 20,
                'direction' => 'min',
                'sort_order' => 30,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        if (Schema::connection('school')->hasTable('rkas_plan_items')) {
            $items = DB::connection('school')->table('rkas_plan_items');
            (clone $items)->where('account_code', 'like', '5.1.02.02.01.002%')
                ->update(['juknis_component' => 'honor']);
            (clone $items)->where('account_code', 'like', '5.1.02.03%')
                ->update(['juknis_component' => 'pemeliharaan']);
            (clone $items)->where('account_code', 'like', '5.2.05%')
                ->update(['juknis_component' => 'buku_modal']);
        }
    }

    public function down(): void
    {
        Schema::connection('school')->dropIfExists('rkas_plan_juknis_rules');
    }
};
