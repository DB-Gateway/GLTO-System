<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnsureCncUser extends Command
{
    protected $signature = 'users:ensure-cnc';

    protected $description = 'Ensure Luzon and VisMin CNC accounts exist while preserving existing credentials';

    public function handle(): int
    {
        $results = DB::transaction(function () {
            $accounts = User::where('role', User::ROLE_CNC)->orderBy('id')->lockForUpdate()->get();
            $luzon = $accounts->first(fn (User $account) => $account->cncGroup() === User::CNC_LUZON);
            $visMin = $accounts->first(fn (User $account) => $account->cncGroup() === User::CNC_VISMIN);

            if (! $luzon) {
                $legacy = $accounts->filter(fn (User $account) => $account->cncGroup() === null);

                if ($legacy->count() > 1) {
                    return null;
                }

                $luzon = $legacy->first();
                $luzon?->update(['name' => 'CNC - Luzon', 'region' => User::CNC_LUZON]);
            }

            return [
                $luzon ? [$luzon, null] : $this->createAccount('CNC - Luzon', 'cnc', User::CNC_LUZON),
                $visMin ? [$visMin, null] : $this->createAccount('CNC - VisMin', 'cnc.vismin', User::CNC_VISMIN),
            ];
        }, 3);

        if ($results === null) {
            $this->error('Multiple CNC accounts lack a valid group. Assign the intended Luzon account in User Accounts, then run this command again.');

            return self::FAILURE;
        }

        foreach ($results as [$account, $password]) {
            if ($password === null) {
                $this->info('CNC '.$account->cncGroup().' account: '.$account->username.' ('.$account->email.'). Credentials were preserved.');

                continue;
            }

            $this->info('CNC '.$account->region.' account created. The temporary password must be changed at first sign-in.');
            $this->line('Username: '.$account->username);
            $this->line('Email: '.$account->email);
            $this->line('Password: '.$password);
        }

        return self::SUCCESS;
    }

    /** @return array{User, string} */
    private function createAccount(string $name, string $baseUsername, string $region): array
    {
        $suffix = 1;
        do {
            $username = $baseUsername.($suffix > 1 ? $suffix : '');
            $email = $username.'@glps.gateway.com';
            $suffix++;
        } while (User::where('username', $username)->orWhere('email', $email)->exists());

        $password = Str::password(24, symbols: false);
        $cnc = User::create([
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'role' => User::ROLE_CNC,
            'region' => $region,
            'status' => 'active',
            'password' => $password,
            'must_change_password' => true,
        ]);

        return [$cnc, $password];
    }
}
