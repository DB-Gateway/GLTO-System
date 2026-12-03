<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            if (! Schema::hasColumn('lto_records', 'has_original_cr')) {
                $table->boolean('has_original_cr')->default(false)->after('has_physical_plate');
            }
            if (! Schema::hasColumn('lto_records', 'original_cr_confirmed_at')) {
                $table->timestamp('original_cr_confirmed_at')->nullable()->after('has_original_cr');
            }
            if (! Schema::hasColumn('lto_records', 'original_cr_confirmed_by')) {
                $table->foreignId('original_cr_confirmed_by')->nullable()->after('original_cr_confirmed_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('lto_records', 'bank_transmittal_completed_at')) {
                $table->timestamp('bank_transmittal_completed_at')->nullable()->after('physical_plate_transmittal_id');
            }
            if (! Schema::hasColumn('lto_records', 'bank_transmittal_completed_by')) {
                $table->foreignId('bank_transmittal_completed_by')->nullable()->after('bank_transmittal_completed_at')
                    ->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('payment_request_items', function (Blueprint $table) {
            if (! Schema::hasColumn('payment_request_items', 'has_original_cr')) {
                $table->boolean('has_original_cr')->nullable()->after('has_physical_plate');
            }
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_items', function (Blueprint $table) {
            if (Schema::hasColumn('payment_request_items', 'has_original_cr')) {
                $table->dropColumn('has_original_cr');
            }
        });

        Schema::table('lto_records', function (Blueprint $table) {
            if (Schema::hasColumn('lto_records', 'bank_transmittal_completed_by')) {
                $table->dropConstrainedForeignId('bank_transmittal_completed_by');
            }
            if (Schema::hasColumn('lto_records', 'bank_transmittal_completed_at')) {
                $table->dropColumn('bank_transmittal_completed_at');
            }
            if (Schema::hasColumn('lto_records', 'original_cr_confirmed_by')) {
                $table->dropConstrainedForeignId('original_cr_confirmed_by');
            }
            if (Schema::hasColumn('lto_records', 'original_cr_confirmed_at')) {
                $table->dropColumn('original_cr_confirmed_at');
            }
            if (Schema::hasColumn('lto_records', 'has_original_cr')) {
                $table->dropColumn('has_original_cr');
            }
        });
    }
};
