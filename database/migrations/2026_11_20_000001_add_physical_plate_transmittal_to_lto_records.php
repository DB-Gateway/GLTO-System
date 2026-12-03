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
            $table->boolean('customer_transmittal_includes_plate')->nullable()->after('customer_transmittal_id');
            $table->foreignId('physical_plate_transmittal_id')
                ->nullable()
                ->after('customer_transmittal_includes_plate')
                ->constrained('customer_transmittals')
                ->nullOnDelete();
        });

        // Backfill whether each existing primary customer transmittal included the physical plate.
        $transmittals = DB::table('customer_transmittals')
            ->select('id', 'vehicles')
            ->get();

        foreach ($transmittals as $transmittal) {
            $vehicles = is_string($transmittal->vehicles)
                ? json_decode($transmittal->vehicles, true)
                : $transmittal->vehicles;
            $snapshotById = [];
            if (is_array($vehicles)) {
                foreach ($vehicles as $vehicle) {
                    if (is_array($vehicle) && isset($vehicle['id']) && array_key_exists('has_physical_plate', $vehicle)) {
                        $snapshotById[(int) $vehicle['id']] = filter_var($vehicle['has_physical_plate'], FILTER_VALIDATE_BOOLEAN);
                    }
                }
            }

            $records = DB::table('lto_records')
                ->where('customer_transmittal_id', $transmittal->id)
                ->get(['id', 'has_physical_plate']);

            foreach ($records as $record) {
                $includesPlate = array_key_exists((int) $record->id, $snapshotById)
                    ? $snapshotById[(int) $record->id]
                    : (bool) $record->has_physical_plate;

                DB::table('lto_records')
                    ->where('id', $record->id)
                    ->update(['customer_transmittal_includes_plate' => $includesPlate]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('lto_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('physical_plate_transmittal_id');
            $table->dropColumn('customer_transmittal_includes_plate');
        });
    }
};
