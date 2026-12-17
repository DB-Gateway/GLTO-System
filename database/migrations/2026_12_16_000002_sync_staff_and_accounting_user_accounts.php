<?php

use App\Models\AccountAreaAccess;
use App\Models\User;
use App\Support\WorkflowCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! DB::table('users')->exists()) {
            return;
        }

        // Sync existing accounts whose role was changed after creation so their default password matches their current role.
        foreach (['accounting.bebian', 'accounting.mylene', 'cncsupervisor.reymelyn'] as $username) {
            $existing = User::query()->where('username', $username)->first();
            if ($existing) {
                $expected = User::defaultPasswordForRole($existing->role);
                if (! Hash::check($expected, (string) $existing->password)) {
                    $existing->update([
                        'password' => Hash::make($expected),
                        'must_change_password' => false,
                    ]);
                }
            }
        }

        $accounts = [
            // Missing row from the first manually entered batch
            [
                'match_usernames' => ['cncstaff.rhenalyn'],
                'name' => 'CNC Staff - Rhenalyn Martinez',
                'username' => 'cncstaff.rhenalyn',
                'role' => User::ROLE_CNC_STAFF,
                'areas' => ['NCR'],
            ],

            // Accounting & CNC accounts (second batch)
            [
                'match_usernames' => ['accounting.nina'],
                'name' => 'Accounting Manager - Nina Lolita Baluyut',
                'username' => 'accounting.nina',
                'role' => User::ROLE_CNC,
                'areas' => ['DAVAO'],
            ],
            [
                'match_usernames' => ['cncmanager.april'],
                'name' => 'CNC Manager - April Marfeto',
                'username' => 'cncmanager.april',
                'role' => User::ROLE_CNC,
                'areas' => ['DAVAO'],
            ],
            [
                'match_usernames' => ['accounting.suzelle'],
                'name' => 'Accounting Admin - Suzelle Ramos',
                'username' => 'accounting.suzelle',
                'role' => User::ROLE_CNC,
                'areas' => ['CAGAYAN DE ORO'],
            ],
            [
                'match_usernames' => ['accounting.jocel'],
                'name' => 'Accounting Admin - Jocel Gimena',
                'username' => 'accounting.jocel',
                'role' => User::ROLE_CNC_STAFF,
                'areas' => ['NEGROS'],
            ],
            [
                'match_usernames' => ['accounting.maria'],
                'name' => 'Accounting Supervisor - Maria Elena Garcera',
                'username' => 'accounting.maria',
                'role' => User::ROLE_CNC,
                'areas' => ['CAMARINES SUR'],
            ],

            // LTO NCR accounts (updating existing NCR Supervisor & NCR Staff records in-place to preserve FKs and staff codes)
            [
                'match_usernames' => ['ltosupervisor.dondie', 'supervisor.ncr'],
                'name' => 'LTO Supervisor - Dondie Villaco',
                'username' => 'ltosupervisor.dondie',
                'role' => User::ROLE_LTO_SUPERVISOR,
                'areas' => ['NCR'],
            ],
            [
                'match_usernames' => ['ltostaff.listher', 'ncr-staff.listher'],
                'name' => 'LTO Staff - Listher Saniel',
                'username' => 'ltostaff.listher',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['NCR'],
            ],
            [
                'match_usernames' => ['ltostaff.joshua', 'ncr-staff.joshua'],
                'name' => 'LTO Staff - Joshua Sillero',
                'username' => 'ltostaff.joshua',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['NCR'],
            ],
            [
                'match_usernames' => ['ltostaff.william', 'ncr-staff.evelyn'],
                'name' => 'LTO Staff - William Elpedes',
                'username' => 'ltostaff.william',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['NCR'],
            ],
            [
                'match_usernames' => ['ltostaff.evelyn'],
                'name' => 'LTO Staff - Evelyn Reyes',
                'username' => 'ltostaff.evelyn',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['NCR'],
            ],
            [
                'match_usernames' => ['ltostaff.lairie', 'ncr-staff.laire'],
                'name' => 'LTO Staff - Lairie Mamauag',
                'username' => 'ltostaff.lairie',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['NCR'],
            ],

            // LTO Cebu & Negros accounts
            [
                'match_usernames' => ['ltomanager.adriano'],
                'name' => 'LTO Manager - Adriano Ramos Jr',
                'username' => 'ltomanager.adriano',
                'role' => User::ROLE_LTO_SUPERVISOR,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.kathlene'],
                'name' => 'LTO Staff - Kathlene Chloie S. Hindang',
                'username' => 'ltostaff.kathlene',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.julica'],
                'name' => 'LTO Staff - Julica Poyos',
                'username' => 'ltostaff.julica',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.hazel'],
                'name' => 'LTO Staff - Hazel Joy Culanag',
                'username' => 'ltostaff.hazel',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.bretz'],
                'name' => 'LTO Staff - Bretz Lloyd Panucat',
                'username' => 'ltostaff.bretz',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.jomar'],
                'name' => 'LTO Staff - Jomar Genon',
                'username' => 'ltostaff.jomar',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.maximo'],
                'name' => 'LTO Staff - Maximo Delposo',
                'username' => 'ltostaff.maximo',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.elbee'],
                'name' => 'LTO Staff - Elbee S. Osorio',
                'username' => 'ltostaff.elbee',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
            [
                'match_usernames' => ['ltostaff.danilo'],
                'name' => 'LTO Staff - Danilo Jr Gabutan',
                'username' => 'ltostaff.danilo',
                'role' => User::ROLE_LTO_STAFF,
                'areas' => ['CEBU', 'NEGROS'],
            ],
        ];

        DB::transaction(function () use ($accounts) {
            foreach ($accounts as $spec) {
                $areas = User::normalizeAccessibleAreas($spec['areas']);
                $isAll = count($areas) === count(User::REGIONS);
                $role = $spec['role'];

                $branch = null;
                if (in_array($role, [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR], true)) {
                    if (count($areas) === 1) {
                        $branch = 'LTO '.$areas[0].' Department';
                    } elseif ($isAll) {
                        $branch = 'All Areas LTO Department';
                    } elseif ($areas !== []) {
                        $branch = 'LTO Multi-Area Department';
                    }
                }

                $user = null;
                foreach ($spec['match_usernames'] as $candidateUsername) {
                    $user = User::query()->where('username', $candidateUsername)->first();
                    if ($user) {
                        break;
                    }
                }

                $defaultPassword = User::defaultPasswordForRole($role);
                $attributes = [
                    'name' => $spec['name'],
                    'username' => $spec['username'],
                    'role' => $role,
                    'accessible_areas' => $areas,
                    'branch' => $branch,
                    'brand' => null,
                    'status' => 'active',
                    'password' => Hash::make($defaultPassword),
                    'must_change_password' => false,
                ];

                if ($user) {
                    $user->update($attributes);
                } else {
                    User::create([
                        ...$attributes,
                        'email' => null,
                    ]);
                }
            }
        });

        AccountAreaAccess::flush();
        WorkflowCache::bump();
    }

    public function down(): void
    {
        // User accounts created or updated in production should not be dropped on rollback.
    }
};
