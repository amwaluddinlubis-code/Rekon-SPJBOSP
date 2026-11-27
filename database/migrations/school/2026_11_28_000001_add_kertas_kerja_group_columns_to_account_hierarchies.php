<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kolom definisi sub-rincian Lembar Kertas Kerja pada bagan akun:
     * baris definisi (group_key terisi) menyimpan induk, kata kunci
     * nama rekening, kode persis/awalan, dan urutan tampil/periksa
     * untuk pengelompokan di bawah 5.1.02.01 dan 5.1.02.02.
     */
    public function up(): void
    {
        Schema::connection('school')->table('account_hierarchies', function (Blueprint $table): void {
            $table->string('group_key', 40)->nullable()->after('level');
            $table->string('parent_code', 30)->nullable()->after('group_key');
            $table->text('match_keywords')->nullable()->after('parent_code');
            $table->text('match_codes')->nullable()->after('match_keywords');
            $table->unsignedTinyInteger('sort_order')->default(0)->after('match_codes');
            $table->unsignedTinyInteger('check_order')->default(0)->after('sort_order');
            $table->index('group_key');
            $table->index('parent_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('school')->table('account_hierarchies', function (Blueprint $table): void {
            $table->dropIndex(['group_key']);
            $table->dropIndex(['parent_code']);
            $table->dropColumn(['group_key', 'parent_code', 'match_keywords', 'match_codes', 'sort_order', 'check_order']);
        });
    }
};
