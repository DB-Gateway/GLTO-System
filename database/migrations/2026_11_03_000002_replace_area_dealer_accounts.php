<?php

use App\Support\VehicleBranches;
use Database\Seeders\RegionalDealerAccountsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // Align existing branch accounts even when there are no old area logins.
            foreach (VehicleBranches::entries() as $branch) {
                DB::table('users')->whereIn(DB::raw('LOWER(TRIM(role))'), ['dealer admin', 'dealers'])
                    ->whereIn(DB::raw('UPPER(TRIM(branch))'), VehicleBranches::namesFor($branch['branch']))
                    ->update(['region' => $branch['region']]);
            }

            // Keep historical foreign keys intact while revoking area-wide logins.
            $codes = ['ncr', 'southluzon', 'northluzon', 'palawan', 'negros', 'isabela', 'cdo', 'davao', 'cebu', 'camsur'];
            $emails = array_map(fn ($code) => 'dealer.'.$code.'@glps.gateway.com', $codes);
            $ids = DB::table('users')->whereIn(DB::raw('LOWER(TRIM(role))'), ['dealer admin', 'dealers'])
                ->whereIn('email', $emails)->get(['id', 'branch'])
                ->filter(fn ($user) => VehicleBranches::find($user->branch) === null)->pluck('id');
            if ($ids->isEmpty()) {
                return;
            }

            DB::table('users')->whereIn('id', $ids)->update(['status' => 'inactive', 'remember_token' => null, 'updated_at' => now()]);
            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->whereIn('user_id', $ids)->delete();
            }

            (new RegionalDealerAccountsSeeder)->run();
        });
    }

    public function down(): void
    {
        // Account status and provisioned credentials cannot be safely reconstructed.
    }
};
