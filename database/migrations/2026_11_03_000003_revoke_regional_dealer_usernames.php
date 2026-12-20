<?php

use App\Support\VehicleBranches;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $codes = ['ncr', 'southluzon', 'northluzon', 'palawan', 'negros', 'isabela', 'cdo', 'davao', 'cebu', 'camsur'];
            $usernames = array_merge(
                array_map(fn ($code) => 'dealer.'.$code, $codes),
                array_map(fn ($code) => 'dealer-admin.'.$code, $codes),
            );
            $emails = array_map(fn ($code) => 'dealer.'.$code.'@glps.gateway.com', $codes);
            $branches = [
                'DEALERS NCR', 'DEALERS SOUTH LUZON', 'DEALERS SOUTHLUZON',
                'DEALERS NORTH LUZON', 'DEALERS NORTHLUZON', 'DEALERS PALAWAN',
                'DEALERS NEGROS', 'DEALERS ISABELA', 'DEALERS CDO',
                'DEALERS CAGAYAN DE ORO', 'DEALERS DAVAO', 'DEALERS CEBU',
                'DEALERS CAMSUR', 'DEALERS CAMARINES SUR',
            ];
            $users = DB::table('users')->whereIn(DB::raw('LOWER(TRIM(role))'), ['dealer admin', 'dealers'])
                ->where(function ($query) use ($usernames, $emails, $branches) {
                    $query->whereIn('username', $usernames)
                        ->orWhereIn('email', $emails)
                        ->orWhereIn(DB::raw('UPPER(TRIM(branch))'), $branches);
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
        });
    }

    public function down(): void
    {
        // Historical account status and credentials cannot be reconstructed safely.
    }
};
