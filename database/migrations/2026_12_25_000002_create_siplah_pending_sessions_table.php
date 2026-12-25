<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('siplah_pending_sessions')) {
            Schema::create('siplah_pending_sessions', function (Blueprint $table): void {
                $table->id();
                $table->string('code_hash', 64)->unique();
                $table->string('claim_token_hash', 64)->unique();
                $table->longText('cookies')->nullable();
                $table->string('account_name')->nullable();
                $table->string('account_email')->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('claimed_at')->nullable();
                $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index('expires_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('siplah_pending_sessions');
    }
};
