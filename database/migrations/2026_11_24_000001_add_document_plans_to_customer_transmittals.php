<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_transmittals', function (Blueprint $table) {
            $table->json('document_plan')->nullable();
        });

        Schema::table('lto_records', function (Blueprint $table) {
            $table->foreignId('original_cr_transmittal_id')->nullable()->constrained('customer_transmittals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('original_cr_transmittal_id');
        });

        Schema::table('customer_transmittals', function (Blueprint $table) {
            $table->dropColumn('document_plan');
        });
    }
};
