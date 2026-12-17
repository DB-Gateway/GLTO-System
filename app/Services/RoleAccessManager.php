<?php

namespace App\Services;

use App\Models\AccountAreaAccess;
use App\Models\DealershipBranch;
use App\Models\LtoReferenceOption;
use App\Models\User;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\WorkflowCache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/** Reads and writes the role/user area access tables used by the fee template Import/Export. */
class RoleAccessManager
{
    public const CNC_LABELS = [
        'LUZON' => 'CNC Luzon',
        'SOUTH LUZON' => 'CNC South Luzon',
        'NORTH LUZON' => 'CNC North Luzon',
        'VISMIN' => 'CNC VisMin',
    ];

    private const ACCOUNT_ROLE_ORDER = [
        User::ROLE_LTO_ADMIN => 1,
        User::ROLE_CENTRAL_ADMIN => 2,
        User::ROLE_CNC => 3,
        User::ROLE_CNC_STAFF => 4,
        User::ROLE_LTO_SUPERVISOR => 5,
        User::ROLE_LTO_STAFF => 6,
        User::ROLE_IT_ADMIN => 7,
    ];

    /** @return list<array{bu: string, branch: string, label: string, region: string, dealer_accounts: string}> */
    public static function dealers(): array
    {
        $dealerUsers = User::query()
            ->whereIn('role', User::dealerRoles())
            ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])
            ->orderBy('username')
            ->orderBy('name')
            ->get(['id', 'name', 'username', 'branch']);

        $accountsByBranchKey = [];
        foreach ($dealerUsers as $dealerUser) {
            if (! filled($dealerUser->branch)) {
                continue;
            }
            $canonical = VehicleBranches::find($dealerUser->branch)['branch'] ?? trim((string) $dealerUser->branch);
            $key = mb_strtoupper($canonical);
            $identifier = filled($dealerUser->username) ? (string) $dealerUser->username : (string) $dealerUser->name;
            $accountsByBranchKey[$key] ??= [];
            if (! in_array($identifier, $accountsByBranchKey[$key], true)) {
                $accountsByBranchKey[$key][] = $identifier;
            }
        }

        $entries = collect(VehicleBranches::buEntries())
            ->filter(fn (array $e) => $e['region'] !== null)
            ->map(function (array $e) use ($accountsByBranchKey) {
                $key = mb_strtoupper((string) $e['branch']);

                return [
                    'bu' => (string) $e['bu'],
                    'branch' => (string) $e['branch'],
                    'label' => (string) $e['business_unit'],
                    'region' => (string) $e['region'],
                    'dealer_accounts' => implode(', ', $accountsByBranchKey[$key] ?? []),
                ];
            });

        $seenBranches = $entries->pluck('branch')->map(fn ($b) => mb_strtoupper((string) $b))->flip()->all();

        foreach (VehicleBranches::dealerEntries() as $branchEntry) {
            $key = mb_strtoupper((string) $branchEntry['branch']);
            if (isset($seenBranches[$key]) || empty($branchEntry['region'])) {
                continue;
            }
            $entries->push([
                'bu' => (string) ($branchEntry['bu'] ?? ''),
                'branch' => (string) $branchEntry['branch'],
                'label' => (string) ($branchEntry['label'] ?? $branchEntry['branch']),
                'region' => (string) $branchEntry['region'],
                'dealer_accounts' => implode(', ', $accountsByBranchKey[$key] ?? []),
            ]);
            $seenBranches[$key] = true;
        }

        return $entries
            ->sortBy(fn (array $e) => $e['bu'].'|'.$e['label'], SORT_NATURAL)
            ->values()
            ->all();
    }

    /**
     * Per-user area access rows for ACCOUNTS ACCESS sheet (all active area-checkbox accounts).
     *
     * @return list<array{id: int, name: string, username: string, role: string, areas: list<string>}>
     */
    public static function userAccounts(): array
    {
        $roles = User::areaCheckboxRoles();

        return User::query()
            ->whereIn('role', $roles)
            ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])
            ->get()
            ->sortBy(function (User $u): array {
                return [
                    self::ACCOUNT_ROLE_ORDER[$u->role] ?? 99,
                    mb_strtolower((string) $u->name),
                    mb_strtolower((string) ($u->username ?? '')),
                    (int) $u->id,
                ];
            })
            ->map(fn (User $u): array => [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
                'username' => (string) ($u->username ?: $u->email ?: ('user#'.$u->id)),
                'role' => $u->roleLabel(),
                'areas' => $u->accessibleAreas(),
            ])
            ->values()
            ->all();
    }

    /** @return array<string, array{lto_admin: bool, central_admin: bool, cnc_groups: list<string>}> */
    public static function accounts(): array
    {
        $map = AccountAreaAccess::map();
        $rows = [];
        foreach (User::REGIONS as $area) {
            $rows[$area] = $map[$area] ?? ['lto_admin' => true, 'central_admin' => true, 'cnc_groups' => []];
        }

        return $rows;
    }

    public static function cncText(array $groups): string
    {
        $labels = [];
        foreach (User::CNC_GROUPS as $g) {
            if (in_array($g, $groups, true)) {
                $labels[] = self::CNC_LABELS[$g];
            }
        }

        return implode(' + ', $labels);
    }

    /** @return list<string>|null null when a token is not a known CNC group */
    public static function parseCnc(string $text): ?array
    {
        $groups = [];
        foreach (preg_split('/[+,\/;]/', $text) as $token) {
            $key = strtoupper(preg_replace('/[^A-Za-z]/', '', preg_replace('/^\s*CNC/i', '', trim($token))));
            if ($key === '') {
                continue;
            }
            $found = null;
            foreach (User::CNC_GROUPS as $g) {
                if (str_replace(' ', '', $g) === $key) {
                    $found = $g;
                }
            }
            if ($found === null) {
                return null;
            }
            $groups[] = $found;
        }

        return array_values(array_unique($groups));
    }

    public static function normalizeAccountRole(string $raw): ?string
    {
        $clean = strtolower(trim(preg_replace('/\s+/', ' ', $raw) ?? ''));

        return match ($clean) {
            'itadmin', 'it admin' => User::ROLE_IT_ADMIN,
            'lto admin', 'ltoadmin' => User::ROLE_LTO_ADMIN,
            'central admin', 'centraladmin' => User::ROLE_CENTRAL_ADMIN,
            'cnc', 'c&c', 'credit and collection', 'cnc (credit and collection)' => User::ROLE_CNC,
            'cnc staff', 'c&c staff', 'credit and collection staff' => User::ROLE_CNC_STAFF,
            'lto supervisor', 'lto manager', 'supervisor' => User::ROLE_LTO_SUPERVISOR,
            'lto staff' => User::ROLE_LTO_STAFF,
            default => null,
        };
    }

    public static function deriveBranchForAccountRole(string $role, array $areas, ?string $existingBranch = null): ?string
    {
        $isAll = count($areas) === count(User::REGIONS);

        if (in_array($role, [User::ROLE_CNC, User::ROLE_CNC_STAFF, User::ROLE_CENTRAL_ADMIN], true)) {
            return null;
        }

        if (in_array($role, [User::ROLE_LTO_ADMIN, User::ROLE_IT_ADMIN], true)) {
            return filled($existingBranch) ? $existingBranch : 'Head Office';
        }

        if (in_array($role, [User::ROLE_LTO_STAFF, User::ROLE_LTO_SUPERVISOR], true)) {
            if (count($areas) === 1) {
                return 'LTO '.$areas[0].' Department';
            }
            if ($isAll) {
                return 'All Areas LTO Department';
            }
            if ($areas !== []) {
                return 'LTO Multi-Area Department';
            }

            return null;
        }

        return $existingBranch;
    }

    public static function createDealerBranch(string $branchName, string $label, string $brand, string $region): void
    {
        $cleanBranch = trim($branchName);
        $cleanLabel = trim($label) !== '' ? trim($label) : $cleanBranch;
        $normalizedBrand = VehicleBrands::normalize($brand);

        DealershipBranch::query()->updateOrCreate(
            ['branch' => $cleanBranch],
            [
                'region' => $region,
                'brand' => $normalizedBrand,
                'label' => $cleanLabel,
            ]
        );

        try {
            if (Schema::hasTable('lto_reference_options')) {
                LtoReferenceOption::firstOrCreate(['field' => 'branch', 'value' => $cleanBranch]);
                if ($normalizedBrand !== '') {
                    LtoReferenceOption::firstOrCreate(['field' => 'brand', 'value' => $normalizedBrand]);
                }
            }
        } catch (\Throwable $e) {
            // Optional reference option sync
        }

        VehicleBranches::clearCache();
        WorkflowCache::bump();
    }

    public static function createDealerAdminAccount(string $name, string $username, string $branch, string $brand, string $region): User
    {
        $cleanUsername = trim($username);
        $cleanName = trim($name) !== '' ? trim($name) : trim($branch);
        $entry = VehicleBranches::find($branch);
        $canonicalBranch = $entry['label'] ?? $entry['branch'] ?? trim($branch);
        $canonicalBrand = VehicleBrands::normalize($brand !== '' ? $brand : ($entry['brand'] ?? ''));

        $existing = User::query()
            ->whereRaw('LOWER(TRIM(username)) = ?', [mb_strtolower($cleanUsername)])
            ->first();
        if ($existing) {
            return self::updateDealerAdminAccount($existing->id, $cleanUsername, $cleanName, $canonicalBranch, $canonicalBrand, $region) ?? $existing;
        }

        $user = User::create([
            'name' => $cleanName,
            'username' => $cleanUsername,
            'email' => null,
            'role' => User::ROLE_DEALERS,
            'brand' => $canonicalBrand !== '' ? $canonicalBrand : null,
            'branch' => $canonicalBranch,
            'region' => $region,
            'accessible_areas' => [$region],
            'status' => 'active',
            'password' => Hash::make(User::defaultPasswordForRole(User::ROLE_DEALERS)),
            'must_change_password' => false,
        ]);

        AccountAreaAccess::flush();
        WorkflowCache::bump();

        return $user;
    }

    public static function updateDealerAdminAccount(
        int $userId,
        string $username,
        string $name,
        string $branch,
        string $brand,
        string $region
    ): ?User {
        $user = User::query()->find($userId);
        if (! $user || ! $user->isDealers()) {
            return null;
        }

        $entry = VehicleBranches::find($branch);
        $canonicalBranch = $entry['label'] ?? $entry['branch'] ?? trim($branch);
        $canonicalBrand = VehicleBrands::normalize($brand !== '' ? $brand : ($entry['brand'] ?? (string) $user->brand));

        $updates = [
            'username' => trim($username),
            'role' => User::ROLE_DEALERS,
            'brand' => $canonicalBrand !== '' ? $canonicalBrand : $user->brand,
            'branch' => $canonicalBranch,
            'region' => $region,
            'accessible_areas' => [$region],
            'status' => 'active',
        ];
        if (trim($name) !== '') {
            $updates['name'] = trim($name);
        }

        $user->update($updates);
        AccountAreaAccess::flush();
        WorkflowCache::bump();

        return $user->fresh();
    }

    public static function saveDealerArea(string $branchName, string $region): void
    {
        $entry = VehicleBranches::find($branchName);
        if (! $entry || $entry['region'] === $region) {
            return;
        }

        DealershipBranch::query()->updateOrCreate(
            ['branch' => $entry['branch']],
            ['region' => $region, 'brand' => $entry['brand'], 'label' => $entry['label'] ?? $entry['branch']]
        );

        // Dealer-side accounts follow their branch's area.
        User::query()
            ->whereIn('role', [...User::dealerRoles(), User::ROLE_GM, User::ROLE_DEALER_GM])
            ->whereIn('branch', VehicleBranches::namesFor($entry['branch']))
            ->get()
            ->each(fn (User $user) => $user->update([
                'region' => $region,
                'accessible_areas' => [$region],
            ]));

        VehicleBranches::clearCache();
        WorkflowCache::bump();
    }

    /** Create a new area-checkbox user account from ACCOUNTS ACCESS import. */
    public static function createUserAccount(string $name, string $username, string $role, array $areas): User
    {
        $cleanUsername = trim($username);
        $cleanName = trim($name);
        $normalized = User::normalizeAccessibleAreas($areas);
        $branch = self::deriveBranchForAccountRole($role, $normalized, null);

        $existing = User::query()
            ->whereRaw('LOWER(TRIM(username)) = ?', [mb_strtolower($cleanUsername)])
            ->first();
        if ($existing) {
            self::saveUserAccount($existing->id, $cleanName, $role, $normalized);

            return $existing->fresh();
        }

        $user = User::create([
            'name' => $cleanName,
            'username' => $cleanUsername,
            'email' => null,
            'role' => $role,
            'brand' => null,
            'branch' => $branch,
            'accessible_areas' => $normalized,
            'status' => 'active',
            'password' => Hash::make(User::defaultPasswordForRole($role)),
            'must_change_password' => false,
        ]);

        self::syncLegacyAdminAreaAccess($user);
        AccountAreaAccess::flush();
        WorkflowCache::bump();

        return $user;
    }

    /** Update an existing area-checkbox user account's name, role, and area checkboxes from ACCOUNTS ACCESS import. */
    public static function saveUserAccount(int $userId, ?string $name, ?string $role, array $areas): void
    {
        $user = User::query()->find($userId);
        if (! $user || ! $user->usesAreaCheckboxes()) {
            return;
        }

        $previousRole = $user->roleLabel();
        $targetRole = filled($role) ? (string) $role : $user->role;
        $normalized = User::normalizeAccessibleAreas($areas);

        $updates = [
            'role' => $targetRole,
            'accessible_areas' => $normalized,
            'brand' => null,
            'branch' => self::deriveBranchForAccountRole($targetRole, $normalized, $user->branch),
            'status' => 'active',
        ];
        if (filled($name)) {
            $updates['name'] = trim((string) $name);
        }

        // If the role changed and the account still uses its previous role's default password, sync to the new role default.
        if ($previousRole !== $targetRole && $targetRole !== User::ROLE_IT_ADMIN) {
            $previousDefault = User::defaultPasswordForRole($previousRole);
            if (Hash::check($previousDefault, (string) $user->password)) {
                $updates['password'] = Hash::make(User::defaultPasswordForRole($targetRole));
                $updates['must_change_password'] = false;
            }
        }

        $user->update($updates);
        $fresh = $user->fresh();
        if ($fresh) {
            self::syncLegacyAdminAreaAccess($fresh);
        }

        AccountAreaAccess::flush();
        WorkflowCache::bump();
    }

    private static function syncLegacyAdminAreaAccess(User $user): void
    {
        // Keep legacy account_area_access table aligned for LTO Admin / Central Admin roles.
        if (! Schema::hasTable('account_area_access') || ! ($user->isLTOAdmin() || $user->isCentralAdmin())) {
            return;
        }

        $column = $user->isLTOAdmin() ? 'lto_admin' : 'central_admin';
        $roleUsers = User::query()
            ->where('role', $user->role)
            ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])
            ->get();

        foreach (User::REGIONS as $area) {
            $anyAllows = $roleUsers->contains(fn (User $u) => $u->canAccessArea($area));
            AccountAreaAccess::query()->updateOrCreate(
                ['area' => $area],
                [$column => $anyAllows]
            );
        }
    }

    public static function saveAccountRow(string $area, bool $ltoAdmin, bool $centralAdmin, array $cncGroups): void
    {
        AccountAreaAccess::query()->updateOrCreate(['area' => $area], [
            'lto_admin' => $ltoAdmin,
            'central_admin' => $centralAdmin,
            'cnc_groups' => array_values($cncGroups),
        ]);
        AccountAreaAccess::flush();
        WorkflowCache::bump();
    }
}
