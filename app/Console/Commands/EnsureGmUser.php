<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Database\Seeders\BranchGmAccountsSeeder;

class EnsureGmUser extends Command
{
    protected $signature = 'users:ensure-gm';

    protected $description = 'Ensure every dealership branch has a GM monitoring account';

    public function handle(): int
    {
        $this->call(BranchGmAccountsSeeder::class);
        $this->info('Branch GM accounts are synchronized with the dealership roster. Existing credentials were preserved.');

        return self::SUCCESS;
    }
}
