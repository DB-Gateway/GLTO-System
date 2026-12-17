<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('short_payment_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('token', 64)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('source_rfp_id')->nullable()->constrained('payment_requests')->nullOnDelete();
            $table->string('brand', 100)->nullable();
            $table->string('branch', 160)->nullable();
            $table->string('region', 100)->nullable();
            $table->string('status', 24)->default('draft')->index();
            $table->json('payload')->nullable();
            $table->timestamp('previewed_at')->nullable();
            $table->foreignId('generated_rfp_id')->nullable()->constrained('payment_requests')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('short_payment_draft_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('short_payment_draft_id')->constrained('short_payment_drafts')->cascadeOnDelete();
            $table->foreignId('lto_record_id')->constrained('lto_records')->cascadeOnDelete();
            $table->unique(['short_payment_draft_id', 'lto_record_id'], 'sp_draft_record_unique');
            $table->index('lto_record_id', 'sp_draft_records_lto_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_payment_draft_records');
        Schema::dropIfExists('short_payment_drafts');
    }
};
