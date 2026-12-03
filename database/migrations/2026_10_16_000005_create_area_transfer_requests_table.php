<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('area_transfer_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lto_record_id')->nullable()->constrained('lto_records')->cascadeOnDelete();
            $table->foreignId('payment_request_id')->nullable()->constrained('payment_requests')->nullOnDelete();
            $table->string('from_area')->index();
            $table->string('to_area')->index();
            $table->string('status')->default('Pending')->index(); // Pending, Accepted, Rejected
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('transfer_notes')->nullable();
            $table->text('response_notes')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
        });

        Schema::table('lto_records', function (Blueprint $table) {
            $table->string('transfer_status')->nullable()->index();
            $table->string('transfer_from_area')->nullable();
            $table->string('transfer_to_area')->nullable();
            $table->timestamp('transferred_at')->nullable();
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->string('transfer_status')->nullable()->index();
            $table->string('transfer_from_area')->nullable();
            $table->string('transfer_to_area')->nullable();
            $table->timestamp('transferred_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('area_transfer_requests');

        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropColumn(['transfer_status', 'transfer_from_area', 'transfer_to_area', 'transferred_at']);
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropColumn(['transfer_status', 'transfer_from_area', 'transfer_to_area', 'transferred_at']);
        });
    }
};
