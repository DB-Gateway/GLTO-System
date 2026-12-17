<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\VehicleBranches;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Provision one read-only GM account for every dealership branch. */
class BranchGmAccountsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $activeUsernames = [];
            foreach (VehicleBranches::dealerEntries() as $branch) {
                $username = 'gm.'.Str::slug($branch['branch'], '');
                $email = $username.'@glps.gateway.com';
                $activeUsernames[] = $username;

                $gm = User::where('role', User::ROLE_GM)
                    ->where(function ($query) use ($username, $email, $branch) {
                        $query->where('username', $username)
                            ->orWhere('email', $email)
                            ->orWhereIn(DB::raw('UPPER(TRIM(branch))'), VehicleBranches::namesFor($branch['branch']));
                    })->first();

                if (! $gm) {
                    $gm = new User();
                    $gm->password = Hash::make('password');
                    $gm->must_change_password = true;
                }

                $gm->name = $branch['label'].' GM';
                $gm->username = $username;
                $gm->email = $email;
                $gm->role = User::ROLE_GM;
                $gm->brand = $branch['brand'];
                $gm->branch = $branch['branch'];
                $gm->region = $branch['region'];
                $gm->accessible_areas = [$branch['region']];
                $gm->status = 'active';
                $gm->save();
            }

            User::where('role', User::ROLE_GM)
                ->whereNotIn('username', $activeUsernames)
                ->update(['status' => 'inactive']);
        });
    }
}
