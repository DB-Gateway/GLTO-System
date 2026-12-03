<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->string('rfp_number')->unique(); // e.g. RFP-2026-03-0001
            $table->string('request_type')->default('LTO Registration Fees'); // LTO Registration Fees, LTO Fees - Short Payment
            $table->string('from_region')->default('NCR'); // NCR, SOUTH LUZON, NORTH LUZON, etc. (revised from Sales Dept)
            $table->string('brand')->nullable();
            $table->string('request_series_code')->nullable(); // month, batch, year on request series code
            $table->string('batch_no')->nullable();
            $table->string('payment_mode')->default('Check'); // Check, Petty Cash
            $table->string('check_pay_to')->default('NCR'); // Payees are the configured LTO areas.
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('amount_in_words')->nullable();
            $table->text('purpose')->nullable();
            $table->string('status')->default('Pending'); // Pending, Approved, Released, Cancelled
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('requested_date')->nullable();
            $table->date('approved_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_request_id')->constrained('payment_requests')->cascadeOnDelete();
            $table->foreignId('lto_record_id')->constrained('lto_records')->cascadeOnDelete();
            $table->string('item_description')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_request_items');
        Schema::dropIfExists('payment_requests');
    }
};
