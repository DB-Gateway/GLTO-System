<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->where('role', 'Dealer GM')
            ->update(['status' => 'inactive']);
    }

    public function down(): void
    {
        // Retired accounts stay inactive after rollback so they cannot regain
        // brand-only access implicitly.
    }
};
