<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Closed', 'Completed') NULL DEFAULT NULL;");
        }

        DB::table('lto_records')->where('status', 'Closed')->update(['status' => 'Completed']);
        DB::table('lto_records')->where('yana_status', 'Closed')->update(['yana_status' => 'Completed']);
        DB::table('payment_requests')->where('status', 'Closed')->update(['status' => 'Completed']);
    }

    public function down(): void
    {
        DB::table('lto_records')->where('status', 'Completed')->update(['status' => 'Closed']);
        DB::table('lto_records')->where('yana_status', 'Completed')->update(['yana_status' => 'Closed']);
        DB::table('payment_requests')->where('status', 'Completed')->update(['status' => 'Closed']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Closed') NULL DEFAULT NULL;");
        }
    }
};
