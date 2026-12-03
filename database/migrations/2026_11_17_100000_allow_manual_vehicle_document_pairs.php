<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_vehicle_documents', function (Blueprint $table) {
            // Keep an index for the foreign key when MySQL removes the unique index.
            $table->index('lto_record_id', 'manual_vehicle_documents_record_index');
        });
        Schema::table('manual_vehicle_documents', function (Blueprint $table) {
            $table->dropUnique(['lto_record_id']);
        });
    }

    public function down(): void
    {
        // A pair cannot safely be collapsed into one document during rollback.
        if (DB::table('manual_vehicle_documents')->select('lto_record_id')->groupBy('lto_record_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Manual OR/CR pairs exist. Preserve both documents before rolling back this migration.');
        }
        Schema::table('manual_vehicle_documents', function (Blueprint $table) {
            $table->unique('lto_record_id');
            $table->dropIndex('manual_vehicle_documents_record_index');
        });
    }
};
