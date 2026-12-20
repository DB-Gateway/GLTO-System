<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->timestamp('dealer_receipt_saved_at')->nullable();
        });

        DB::table('lto_records')
            ->where(fn ($query) => $query->whereNotNull('dealer_received_or_at')
                ->orWhereNotNull('dealer_received_cr_at')
                ->orWhereNotNull('dealer_received_plate_at')
                ->orWhereNotNull('dealer_receipt_completed_at')
                ->orWhereNotNull('dealer_receipt_updated_by'))
            ->update(['dealer_receipt_saved_at' => DB::raw('COALESCE(updated_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            // The transition-performance migration adds an index on this
            // column. Drop it first so this rollback remains safe when a
            // test or deployment rolls back migrations out of order.
            try {
                $table->dropIndex('idx_lto_records_dealer_receipt_saved_at');
            } catch (\Throwable) {
                // The index may not exist on older installations.
            }

            $table->dropColumn('dealer_receipt_saved_at');
        });
    }
};
