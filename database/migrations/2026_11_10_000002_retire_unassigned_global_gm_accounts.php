<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('role', 'GM')
            ->where(function ($query) {
                $query->whereNull('branch')->orWhereRaw("TRIM(branch) = ''");
            })->update(['status' => 'inactive']);
    }

    public function down(): void
    {
        // Retired global GM accounts must not be reactivated without a branch assignment.
    }
};
