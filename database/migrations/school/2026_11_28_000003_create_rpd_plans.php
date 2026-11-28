<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rombak susun RPD Pengajuan menjadi pola Rencana Belanja
     * (keputusan pengguna 2026-11-28): yang tersimpan dan tercetak
     * adalah BARIS RENCANA BELANJA (rpd_plans) — rincian belanja
     * diisi manual karena satu pembelian dapat menggabungkan
     * beberapa item anggaran — sedangkan rpd_items menjadi rincian
     * alokasi item anggaran di balik satu baris rencana, lengkap
     * dengan harga satuan dan jumlah rencana (volume) agar total
     * baris = kalkulasi item terpilih.
     *
     * Kolom kategori/cara bayar/penerima pada rpd_items dari
     * migrasi sebelumnya tidak lagi dipakai (yang berlaku kini di
     * rpd_plans); kolomnya dibiarkan agar migrasi tetap reversibel
     * dan data lama tidak hilang.
     */
    public function up(): void
    {
        Schema::connection('school')->create('rpd_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rpd_document_id')->constrained('rpd_documents')->cascadeOnDelete();
            $table->string('description');
            $table->string('category_key', 30);
            $table->string('payment_type', 10)->default('non_tunai');
            $table->string('recipient_account_number', 80)->nullable();
            $table->string('recipient_account_name')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::connection('school')->table('rpd_items', function (Blueprint $table): void {
            $table->foreignId('rpd_plan_id')->nullable()->after('rpd_document_id')->constrained('rpd_plans')->cascadeOnDelete();
            $table->decimal('volume', 15, 2)->default(0)->after('realized_amount');
            $table->string('unit', 40)->nullable()->after('volume');
            $table->decimal('unit_price', 15, 2)->default(0)->after('unit');
            $table->index('rpd_plan_id');
        });
    }

    public function down(): void
    {
        Schema::connection('school')->table('rpd_items', function (Blueprint $table): void {
            $table->dropForeign(['rpd_plan_id']);
            $table->dropIndex(['rpd_plan_id']);
            $table->dropColumn(['rpd_plan_id', 'volume', 'unit', 'unit_price']);
        });

        Schema::connection('school')->dropIfExists('rpd_plans');
    }
};
