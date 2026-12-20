<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_STATUSES = ['Closed', 'Completed', 'Finished'];

    public function up(): void
    {
        if (! Schema::hasTable('lto_records') || ! Schema::hasColumn('lto_records', 'yana_status')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            // Expand first so old values can be normalized without being rejected by MySQL's enum.
            DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Registered', 'Closed', 'Completed', 'Finished') NULL DEFAULT NULL");
        }

        DB::table('lto_records')
            ->whereIn(DB::raw('UPPER(TRIM(COALESCE(yana_status, \'\')))'), array_map('strtoupper', self::LEGACY_STATUSES))
            ->update(['yana_status' => 'Registered']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Registered') NULL DEFAULT NULL");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('lto_records') || ! Schema::hasColumn('lto_records', 'yana_status') || DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Registered', 'Closed', 'Completed', 'Finished') NULL DEFAULT NULL");
    }
};
