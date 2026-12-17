<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }

        $roles = DB::table('users')
            ->where('role', '!=', User::ROLE_IT_ADMIN)
            ->distinct()
            ->pluck('role');

        $hasMustChange = Schema::hasColumn('users', 'must_change_password');

        foreach ($roles as $role) {
            $defaultPassword = User::defaultPasswordForRole((string) $role);
            $updates = ['password' => Hash::make($defaultPassword)];
            if ($hasMustChange) {
                $updates['must_change_password'] = false;
            }

            DB::table('users')
                ->where('role', $role)
                ->update($updates);
        }
    }

    public function down(): void
    {
        // Previous hashed passwords cannot be reconstructed.
    }
};
