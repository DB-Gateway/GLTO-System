<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cancelled_registration_upload_records', function (Blueprint $table) {
            $table->id();
            $table->string('item_id')->index(); // PaymentRequestItem id or LtoRecord id
            $table->string('vehicle_label')->nullable();
            $table->string('doc_type'); // official_receipt or certificate_of_registration
            $table->string('filename')->nullable();
            $table->json('mismatches')->nullable();
            $table->json('errors')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cancelled_registration_upload_records');
    }
};
