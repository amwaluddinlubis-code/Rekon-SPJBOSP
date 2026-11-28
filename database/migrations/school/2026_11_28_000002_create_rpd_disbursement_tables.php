<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dokumen RPD Pengajuan Pencairan (format dinas "Rincian
     * Penggunaan Dana"): disusun operator dengan MEMILIH item dari
     * RPD per triwulan (rencana RKAS per bulan pada cermin ARKAS)
     * yang masih bersisa — belum terealisasi di BKU dan belum
     * diajukan pada dokumen RPD lain — dengan jumlah penarikan
     * yang dapat disesuaikan (pola Rencana Belanja).
     *
     * - rpd_documents: kepala dokumen per (tahun anggaran, sumber
     *   dana) konteks aktif; kebutuhan RKAS per bulan dibekukan
     *   saat dokumen dibuat (dapat disegarkan dari cermin).
     * - rpd_items: item terpilih; plan_amount/realized_amount
     *   adalah snapshot saat item ditambahkan, requested_amount
     *   jumlah custom pengajuan, recipient_* kolom isian oranye
     *   pada format dinas (nomor VA/rekening + nama rekening
     *   penerima).
     * - rpd_recipients: ingatan penerima agar nomor rekening
     *   penerima yang sama terisi otomatis pada pengajuan
     *   berikutnya.
     */
    public function up(): void
    {
        Schema::connection('school')->create('rpd_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('fiscal_year_id');
            $table->unsignedBigInteger('fund_source_id')->nullable();
            $table->string('quarter_label', 40);
            $table->unsignedTinyInteger('start_month');
            $table->decimal('need_month_1', 15, 2)->default(0);
            $table->decimal('need_month_2', 15, 2)->default(0);
            $table->decimal('need_month_3', 15, 2)->default(0);
            $table->string('sign_place')->nullable();
            $table->date('sign_date')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['fiscal_year_id', 'fund_source_id']);
        });

        Schema::connection('school')->create('rpd_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rpd_document_id')->constrained('rpd_documents')->cascadeOnDelete();
            $table->string('source_rapbs_id', 80);
            $table->string('account_code', 40)->default('');
            $table->string('account_name')->default('');
            $table->string('description');
            $table->string('category_key', 30);
            $table->decimal('plan_amount', 15, 2)->default(0);
            $table->decimal('realized_amount', 15, 2)->default(0);
            $table->decimal('requested_amount', 15, 2)->default(0);
            $table->string('payment_type', 10)->default('non_tunai');
            $table->string('recipient_account_number', 80)->nullable();
            $table->string('recipient_account_name')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index('source_rapbs_id');
        });

        Schema::connection('school')->create('rpd_recipients', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('account_number', 80);
            $table->timestamps();

            $table->unique('name');
        });
    }

    public function down(): void
    {
        Schema::connection('school')->dropIfExists('rpd_items');
        Schema::connection('school')->dropIfExists('rpd_recipients');
        Schema::connection('school')->dropIfExists('rpd_documents');
    }
};
