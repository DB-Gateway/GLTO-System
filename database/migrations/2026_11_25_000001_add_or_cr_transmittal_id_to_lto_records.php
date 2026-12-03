<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            if (! Schema::hasColumn('lto_records', 'or_cr_transmittal_id')) {
                $table->foreignId('or_cr_transmittal_id')
                    ->nullable()
                    ->after('customer_transmittal_id')
                    ->constrained('customer_transmittals')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            if (Schema::hasColumn('lto_records', 'or_cr_transmittal_id')) {
                $table->dropConstrainedForeignId('or_cr_transmittal_id');
            }
        });
    }
};
