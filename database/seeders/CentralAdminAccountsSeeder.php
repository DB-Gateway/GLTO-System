<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/** Provision a single Central Admin account with access to all dealership branches. */
class CentralAdminAccountsSeeder extends Seeder
{
    public const USERNAME = 'centraladmin';

    public const EMAIL = 'centraladmin@glps.gateway.com';

    public function run(): void
    {
        DB::transaction(function () {
            $user = User::where('role', User::ROLE_CENTRAL_ADMIN)
                ->where(function ($query) {
                    $query->where('username', self::USERNAME)
                        ->orWhere('email', self::EMAIL);
                })
                ->first();

            $previousScope = $user ? RegionalDealerAccountsSeeder::notificationScope($user) : null;

            if (! $user) {
                $user = new User();
                $user->password = Hash::make('password');
            }

            $user->name = 'Central Admin';
            $user->username = self::USERNAME;
            $user->email = self::EMAIL;
            $user->role = User::ROLE_CENTRAL_ADMIN;
            $user->brand = null;
            $user->branch = null;
            $user->region = null;
            $user->accessible_areas = User::REGIONS;
            $user->status = 'active';
            $user->must_change_password = false;
            $user->save();

            $newScope = RegionalDealerAccountsSeeder::notificationScope($user);
            if ($previousScope !== null && $previousScope !== $newScope && Schema::hasTable('lto_notifications')) {
                DB::table('lto_notifications')
                    ->where('user_id', $user->id)
                    ->where('account_scope', $previousScope)
                    ->update(['account_scope' => $newScope]);
            }

            // Remove per-branch and legacy brand-wide Central Admin accounts when they have no operational history.
            $obsoleteAdmins = User::where('role', User::ROLE_CENTRAL_ADMIN)
                ->where('id', '!=', $user->id)
                ->get();

            foreach ($obsoleteAdmins as $obsolete) {
                if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                    DB::table('sessions')->where('user_id', $obsolete->id)->delete();
                }

                if (self::hasOperationalReferences($obsolete->id)) {
                    $obsolete->forceFill([
                        'status' => 'inactive',
                        'remember_token' => null,
                    ])->save();
                } else {
                    if (Schema::hasTable('web_push_subscriptions')) {
                        DB::table('web_push_subscriptions')->where('user_id', $obsolete->id)->delete();
                    }
                    if (Schema::hasTable('lto_notifications')) {
                        DB::table('lto_notifications')->where('user_id', $obsolete->id)->delete();
                    }
                    $obsolete->delete();
                }
            }
        });
    }

    private static function hasOperationalReferences(int $userId): bool
    {
        foreach (RegionalDealerAccountsSeeder::USER_REFERENCE_COLUMNS as [$table, $column]) {
            if (in_array($table, ['lto_notifications', 'web_push_subscriptions'], true)) {
                continue;
            }
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                if (DB::table($table)->where($column, $userId)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }
}
