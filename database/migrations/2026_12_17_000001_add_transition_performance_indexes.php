<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lto_records')) {
            Schema::table('lto_records', function (Blueprint $table) {
                $this->safeIndex($table, 'lto_records', ['outstanding_balance'], 'idx_lto_records_outstanding_balance');
                $this->safeIndex($table, 'lto_records', ['created_at'], 'idx_lto_records_created_at');
                $this->safeIndex($table, 'lto_records', ['dealer_receipt_saved_at'], 'idx_lto_records_dealer_receipt_saved_at');
                $this->safeIndex($table, 'lto_records', ['region', 'brand', 'status'], 'idx_lto_records_region_brand_status');
                $this->safeIndex($table, 'lto_records', ['region', 'imported_closed_at'], 'idx_lto_records_region_imported_closed');
            });
        }

        if (Schema::hasTable('payment_requests')) {
            Schema::table('payment_requests', function (Blueprint $table) {
                $this->safeIndex($table, 'payment_requests', ['updated_at'], 'idx_pr_updated_at');
                $this->safeIndex($table, 'payment_requests', ['created_at'], 'idx_pr_created_at');
                $this->safeIndex($table, 'payment_requests', ['source_rfp_id', 'status'], 'idx_pr_source_rfp_status');
                $this->safeIndex($table, 'payment_requests', ['request_type', 'from_region', 'status'], 'idx_pr_type_region_status');
            });
        }

        if (Schema::hasTable('payment_request_items')) {
            Schema::table('payment_request_items', function (Blueprint $table) {
                $this->safeIndex($table, 'payment_request_items', ['registration_verified_at'], 'idx_pri_verified_at');
            });
        }

        if (Schema::hasTable('area_transfer_requests')) {
            Schema::table('area_transfer_requests', function (Blueprint $table) {
                $this->safeIndex($table, 'area_transfer_requests', ['created_at'], 'idx_atr_created_at');
                $this->safeIndex($table, 'area_transfer_requests', ['return_accepted_at'], 'idx_atr_return_accepted_at');
                $this->safeIndex($table, 'area_transfer_requests', ['lto_record_id', 'status', 'id'], 'idx_atr_record_status_id');
                $this->safeIndex($table, 'area_transfer_requests', ['payment_request_id', 'status', 'id'], 'idx_atr_rfp_status_id');
            });
        }

        if (Schema::hasTable('customer_transmittals')) {
            Schema::table('customer_transmittals', function (Blueprint $table) {
                $this->safeIndex($table, 'customer_transmittals', ['created_at'], 'idx_ct_created_at');
                $this->safeIndex($table, 'customer_transmittals', ['status', 'type', 'transmitted_at'], 'idx_ct_status_type_transmitted');
            });
        }

        if (Schema::hasTable('lto_notifications')) {
            Schema::table('lto_notifications', function (Blueprint $table) {
                $this->safeIndex($table, 'lto_notifications', ['kind', 'read_at', 'created_at'], 'idx_notif_kind_read_created');
                $this->safeIndex($table, 'lto_notifications', ['user_id', 'read_at', 'created_at'], 'idx_notif_user_read_created');
            });
        }

        if (Schema::hasTable('user_activity_logs')) {
            Schema::table('user_activity_logs', function (Blueprint $table) {
                $this->safeIndex($table, 'user_activity_logs', ['is_admin_undo', 'payment_request_id', 'id'], 'idx_ual_admin_rfp_id');
                $this->safeIndex($table, 'user_activity_logs', ['is_undoable', 'undone_at'], 'idx_ual_undoable_undone');
            });
        }

        if (Schema::hasTable('short_payment_drafts')) {
            Schema::table('short_payment_drafts', function (Blueprint $table) {
                $this->safeIndex($table, 'short_payment_drafts', ['source_rfp_id', 'status'], 'idx_spd_source_status');
            });
        }
    }

    public function down(): void
    {
        $drops = [
            'lto_records' => ['idx_lto_records_outstanding_balance', 'idx_lto_records_created_at', 'idx_lto_records_dealer_receipt_saved_at', 'idx_lto_records_region_brand_status', 'idx_lto_records_region_imported_closed'],
            'payment_requests' => ['idx_pr_updated_at', 'idx_pr_created_at', 'idx_pr_source_rfp_status', 'idx_pr_type_region_status'],
            'payment_request_items' => ['idx_pri_verified_at'],
            'area_transfer_requests' => ['idx_atr_created_at', 'idx_atr_return_accepted_at', 'idx_atr_record_status_id', 'idx_atr_rfp_status_id'],
            'customer_transmittals' => ['idx_ct_created_at', 'idx_ct_status_type_transmitted'],
            'lto_notifications' => ['idx_notif_kind_read_created', 'idx_notif_user_read_created'],
            'user_activity_logs' => ['idx_ual_admin_rfp_id', 'idx_ual_undoable_undone'],
            'short_payment_drafts' => ['idx_spd_source_status'],
        ];

        foreach ($drops as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($indexes) {
                foreach ($indexes as $name) {
                    try {
                        $table->dropIndex($name);
                    } catch (\Throwable) {
                    }
                }
            });
        }
    }

    /** @param list<string> $columns */
    private function safeIndex(Blueprint $table, string $tableName, array $columns, string $name): void
    {
        foreach ($columns as $col) {
            if (! Schema::hasColumn($tableName, $col)) {
                return;
            }
        }
        $table->index($columns, $name);
    }
};
