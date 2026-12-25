<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('siplah_sessions')) {
            Schema::create('siplah_sessions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $table->longText('cookies')->nullable();
                $table->string('status', 20)->default('CONNECTED');
                $table->string('account_name')->nullable();
                $table->string('account_email')->nullable();
                $table->timestamp('connected_at')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->string('last_error', 255)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('siplah_pairing_codes')) {
            Schema::create('siplah_pairing_codes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('code_hash', 64)->unique();
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'consumed_at']);
            });
        }

        if (! Schema::hasTable('siplah_orders')) {
            Schema::create('siplah_orders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('siplah_order_id', 100);
                $table->string('order_no', 180);
                $table->date('order_date')->nullable();
                $table->string('status_key', 60)->nullable();
                $table->string('status_label', 150)->nullable();
                $table->string('merchant_name')->nullable();
                $table->text('merchant_address')->nullable();
                $table->string('merchant_npwp', 64)->nullable();
                $table->string('marketplace_name', 180)->nullable();
                $table->decimal('total_price', 18, 2)->default(0);
                $table->decimal('tax_price', 18, 2)->default(0);
                $table->decimal('shipping_cost', 18, 2)->default(0);
                $table->longText('summary')->nullable();
                $table->longText('detail')->nullable();
                $table->timestamp('detail_synced_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->unsignedBigInteger('linked_transaction_id')->nullable();
                $table->timestamp('linked_at')->nullable();
                $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['school_id', 'siplah_order_id']);
                $table->index(['school_id', 'order_date']);
                $table->index(['school_id', 'status_key']);
                $table->index(['school_id', 'linked_transaction_id']);
            });
        }

        if (! Schema::hasTable('siplah_documents')) {
            Schema::create('siplah_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('order_id')->constrained('siplah_orders')->cascadeOnDelete();
                $table->string('slug', 40);
                $table->string('status', 20)->default('CACHED');
                $table->string('file_path')->nullable();
                $table->string('mime_type', 100)->nullable();
                $table->unsignedBigInteger('file_size')->default(0);
                $table->timestamp('fetched_at')->nullable();
                $table->timestamps();

                $table->unique(['order_id', 'slug']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('siplah_documents');
        Schema::dropIfExists('siplah_orders');
        Schema::dropIfExists('siplah_pairing_codes');
        Schema::dropIfExists('siplah_sessions');
    }
};
