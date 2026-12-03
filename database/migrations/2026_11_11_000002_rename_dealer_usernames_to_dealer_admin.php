<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->renameUsernamePrefix('dealer.', 'dealer-admin.');
    }

    public function down(): void
    {
        $this->renameUsernamePrefix('dealer-admin.', 'dealer.');
    }

    private function renameUsernamePrefix(string $fromPrefix, string $toPrefix): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'username')) {
            return;
        }

        DB::transaction(function () use ($fromPrefix, $toPrefix) {
            $accounts = DB::table('users')
                ->where('username', 'like', $fromPrefix.'%')
                ->orderBy('id')
                ->get(['id', 'username']);

            foreach ($accounts as $account) {
                if (! str_starts_with($account->username, $fromPrefix)) {
                    continue;
                }

                $newUsername = $toPrefix.substr($account->username, strlen($fromPrefix));
                $collision = DB::table('users')->where('username', $newUsername)
                    ->where('id', '!=', $account->id)->exists();

                if ($collision) {
                    throw new RuntimeException("Cannot rename {$account->username}: {$newUsername} is already in use.");
                }

                DB::table('users')->where('id', $account->id)->update([
                    'username' => $newUsername,
                    'updated_at' => now(),
                ]);
            }
        });
    }
};
