<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Perencanaan RKAS tahun berikutnya (draf milik Rekon, sebelum
     * diinput manual ke ARKAS Online). Rencana disimpan per
     * (tahun target, sumber dana) pada database sekolah aktif;
     * tidak menulis ke mirror ARKAS (kontrak readonly tetap).
     *
     * - rkas_plans: kepala rencana; pagu ditetapkan manual dan
     *   wajib habis dibagi 4 (target akumulasi per triwulan sama
     *   rata, ketentuan dinas); status draft/final.
     * - rkas_plan_items: baris rencana dengan snapshot hierarki
     *   Program/Sub Program/Kegiatan + rekening; volume disimpan
     *   per bulan (vol_b01..vol_b12) dalam satu baris meniru
     *   distribusi bulanan ARKAS; kesamaan dinilai dari akumulasi
     *   3 bulan per triwulan.
     */
    public function up(): void
    {
        Schema::connection('school')->create('rkas_plans', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('fiscal_year_id');
            $table->unsignedBigInteger('fund_source_id')->nullable();
            $table->unsignedBigInteger('base_fiscal_year_id')->nullable();
            $table->string('base_revision_id', 80)->nullable();
            $table->decimal('pagu', 15, 2)->default(0);
            $table->decimal('price_increase_percent', 5, 2)->default(0);
            $table->string('status', 10)->default('draft');
            $table->string('title')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->dateTime('finalized_at')->nullable();
            $table->timestamps();

            $table->index(['fiscal_year_id', 'fund_source_id']);
            $table->index('status');
        });

        Schema::connection('school')->create('rkas_plan_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rkas_plan_id')->constrained('rkas_plans')->cascadeOnDelete();
            $table->string('program_code', 40)->default('');
            $table->string('program_name')->default('');
            $table->string('sub_program_code', 40)->default('');
            $table->string('sub_program_name')->default('');
            $table->string('activity_code', 40)->default('');
            $table->string('activity_name')->default('');
            $table->string('account_code', 40)->default('');
            $table->string('account_name')->nullable();
            $table->string('description');
            $table->string('unit', 40)->default('');
            $table->decimal('unit_price', 15, 2)->default(0);
            for ($month = 1; $month <= 12; $month++) {
                $table->decimal(sprintf('vol_b%02d', $month), 15, 2)->default(0);
            }
            $table->string('source', 20)->default('manual');
            $table->string('source_rapbs_id', 80)->nullable();
            $table->decimal('source_unit_price', 15, 2)->nullable();
            $table->boolean('priority_flag')->default(false);
            $table->string('juknis_component', 20)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('account_code');
            $table->index('source_rapbs_id');
        });
    }

    public function down(): void
    {
        Schema::connection('school')->dropIfExists('rkas_plan_items');
        Schema::connection('school')->dropIfExists('rkas_plans');
    }
};
