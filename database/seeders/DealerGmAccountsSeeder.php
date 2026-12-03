<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Retire the old brand-scoped Dealer GM accounts. */
class DealerGmAccountsSeeder extends Seeder
{
    public function run(): void
    {
        // Retire the old brand-scoped role. GM accounts now have all-branch
        // visibility, while Central Admin remains the only brand-scoped admin role.
        DB::transaction(fn () => User::where('role', User::ROLE_DEALER_GM)
            ->update(['status' => 'inactive']));
    }
}
