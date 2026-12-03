<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $userIds = DB::table('users')
                ->whereIn(DB::raw('LOWER(TRIM(role))'), ['sales admin', 'sales'])
                ->pluck('id');

            if ($userIds->isEmpty()) {
                return;
            }

            // Preserve area-transfer history instead of cascading it away.
            if (Schema::hasTable('area_transfer_requests')
                && DB::table('area_transfer_requests')->whereIn('requested_by', $userIds)->exists()) {
                throw new RuntimeException('Cannot remove Sales Admin accounts that requested area transfers.');
            }

            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->whereIn('user_id', $userIds)->delete();
            }

            DB::table('users')->whereIn('id', $userIds)->delete();
        });
    }

    public function down(): void
    {
        // Removed user credentials cannot be safely restored.
    }
};
