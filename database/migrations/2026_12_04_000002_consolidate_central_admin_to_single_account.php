<?php

use Database\Seeders\CentralAdminAccountsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! DB::table('users')->exists()) {
            return;
        }

        (new CentralAdminAccountsSeeder)->run();
    }

    public function down(): void
    {
        // Retired per-branch Central Admin credentials cannot be reconstructed safely.
    }
};
