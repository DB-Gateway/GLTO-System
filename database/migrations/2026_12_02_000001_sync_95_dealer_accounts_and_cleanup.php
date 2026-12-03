<?php

use App\Models\User;
use Database\Seeders\BranchGmAccountsSeeder;
use Database\Seeders\RegionalDealerAccountsSeeder;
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

        // Sync exact 95 specific dealer accounts (deleting unreferenced regional/obsolete dealers)
        // and align GM branch areas (including Mitsubishi Legazpi -> CAMARINES SUR).
        (new RegionalDealerAccountsSeeder)->run();
        (new BranchGmAccountsSeeder)->run();

        // Remove dummy Faker LTO Admin test rows (blank username + @example.* email) if unreferenced.
        DB::transaction(function () {
            $dummyAdmins = User::where('role', User::ROLE_LTO_ADMIN)
                ->where(function ($query) {
                    $query->whereNull('username')->orWhere('username', '');
                })
                ->where(function ($query) {
                    $query->where('email', 'like', '%@example.com')
                        ->orWhere('email', 'like', '%@example.net')
                        ->orWhere('email', 'like', '%@example.org');
                })
                ->get();

            foreach ($dummyAdmins as $dummy) {
                if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                    DB::table('sessions')->where('user_id', $dummy->id)->delete();
                }

                if (! RegionalDealerAccountsSeeder::hasForeignReferences($dummy->id)) {
                    $dummy->delete();
                }
            }
        });
    }

    public function down(): void
    {
        // Account cleanup cannot be safely reversed without losing credentials.
    }
};
