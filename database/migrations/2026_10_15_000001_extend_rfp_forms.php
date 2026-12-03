<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->string('liaison_officer')->nullable();
            $table->string('payment_channel')->nullable();
            $table->json('rate_snapshot')->nullable();
            $table->string('prepared_by')->nullable();
            $table->string('checked_by')->nullable();
            $table->string('requesting_approver')->nullable();
            $table->string('finance_approver')->nullable();
            $table->string('source_reference')->nullable();
        });

        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->unsignedBigInteger('lto_record_id')->nullable()->change();
            $table->string('account_number', 80)->nullable();
        });

        Schema::create('payment_request_sequences', function (Blueprint $table) {
            $table->string('scope', 160)->primary();
            $table->unsignedInteger('value')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_request_sequences');
        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropColumn('account_number');
        });
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropColumn(['liaison_officer', 'payment_channel', 'rate_snapshot', 'prepared_by',
                'checked_by', 'requesting_approver', 'finance_approver', 'source_reference']);
        });
        // Keep nullable record links: imported account rows have no vehicle record.
    }
};
