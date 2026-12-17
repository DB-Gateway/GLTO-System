<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('lto_records', 'transferred_transmittal_id')) {
            Schema::table('lto_records', function (Blueprint $table) {
                $table->foreignId('transferred_transmittal_id')
                    ->nullable()
                    ->after('original_cr_transmittal_id')
                    ->constrained('customer_transmittals')
                    ->nullOnDelete();
            });
        }

        Schema::table('area_transfer_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('area_transfer_requests', 'return_transmittal_id')) {
                $table->foreignId('return_transmittal_id')
                    ->nullable()
                    ->after('payment_request_id')
                    ->constrained('customer_transmittals')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('area_transfer_requests', 'return_accepted_at')) {
                $table->timestamp('return_accepted_at')->nullable()->after('responded_at');
            }
            if (! Schema::hasColumn('area_transfer_requests', 'return_accepted_by')) {
                $table->foreignId('return_accepted_by')
                    ->nullable()
                    ->after('return_accepted_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('area_transfer_requests', 'return_accepted_destination')) {
                $table->string('return_accepted_destination', 32)->nullable()->after('return_accepted_by');
            }
        });

        // Non-destructively migrate any legacy TYPE_TRANSFERRED links from customer_transmittal_id
        // to transferred_transmittal_id and area_transfer_requests.return_transmittal_id.
        $legacyRows = DB::table('lto_records')
            ->join('customer_transmittals', 'customer_transmittals.id', '=', 'lto_records.customer_transmittal_id')
            ->where('customer_transmittals.type', 'transferred')
            ->select(
                'lto_records.id as record_id',
                'lto_records.customer_transmittal_id as transmittal_id',
                'lto_records.dealer_receipt_saved_at',
                'lto_records.dealer_receipt_completed_at'
            )
            ->get();

        foreach ($legacyRows as $row) {
            $recordUpdates = ['transferred_transmittal_id' => $row->transmittal_id];
            if ($row->dealer_receipt_saved_at === null && $row->dealer_receipt_completed_at === null) {
                $recordUpdates['customer_transmittal_id'] = null;
                $recordUpdates['customer_transmittal_includes_plate'] = null;
            }
            DB::table('lto_records')
                ->where('id', $row->record_id)
                ->update($recordUpdates);

            $latestAcceptedId = DB::table('area_transfer_requests')
                ->where('lto_record_id', $row->record_id)
                ->where('status', 'Accepted')
                ->orderByDesc('id')
                ->value('id');

            if ($latestAcceptedId !== null) {
                DB::table('area_transfer_requests')
                    ->where('id', $latestAcceptedId)
                    ->whereNull('return_transmittal_id')
                    ->update(['return_transmittal_id' => $row->transmittal_id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('area_transfer_requests', function (Blueprint $table) {
            if (Schema::hasColumn('area_transfer_requests', 'return_accepted_destination')) {
                $table->dropColumn('return_accepted_destination');
            }
            if (Schema::hasColumn('area_transfer_requests', 'return_accepted_by')) {
                $table->dropConstrainedForeignId('return_accepted_by');
            }
            if (Schema::hasColumn('area_transfer_requests', 'return_accepted_at')) {
                $table->dropColumn('return_accepted_at');
            }
            if (Schema::hasColumn('area_transfer_requests', 'return_transmittal_id')) {
                $table->dropConstrainedForeignId('return_transmittal_id');
            }
        });

        if (Schema::hasColumn('lto_records', 'transferred_transmittal_id')) {
            Schema::table('lto_records', function (Blueprint $table) {
                $table->dropConstrainedForeignId('transferred_transmittal_id');
            });
        }
    }
};
