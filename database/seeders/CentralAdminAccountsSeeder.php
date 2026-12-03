<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\VehicleBrands;
use App\Support\VehicleBranches;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Provision one read-only Central Admin account for each dealership brand. */
class CentralAdminAccountsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $brands = collect(VehicleBranches::dealerEntries())
                ->pluck('brand')
                ->filter()
                ->map(fn ($brand) => VehicleBrands::normalize($brand))
                ->unique()
                ->values();
            $activeUsernames = [];

            foreach ($brands as $brand) {
                $slug = Str::slug($brand);
                $username = 'CentralAdmin.'.$slug;
                $email = 'centraladmin.'.$slug.'@glps.gateway.com';
                $activeUsernames[] = $username;

                $user = User::where('role', User::ROLE_CENTRAL_ADMIN)
                    ->where(function ($query) use ($username, $email, $brand) {
                        $query->where('username', $username)
                            ->orWhere('email', $email)
                            ->orWhereRaw('UPPER(TRIM(brand)) = ?', [mb_strtoupper($brand)]);
                    })
                    ->first();

                if (! $user) {
                    $user = new User();
                    $user->password = Hash::make('password');
                    $user->must_change_password = true;
                }

                $user->name = VehicleBranches::brandLabel($brand).' Central Admin';
                $user->username = $username;
                $user->email = $email;
                $user->role = User::ROLE_CENTRAL_ADMIN;
                $user->brand = $brand;
                $user->branch = null;
                $user->region = null;
                $user->status = 'active';
                $user->save();
            }

            User::where('role', User::ROLE_CENTRAL_ADMIN)
                ->whereNotIn('username', $activeUsernames)
                ->update(['status' => 'inactive']);
        });
    }
}
