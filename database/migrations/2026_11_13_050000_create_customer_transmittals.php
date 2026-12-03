<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_transmittals', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('status', 20)->default('Pending');
            $table->foreignId('prepared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('prepared_by_name');
            $table->string('received_by')->nullable();
            $table->unsignedInteger('records_count');
            $table->json('vehicles');
            $table->string('disk')->nullable();
            $table->string('path')->nullable();
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('transmitted_at')->nullable();
            $table->timestamps();
        });

        Schema::table('lto_records', function (Blueprint $table) {
            $table->foreignId('customer_transmittal_id')->nullable()->constrained('customer_transmittals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_transmittal_id');
        });
        Schema::dropIfExists('customer_transmittals');
    }
};
