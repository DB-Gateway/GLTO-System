<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
        });

        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->foreignId('registration_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('registration_verified_at')->nullable();
            $table->text('registration_review_notes')->nullable();
            $table->timestamp('registration_correction_requested_at')->nullable();
        });

        Schema::create('vehicle_registration_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_request_item_id')->constrained('payment_request_items')->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('disk', 80);
            $table->string('path', 1024);
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['payment_request_item_id', 'document_type'], 'vehicle_registration_item_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_registration_documents');

        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registration_verified_by');
            $table->dropColumn(['registration_verified_at', 'registration_review_notes', 'registration_correction_requested_at']);
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn('closed_at');
        });
    }
};
