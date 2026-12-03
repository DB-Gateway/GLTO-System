<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            if (Schema::hasColumn('lto_records', 'updated_at')) {
                $table->index(['updated_at', 'id'], 'idx_lto_records_updated_id');
            }
            if (Schema::hasColumn('lto_records', 'release_date')) {
                $table->index('release_date', 'idx_lto_records_release_date');
            }
            if (Schema::hasColumn('lto_records', 'imported_closed_at')) {
                $table->index('imported_closed_at', 'idx_lto_records_imported_closed_at');
            }
            if (Schema::hasColumn('lto_records', 'has_physical_plate')) {
                $table->index('has_physical_plate', 'idx_lto_records_has_physical_plate');
            }
            if (Schema::hasColumn('lto_records', 'has_original_cr')) {
                $table->index('has_original_cr', 'idx_lto_records_has_original_cr');
            }
            if (Schema::hasColumn('lto_records', 'bank_transmittal_completed_at')) {
                $table->index('bank_transmittal_completed_at', 'idx_lto_records_bank_transmittal_at');
            }
            if (Schema::hasColumn('lto_records', 'region') && Schema::hasColumn('lto_records', 'status')) {
                $table->index(['region', 'status'], 'idx_lto_records_region_status');
            }
            if (Schema::hasColumn('lto_records', 'transfer_status') && Schema::hasColumn('lto_records', 'transfer_to_area')) {
                $table->index(['transfer_status', 'transfer_to_area'], 'idx_lto_records_transfer_status_area');
            }
            if (Schema::hasColumn('lto_records', 'created_by') && Schema::hasColumn('lto_records', 'region')) {
                $table->index(['created_by', 'region'], 'idx_lto_records_creator_region');
            }
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            if (Schema::hasColumn('payment_requests', 'request_type') && Schema::hasColumn('payment_requests', 'status')) {
                $table->index(['request_type', 'status'], 'idx_payment_requests_type_status');
            }
            if (Schema::hasColumn('payment_requests', 'from_region') && Schema::hasColumn('payment_requests', 'status')) {
                $table->index(['from_region', 'status'], 'idx_payment_requests_region_status');
            }
            if (Schema::hasColumn('payment_requests', 'request_series_code')) {
                $table->index('request_series_code', 'idx_payment_requests_series_code');
            }
            if (Schema::hasColumn('payment_requests', 'brand')) {
                $table->index('brand', 'idx_payment_requests_brand');
            }
            if (Schema::hasColumn('payment_requests', 'closed_at')) {
                $table->index('closed_at', 'idx_payment_requests_closed_at');
            }
        });

        Schema::table('payment_request_items', function (Blueprint $table) {
            if (Schema::hasColumn('payment_request_items', 'lto_record_id') && Schema::hasColumn('payment_request_items', 'payment_request_id')) {
                $table->index(['lto_record_id', 'payment_request_id'], 'idx_pri_record_request');
            }
        });

        Schema::table('area_transfer_requests', function (Blueprint $table) {
            if (Schema::hasColumn('area_transfer_requests', 'lto_record_id') && Schema::hasColumn('area_transfer_requests', 'status')) {
                $table->index(['lto_record_id', 'status'], 'idx_atr_record_status');
            }
            if (Schema::hasColumn('area_transfer_requests', 'from_area') && Schema::hasColumn('area_transfer_requests', 'status')) {
                $table->index(['from_area', 'status'], 'idx_atr_from_area_status');
            }
            if (Schema::hasColumn('area_transfer_requests', 'to_area') && Schema::hasColumn('area_transfer_requests', 'status')) {
                $table->index(['to_area', 'status'], 'idx_atr_to_area_status');
            }
        });

        Schema::table('customer_transmittals', function (Blueprint $table) {
            if (Schema::hasColumn('customer_transmittals', 'status') && Schema::hasColumn('customer_transmittals', 'transmitted_at')) {
                $table->index(['status', 'transmitted_at'], 'idx_ct_status_transmitted_at');
            }
            if (Schema::hasColumn('customer_transmittals', 'type')) {
                $table->index('type', 'idx_ct_type');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'role') && Schema::hasColumn('users', 'status')) {
                $table->index(['role', 'status'], 'idx_users_role_status');
            }
            if (Schema::hasColumn('users', 'region')) {
                $table->index('region', 'idx_users_region');
            }
        });
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropIndex('idx_lto_records_updated_id');
            $table->dropIndex('idx_lto_records_release_date');
            $table->dropIndex('idx_lto_records_imported_closed_at');
            $table->dropIndex('idx_lto_records_has_physical_plate');
            $table->dropIndex('idx_lto_records_has_original_cr');
            $table->dropIndex('idx_lto_records_bank_transmittal_at');
            $table->dropIndex('idx_lto_records_region_status');
            $table->dropIndex('idx_lto_records_transfer_status_area');
            $table->dropIndex('idx_lto_records_creator_region');
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropIndex('idx_payment_requests_type_status');
            $table->dropIndex('idx_payment_requests_region_status');
            $table->dropIndex('idx_payment_requests_series_code');
            $table->dropIndex('idx_payment_requests_brand');
            $table->dropIndex('idx_payment_requests_closed_at');
        });

        Schema::table('payment_request_items', function (Blueprint $table) {
            $table->dropIndex('idx_pri_record_request');
        });

        Schema::table('area_transfer_requests', function (Blueprint $table) {
            $table->dropIndex('idx_atr_record_status');
            $table->dropIndex('idx_atr_from_area_status');
            $table->dropIndex('idx_atr_to_area_status');
        });

        Schema::table('customer_transmittals', function (Blueprint $table) {
            $table->dropIndex('idx_ct_status_transmitted_at');
            $table->dropIndex('idx_ct_type');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('idx_users_role_status');
            $table->dropIndex('idx_users_region');
        });
    }
};
