<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Closed', 'Completed', 'Registered') NULL DEFAULT NULL");
        }

        foreach (['status', 'yana_status'] as $column) {
            DB::table('lto_records')->whereIn(DB::raw("UPPER(TRIM({$column}))"), ['CLOSED', 'COMPLETED'])
                ->update([$column => 'Registered']);
        }
        DB::table('payment_requests')->whereIn(DB::raw('UPPER(TRIM(status))'), ['CLOSED', 'COMPLETED'])
            ->update(['status' => 'Registered']);
    }

    public function down(): void
    {
        DB::table('lto_records')->where('status', 'Registered')->update(['status' => 'Completed']);
        DB::table('lto_records')->where('yana_status', 'Registered')->update(['yana_status' => 'Completed']);
        DB::table('payment_requests')->where('status', 'Registered')->update(['status' => 'Completed']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE lto_records MODIFY COLUMN yana_status ENUM('For Request', 'Closed', 'Completed') NULL DEFAULT NULL");
        }
    }
};
