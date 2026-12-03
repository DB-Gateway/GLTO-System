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
        Schema::create('lto_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('item_no')->nullable()->index();
            $table->string('brand')->index();
            $table->string('branch')->nullable()->index();
            $table->string('region')->nullable()->index();
            $table->date('release_date')->nullable();
            $table->date('docs_received_date')->nullable();
            $table->integer('aging_days')->default(0);
            $table->string('model')->index();
            $table->string('customer')->index();
            $table->string('cs_no')->index();
            $table->string('engine_no')->nullable();
            $table->string('chassis_no')->nullable()->index();

            // Initial Fees Requested
            $table->decimal('lto_fee', 10, 2)->default(0);
            $table->decimal('pnp_fee', 10, 2)->default(0);
            $table->decimal('misc_fee', 10, 2)->default(0);
            $table->decimal('total_fee', 10, 2)->default(0);

            // Series and LTO Registration Tracking
            $table->string('request_series_code')->nullable()->index();
            $table->string('batch_no')->nullable()->index();
            $table->string('lto_code')->nullable();
            $table->string('lto_code_date')->nullable();
            $table->string('lto_or_date')->nullable();
            $table->string('lto_cr_date')->nullable();
            $table->string('mv_file_no')->nullable()->index();
            $table->string('plate_ending_request')->nullable();
            $table->string('plate_assignment')->nullable()->index();
            $table->string('plate_available_date')->nullable();
            $table->decimal('excess', 10, 2)->default(0);
            $table->text('lto_coordinator_feedback')->nullable();

            // Workflow status & processor assignment
            $table->string('status')->default('Released')->index(); // Released, Encoded, Funds Requested, Under Registration, Billing Received, Short Payment Requested, Completed
            $table->string('processor_type')->default('in_house'); // in_house, outsource, lto_region_dept
            $table->string('processor_name')->default('Augusto Ceasar Cruz'); // Augusto Ceasar Cruz, Rehistro PH, LTO SL Department, LTO NL Department, etc.

            // Short payment & fees
            $table->decimal('plate_ending_fee', 10, 2)->default(0);
            $table->decimal('short_payment_amount', 10, 2)->default(0);
            $table->string('short_payment_status')->default('None'); // None, Pending, Approved, Paid
            $table->string('payment_method')->default('Check'); // Check, Petty Cash
            $table->string('check_pay_to')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('remarks')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('lto_records');
    }
};
