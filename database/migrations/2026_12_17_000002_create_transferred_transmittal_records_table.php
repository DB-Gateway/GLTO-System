<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transferred_transmittal_records')) {
            Schema::create('transferred_transmittal_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_transmittal_id')
                    ->constrained('customer_transmittals')
                    ->cascadeOnDelete();
                $table->foreignId('lto_record_id')
                    ->constrained('lto_records')
                    ->cascadeOnDelete();
                $table->foreignId('area_transfer_request_id')
                    ->nullable()
                    ->constrained('area_transfer_requests')
                    ->nullOnDelete();
                $table->timestamps();

                $table->unique(['customer_transmittal_id', 'lto_record_id'], 'ttr_transmittal_record_unique');
                $table->index(['lto_record_id', 'area_transfer_request_id'], 'ttr_record_transfer_idx');
                $table->index(['area_transfer_request_id', 'customer_transmittal_id'], 'ttr_transfer_transmittal_idx');
            });
        }

        // Backfill existing transferred_transmittal_id links into the pivot table.
        $existing = DB::table('lto_records')
            ->join('customer_transmittals', 'customer_transmittals.id', '=', 'lto_records.transferred_transmittal_id')
            ->where('customer_transmittals.type', 'transferred')
            ->select('lto_records.id as record_id', 'lto_records.transferred_transmittal_id as transmittal_id')
            ->get();

        $now = now();
        foreach ($existing as $row) {
            $transferId = DB::table('area_transfer_requests')
                ->where('lto_record_id', $row->record_id)
                ->where('return_transmittal_id', $row->transmittal_id)
                ->value('id');

            if ($transferId === null) {
                $transferId = DB::table('area_transfer_requests')
                    ->where('lto_record_id', $row->record_id)
                    ->where('status', 'Accepted')
                    ->orderByDesc('id')
                    ->value('id');
            }

            DB::table('transferred_transmittal_records')->insertOrIgnore([
                'customer_transmittal_id' => $row->transmittal_id,
                'lto_record_id' => $row->record_id,
                'area_transfer_request_id' => $transferId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('transferred_transmittal_records');
    }
};
