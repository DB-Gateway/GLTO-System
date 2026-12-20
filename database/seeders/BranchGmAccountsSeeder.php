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
                $baseUsername = 'gm.'.Str::slug($branch['branch'], '');

                $gm = User::where('role', User::ROLE_GM)
                    ->where(function ($query) use ($baseUsername, $branch) {
                        $query->where('username', $baseUsername)
                            ->orWhere('email', $baseUsername.'@glps.gateway.com')
                            ->orWhereIn(DB::raw('UPPER(TRIM(branch))'), VehicleBranches::namesFor($branch['branch']));
                    })->first();

                $username = $this->availableUsername($baseUsername, $gm?->id);
                $email = $username.'@glps.gateway.com';
                $activeUsernames[] = $username;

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

    private function availableUsername(string $baseUsername, ?int $exceptId = null): string
    {
        $candidate = $baseUsername;
        $suffix = 2;

        while (User::query()
            ->where(function ($query) use ($candidate) {
                $query->where('username', $candidate)
                    ->orWhere('email', $candidate.'@glps.gateway.com');
            })
            ->when($exceptId !== null, fn ($query) => $query->where('id', '<>', $exceptId))
            ->exists()) {
            $candidate = $baseUsername.$suffix;
            $suffix++;
        }

        return $candidate;
    }
}
