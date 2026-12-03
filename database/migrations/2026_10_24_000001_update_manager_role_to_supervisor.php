<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // Update role from LTO Manager to LTO Supervisor
            DB::table('users')
                ->whereIn(DB::raw('LOWER(TRIM(role))'), ['lto manager', 'manager'])
                ->update(['role' => 'LTO Supervisor']);

            // Update main NCR supervisor
            DB::table('users')
                ->where('email', 'manager@glps.gateway.com')
                ->update([
                    'email' => 'supervisor@glps.gateway.com',
                    'username' => 'ltosupervisor',
                    'name' => 'LTO Supervisor - NCR',
                ]);

            // Update regional emails, usernames and names
            $driver = DB::getDriverName();
            if ($driver === 'mysql') {
                DB::statement("UPDATE users SET name = REPLACE(name, 'Manager', 'Supervisor') WHERE role = 'LTO Supervisor' AND name LIKE '%Manager%'");
                DB::statement("UPDATE users SET email = REPLACE(email, 'manager.', 'supervisor.') WHERE role = 'LTO Supervisor' AND email LIKE 'manager.%'");
                DB::statement("UPDATE users SET username = REPLACE(username, 'manager.', 'supervisor.') WHERE role = 'LTO Supervisor' AND username LIKE 'manager.%'");
            } else {
                // SQLite and other drivers
                $users = DB::table('users')->where('role', 'LTO Supervisor')->get();
                foreach ($users as $u) {
                    $newName = str_replace('Manager', 'Supervisor', $u->name);
                    $newEmail = str_replace(['manager@', 'manager.'], ['supervisor@', 'supervisor.'], $u->email);
                    $newUsername = str_replace(['ltomanager', 'manager.'], ['ltosupervisor', 'supervisor.'], (string) $u->username);
                    if ($newName !== $u->name || $newEmail !== $u->email || $newUsername !== $u->username) {
                        DB::table('users')->where('id', $u->id)->update([
                            'name' => $newName,
                            'email' => $newEmail,
                            'username' => $newUsername,
                        ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::table('users')
                ->whereIn(DB::raw('LOWER(TRIM(role))'), ['lto supervisor', 'supervisor'])
                ->update(['role' => 'LTO Manager']);

            DB::table('users')
                ->where('email', 'supervisor@glps.gateway.com')
                ->update([
                    'email' => 'manager@glps.gateway.com',
                    'username' => 'ltomanager',
                    'name' => 'LTO Manager - NCR',
                ]);

            $driver = DB::getDriverName();
            if ($driver === 'mysql') {
                DB::statement("UPDATE users SET name = REPLACE(name, 'Supervisor', 'Manager') WHERE role = 'LTO Manager' AND name LIKE '%Supervisor%'");
                DB::statement("UPDATE users SET email = REPLACE(email, 'supervisor.', 'manager.') WHERE role = 'LTO Manager' AND email LIKE 'supervisor.%'");
                DB::statement("UPDATE users SET username = REPLACE(username, 'supervisor.', 'manager.') WHERE role = 'LTO Manager' AND username LIKE 'supervisor.%'");
            }
        });
    }
};
