<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_transmittals', function (Blueprint $table) {
            $table->string('bank_receipt_disk')->nullable()->after('transmitted_at');
            $table->string('bank_receipt_path')->nullable()->after('bank_receipt_disk');
            $table->string('bank_receipt_original_name')->nullable()->after('bank_receipt_path');
            $table->string('bank_receipt_mime_type')->nullable()->after('bank_receipt_original_name');
            $table->unsignedBigInteger('bank_receipt_size')->nullable()->after('bank_receipt_mime_type');
            $table->foreignId('bank_receipt_uploaded_by')->nullable()->after('bank_receipt_size')->constrained('users')->nullOnDelete();
            $table->timestamp('bank_receipt_uploaded_at')->nullable()->after('bank_receipt_uploaded_by');
        });
    }

    public function down(): void
    {
        Schema::table('customer_transmittals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_receipt_uploaded_by');
            $table->dropColumn([
                'bank_receipt_disk',
                'bank_receipt_path',
                'bank_receipt_original_name',
                'bank_receipt_mime_type',
                'bank_receipt_size',
                'bank_receipt_uploaded_at',
            ]);
        });
    }
};
