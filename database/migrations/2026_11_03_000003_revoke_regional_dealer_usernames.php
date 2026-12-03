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
            $codes = ['ncr', 'southluzon', 'northluzon', 'palawan', 'negros', 'isabela', 'cdo', 'davao', 'cebu', 'camsur'];
            $usernames = array_map(fn ($code) => 'dealer.'.$code, $codes);
            $emails = array_map(fn ($username) => $username.'@glps.gateway.com', $usernames);
            $users = DB::table('users')->whereRaw('LOWER(TRIM(role)) = ?', ['dealers'])
                ->where(function ($query) use ($usernames, $emails) {
                    $query->whereIn('username', $usernames)->orWhereIn('email', $emails);
                })->get(['id', 'branch']);
            // A real branch account may have an old-looking email or username.
            $ids = $users->filter(fn ($user) => VehicleBranches::find($user->branch) === null)->pluck('id');
            if ($ids->isEmpty()) {
                return;
            }
            DB::table('users')->whereIn('id', $ids)->update([
                'status' => 'inactive', 'remember_token' => null, 'updated_at' => now(),
            ]);
            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->whereIn('user_id', $ids)->delete();
            }
            (new RegionalDealerAccountsSeeder)->run();
        });
    }

    public function down(): void
    {
        // Historical account status and credentials cannot be reconstructed safely.
    }
};
