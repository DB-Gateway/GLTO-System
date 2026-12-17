<?php

use App\Models\User;
use App\Services\RfpRates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            if (! Schema::hasColumn('users', 'accessible_areas')) {
                $table->json('accessible_areas')->nullable()->after('region');
            }
        });

        // Rename legacy 'Dealers' role to 'Dealer Admin'.
        DB::table('users')
            ->where('role', 'Dealers')
            ->update(['role' => 'Dealer Admin']);

        // Backfill per-user accessible_areas from existing region / account_area_access mappings.
        $allRegions = User::REGIONS;
        $ltoAdminAreas = $allRegions;
        $centralAdminAreas = $allRegions;
        $cncGroupAreas = User::CNC_AREAS;

        if (Schema::hasTable('account_area_access')) {
            $accessRows = DB::table('account_area_access')->get();
            if ($accessRows->isNotEmpty()) {
                $ltoAdminAreas = [];
                $centralAdminAreas = [];
                $cncGroupAreas = array_fill_keys(User::CNC_GROUPS, []);

                foreach ($accessRows as $row) {
                    $area = RfpRates::canonicalArea((string) $row->area);
                    if (! in_array($area, $allRegions, true)) {
                        continue;
                    }
                    if ((bool) $row->lto_admin) {
                        $ltoAdminAreas[] = $area;
                    }
                    if ((bool) $row->central_admin) {
                        $centralAdminAreas[] = $area;
                    }
                    $groups = json_decode((string) $row->cnc_groups, true);
                    if (is_array($groups)) {
                        foreach ($groups as $group) {
                            $key = strtoupper(trim((string) $group));
                            if ($key !== '') {
                                $cncGroupAreas[$key] ??= [];
                                $cncGroupAreas[$key][] = $area;
                            }
                        }
                    }
                }
            }
        }

        $orderAreas = static function (array $areas) use ($allRegions): array {
            $set = [];
            foreach ($areas as $area) {
                $canonical = RfpRates::canonicalArea((string) $area);
                if (in_array($canonical, $allRegions, true)) {
                    $set[$canonical] = true;
                }
            }

            return array_values(array_filter($allRegions, static fn (string $r): bool => isset($set[$r])));
        };

        $ltoAdminAreas = $orderAreas($ltoAdminAreas);
        $centralAdminAreas = $orderAreas($centralAdminAreas);
        foreach ($cncGroupAreas as $group => $areas) {
            $cncGroupAreas[$group] = $orderAreas($areas);
        }

        foreach (DB::table('users')->get(['id', 'role', 'region', 'accessible_areas']) as $user) {
            if ($user->accessible_areas !== null) {
                continue;
            }

            $role = (string) $user->role;
            $rawRegion = strtoupper(trim((string) ($user->region ?? '')));
            $canonicalRegion = $rawRegion !== '' ? RfpRates::canonicalArea($rawRegion) : '';
            $updates = [];

            if ($role === User::ROLE_IT_ADMIN) {
                $updates['accessible_areas'] = json_encode($allRegions);
            } elseif ($role === User::ROLE_LTO_ADMIN) {
                $updates['accessible_areas'] = json_encode($ltoAdminAreas);
            } elseif ($role === User::ROLE_CENTRAL_ADMIN) {
                $updates['accessible_areas'] = json_encode($centralAdminAreas);
            } elseif (in_array($role, [User::ROLE_CNC, 'CNC Staff'], true)) {
                if (in_array($canonicalRegion, $allRegions, true)) {
                    $areas = [$canonicalRegion];
                } elseif (isset($cncGroupAreas[$rawRegion])) {
                    $areas = $cncGroupAreas[$rawRegion];
                } elseif ($rawRegion === 'ALL') {
                    $areas = $allRegions;
                } else {
                    $areas = [];
                }
                $updates['accessible_areas'] = json_encode($areas);
                // Convert legacy LUZON/VISMIN CNC group strings to canonical per-region representation.
                if (isset($cncGroupAreas[$rawRegion]) && ! in_array($canonicalRegion, $allRegions, true)) {
                    $updates['region'] = count($areas) === count($allRegions) ? 'ALL' : ($areas[0] ?? null);
                }
            } elseif (in_array($role, [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR, 'LTO Manager', 'Supervisor'], true)) {
                if ($rawRegion === 'ALL') {
                    $areas = $allRegions;
                } elseif (in_array($canonicalRegion, $allRegions, true)) {
                    $areas = [$canonicalRegion];
                } else {
                    $areas = [];
                }
                $updates['accessible_areas'] = json_encode($areas);
            } elseif (in_array($role, ['Dealer Admin', 'Dealers', User::ROLE_GM], true)) {
                $areas = in_array($canonicalRegion, $allRegions, true) ? [$canonicalRegion] : [];
                $updates['accessible_areas'] = json_encode($areas);
            }

            if ($updates !== []) {
                DB::table('users')->where('id', $user->id)->update($updates);
            }
        }
    }

    public function down(): void
    {
        DB::table('users')
            ->where('role', 'Dealer Admin')
            ->update(['role' => 'Dealers']);

        if (Schema::hasColumn('users', 'accessible_areas')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('accessible_areas');
            });
        }
    }
};
