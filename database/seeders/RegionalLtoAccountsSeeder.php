<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class RegionalLtoAccountsSeeder extends Seeder
{
    public function run(): void
    {
        // Rename the old development Isabela account before seeding its canonical email.
        User::where('email', 'staff.sabela@glps.gateway.com')->update([
            'email' => 'staff.isabela@glps.gateway.com',
            'username' => 'staff.isabela',
        ]);

        // Remove obsolete development staff fixtures.
        User::where('email', 'staff@glps.gateway.com')->delete();
        User::whereRaw('LOWER(TRIM(role)) = ?', ['liaison'])->delete();
        User::whereRaw('LOWER(TRIM(role)) = ?', ['gm'])->delete();
        foreach (User::getRegions() as $area) {
            $areaCode = match ($area) {
                'SOUTH LUZON' => 'southluzon',
                'NORTH LUZON' => 'northluzon',
                'CAGAYAN DE ORO' => 'cdo',
                'CAMARINES SUR' => 'camsur',
                default => strtolower(str_replace(' ', '', $area)),
            };
            $branch = 'LTO '.$area.' Department';
            $supervisorEmail = $area === 'NCR' ? 'supervisor@glps.gateway.com' : 'supervisor.'.$areaCode.'@glps.gateway.com';
            $supervisorUsername = $area === 'NCR' ? 'ltosupervisor' : 'supervisor.'.$areaCode;
            $oldManagerEmail = $area === 'NCR' ? 'manager@glps.gateway.com' : 'manager.'.$areaCode.'@glps.gateway.com';

            $existing = User::where('email', $oldManagerEmail)->orWhere('email', $supervisorEmail)->first();
            $supervisor = $existing ?? new User();
            if (! $supervisor->exists) {
                $supervisor->password = Hash::make('password');
            }
            $supervisor->fill([
                'name' => 'LTO Supervisor - '.$area,
                'username' => $supervisorUsername,
                'email' => $supervisorEmail,
                'role' => User::ROLE_LTO_SUPERVISOR,
                'brand' => null,
                'branch' => $branch,
                'region' => $area,
                'accessible_areas' => [$area],
                'must_change_password' => false,
            ])->save();

            $staff = User::firstOrNew(['email' => 'staff.'.$areaCode.'@glps.gateway.com']);
            if (! $staff->exists) {
                $staff->password = Hash::make('password');
            }
            $staff->fill([
                'name' => 'LTO Staff - '.$area,
                'username' => 'staff.'.$areaCode,
                'role' => User::ROLE_LTO_STAFF,
                'brand' => null,
                'branch' => $branch,
                'region' => $area,
                'accessible_areas' => [$area],
                'must_change_password' => false,
            ])->save();
        }

        $this->call(RegionalDealerAccountsSeeder::class);

        $admin = User::firstOrNew(['email' => 'ltoadmin@glps.gateway.com']);
        if (! $admin->exists) {
            $admin->password = Hash::make('password');
        }
        $admin->fill([
            'name' => 'Ms. Cora',
            'username' => 'ltoadmin',
            'role' => User::ROLE_LTO_ADMIN,
            'brand' => null,
            'branch' => 'Head Office',
            'region' => 'ALL',
            'accessible_areas' => User::REGIONS,
            'status' => 'active',
            'must_change_password' => false,
        ])->save();
    }
}
