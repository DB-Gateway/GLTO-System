<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\RfpRates;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_IT_ADMIN = 'ITAdmin';

    public const ROLE_LTO_SUPERVISOR = 'LTO Supervisor';

    // Backwards compatibility alias
    public const ROLE_LTO_MANAGER = self::ROLE_LTO_SUPERVISOR;

    public const ROLE_LTO_STAFF = 'LTO Staff';

    public const ROLE_LTO_ADMIN = 'LTO Admin';

    public const ROLE_DEALERS = 'Dealer Admin';

    public const ROLE_DEALERS_LEGACY = 'Dealers';

    public const ROLE_DEALER_GM = 'Dealer GM';

    public const ROLE_CENTRAL_ADMIN = 'Central Admin';

    public const ROLE_CNC = 'CNC';

    public const ROLE_CNC_STAFF = 'CNC Staff';

    public const ROLE_GM = 'GM';

    public const CNC_LUZON = 'LUZON';

    public const CNC_VISMIN = 'VISMIN';

    public const CNC_GROUPS = [self::CNC_LUZON, 'SOUTH LUZON', 'NORTH LUZON', self::CNC_VISMIN];

    /** Fallback only; the live mapping is edited under Fees > Role Access (account_area_access). */
    public const CNC_AREAS = [
        self::CNC_LUZON => ['NCR', 'SOUTH LUZON', 'NORTH LUZON', 'ISABELA'],
        'SOUTH LUZON' => ['SOUTH LUZON'],
        'NORTH LUZON' => ['NORTH LUZON', 'ISABELA'],
        self::CNC_VISMIN => ['PALAWAN', 'NEGROS', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMARINES SUR'],
    ];

    public const REGIONS = [
        'NCR',
        'SOUTH LUZON',
        'NORTH LUZON',
        'PALAWAN',
        'NEGROS',
        'ISABELA',
        'CAGAYAN DE ORO',
        'DAVAO',
        'CEBU',
        'CAMARINES SUR',
    ];

    public const DEALER_REGIONS = self::REGIONS;

    protected $attributes = [
        'role' => self::ROLE_LTO_STAFF,
    ];

    public static function getRoles(): array
    {
        return [
            self::ROLE_IT_ADMIN,
            self::ROLE_LTO_SUPERVISOR,
            self::ROLE_LTO_STAFF,
            self::ROLE_LTO_ADMIN,
            self::ROLE_DEALERS,
            self::ROLE_CENTRAL_ADMIN,
            self::ROLE_CNC,
            self::ROLE_CNC_STAFF,
            self::ROLE_GM,
        ];
    }

    /** @return list<string> */
    public static function dealerRoles(): array
    {
        return [self::ROLE_DEALERS, self::ROLE_DEALERS_LEGACY];
    }

    /** @return list<string> */
    public static function areaCheckboxRoles(): array
    {
        return [
            self::ROLE_IT_ADMIN,
            self::ROLE_LTO_SUPERVISOR,
            self::ROLE_LTO_STAFF,
            self::ROLE_LTO_ADMIN,
            self::ROLE_CENTRAL_ADMIN,
            self::ROLE_CNC,
            self::ROLE_CNC_STAFF,
        ];
    }

    /** @param array<int, mixed>|null $areas @return list<string> */
    public static function normalizeAccessibleAreas(?array $areas): array
    {
        if (! is_array($areas)) {
            return [];
        }

        $selected = [];
        foreach ($areas as $area) {
            if (! is_scalar($area)) {
                continue;
            }
            $canonical = RfpRates::canonicalArea((string) $area);
            if (in_array($canonical, self::REGIONS, true)) {
                $selected[$canonical] = true;
            }
        }

        return array_values(array_filter(self::REGIONS, static fn (string $region): bool => isset($selected[$region])));
    }

    public static function defaultPasswordForRole(string $role): string
    {
        $label = $role === self::ROLE_DEALERS_LEGACY ? self::ROLE_DEALERS : $role;
        $compact = preg_replace('/\s+/', '', trim($label)) ?? trim($label);

        return 'Gateway'.$compact.'2026';
    }

    public function defaultTemporaryPassword(): string
    {
        return self::defaultPasswordForRole($this->roleLabel());
    }

    public static function getRegions(): array
    {
        return self::REGIONS;
    }

    public static function getDealerRegions(): array
    {
        return self::DEALER_REGIONS;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'role',
        'brand',
        'branch',
        'region',
        'accessible_areas',
        'status',
        'password',
        'must_change_password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'accessible_areas' => 'array',
            'lto_table_preferences' => 'array',
            'table_preferences' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->role === self::ROLE_DEALERS_LEGACY) {
                $user->role = self::ROLE_DEALERS;
            }

            if ($user->isDirty('accessible_areas') && $user->accessible_areas !== null) {
                $normalized = self::normalizeAccessibleAreas($user->accessible_areas);
                $user->accessible_areas = $normalized;

                if ($user->isCentralAdmin()) {
                    $user->region = null;
                } elseif ($user->usesAreaCheckboxes()) {
                    $user->region = count($normalized) === count(self::REGIONS)
                        ? 'ALL'
                        : ($normalized[0] ?? null);
                } elseif ($user->isBranchScopedRole() && $normalized !== []) {
                    $user->region = $normalized[0];
                }
            } elseif ($user->isDirty('region') && ! $user->isDirty('accessible_areas') && $user->accessible_areas !== null) {
                $rawRegion = strtoupper(trim((string) ($user->region ?? '')));
                $canonical = $rawRegion !== '' ? RfpRates::canonicalArea($rawRegion) : '';
                if ($user->isBranchScopedRole()) {
                    $user->accessible_areas = in_array($canonical, self::REGIONS, true) ? [$canonical] : [];
                } elseif ($user->isLTOStaff() || $user->isLTOSupervisor() || $user->isCNC()) {
                    if ($rawRegion === 'ALL') {
                        $user->accessible_areas = self::REGIONS;
                    } elseif (in_array($canonical, self::REGIONS, true)) {
                        $user->accessible_areas = [$canonical];
                    } else {
                        $user->accessible_areas = [];
                    }
                }
            }

            if (! $user->isLTOStaff()) {
                if ($user->staff_code !== null) {
                    $user->staff_code = null;
                }

                return;
            }

            if (! $user->exists || ! $user->staff_code || $user->isDirty(['region', 'role'])) {
                $connection = $user->getConnection();
                $region = (string) ($user->region ?: 'ALL');
                $user->staff_code = $connection->transaction(function () use ($connection, $region, $user) {
                    // A separate counter keeps codes stable and prevents reuse after deletion.
                    $connection->table('staff_code_sequences')->insertOrIgnore([
                        'region' => $region, 'last_number' => 0,
                    ]);
                    $sequence = $connection->table('staff_code_sequences')->where('region', $region);
                    $number = ((int) $sequence->lockForUpdate()->value('last_number')) + 1;
                    while ($connection->table('users')
                        ->where('region', $region)
                        ->where('staff_code', 'S'.$number)
                        ->when($user->exists, fn ($q) => $q->where('id', '!=', $user->id))
                        ->exists()) {
                        $number++;
                    }
                    $connection->table('staff_code_sequences')->where('region', $region)
                        ->update(['last_number' => $number]);

                    return 'S'.$number;
                }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);
            }
        });
    }

    public function staffLabel(): string
    {
        if (! $this->isLTOStaff() || ! $this->staff_code) {
            return 'Unassigned';
        }

        $areas = $this->accessibleAreas();
        if (count($areas) === count(self::REGIONS)) {
            return $this->staff_code.' - All Areas';
        }
        if (count($areas) === 1) {
            return $this->staff_code.' - '.$areas[0];
        }
        if (count($areas) > 1) {
            $preview = implode(', ', array_slice($areas, 0, 2));
            $extra = count($areas) > 2 ? ' +'.(count($areas) - 2) : '';

            return $this->staff_code.' - '.$preview.$extra;
        }

        return $this->staff_code.' - Unassigned area';
    }

    public function profilePhotoUrl(): ?string
    {
        if (! $this->profile_photo_path) {
            return null;
        }

        $cleanPath = ltrim(str_replace('\\', '/', $this->profile_photo_path), '/');
        $cleanPath = preg_replace('#^(public|storage)/+#i', '', $cleanPath);

        return asset('storage/'.$cleanPath);
    }

    public function isITAdmin(): bool
    {
        return $this->role === self::ROLE_IT_ADMIN;
    }

    public function isLTOSupervisor(): bool
    {
        return in_array($this->role, [self::ROLE_LTO_SUPERVISOR, 'LTO Manager', 'Supervisor'], true);
    }

    public function isLTOStaff(): bool
    {
        return $this->role === self::ROLE_LTO_STAFF;
    }

    public function hasRegionalNotificationScope(): bool
    {
        if ($this->isDealers() || $this->isGM()) {
            return true;
        }

        if ($this->isLTOSupervisor() || $this->isLTOStaff()) {
            return count($this->accessibleAreas()) === 1;
        }

        return false;
    }

    public function usesAreaCheckboxes(): bool
    {
        return ! ($this->isDealers() || $this->isGM() || $this->isDealerGM());
    }

    public function isBranchScopedRole(): bool
    {
        return $this->isDealers() || $this->isGM();
    }

    public function roleLabel(): string
    {
        return $this->isDealers() ? self::ROLE_DEALERS : (string) $this->role;
    }

    public function assignedArea(): ?string
    {
        if ($this->isCentralAdmin() || $this->isCNC() || $this->isITAdmin() || $this->isLTOAdmin()) {
            return null;
        }

        if ($this->isLTOStaff() || $this->isLTOSupervisor()) {
            $areas = $this->accessibleAreas();

            return count($areas) === 1 ? $areas[0] : null;
        }

        $area = RfpRates::canonicalArea((string) $this->region);

        if (! in_array($area, self::REGIONS, true)) {
            return null;
        }

        return $area;
    }

    /** Whether this account may work in the area (per-user accessible_areas or fallback). */
    public function canAccessArea(?string $area): bool
    {
        if ($area === null || trim($area) === '') {
            return true;
        }

        $canonical = RfpRates::canonicalArea($area);

        return in_array($canonical, $this->accessibleAreas(), true);
    }

    public function hasAllAreaAccess(): bool
    {
        return count($this->accessibleAreas()) === count(self::REGIONS);
    }

    public function areaAccessSummary(): string
    {
        if ($this->isDealers() || $this->isGM()) {
            return $this->assignedArea() ?: 'Unassigned';
        }

        $areas = $this->accessibleAreas();
        if (count($areas) === count(self::REGIONS)) {
            return 'All Areas';
        }

        return $areas === [] ? 'No Areas Assigned' : implode(', ', $areas);
    }

    /** @return list<string> */
    public function accessibleAreas(): array
    {
        if ($this->isDealerGM()) {
            return self::REGIONS;
        }

        if ($this->isDealers() || $this->isGM()) {
            $area = $this->assignedArea();

            return $area !== null ? [$area] : [];
        }

        if ($this->accessible_areas !== null) {
            return self::normalizeAccessibleAreas($this->accessible_areas);
        }

        if ($this->isITAdmin()) {
            return self::REGIONS;
        }

        if ($this->isLTOAdmin()) {
            return array_values(array_filter(self::REGIONS, fn ($a) => AccountAreaAccess::roleAllowsArea('lto_admin', $a)));
        }

        if ($this->isCentralAdmin()) {
            return array_values(array_filter(self::REGIONS, fn ($a) => AccountAreaAccess::roleAllowsArea('central_admin', $a)));
        }

        if ($this->isCNC()) {
            $raw = strtoupper(trim((string) $this->region));
            if ($raw === 'ALL') {
                return self::REGIONS;
            }
            $canonical = RfpRates::canonicalArea($raw);
            if (in_array($canonical, self::REGIONS, true)) {
                return [$canonical];
            }
            $group = $this->cncGroup();
            if ($group !== null) {
                return (AccountAreaAccess::cncAreaMap() ?? self::CNC_AREAS)[$group] ?? [];
            }

            return [];
        }

        if ($this->isLTOStaff() || $this->isLTOSupervisor()) {
            $raw = strtoupper(trim((string) $this->region));
            if ($raw === 'ALL') {
                return self::REGIONS;
            }
            $canonical = RfpRates::canonicalArea($raw);

            return in_array($canonical, self::REGIONS, true) ? [$canonical] : [];
        }

        return self::REGIONS;
    }

    public static function cncGroupForArea(?string $area): ?string
    {
        $canonical = RfpRates::canonicalArea((string) $area);
        foreach ((AccountAreaAccess::cncAreaMap() ?? self::CNC_AREAS) as $group => $areas) {
            if (in_array($canonical, $areas, true)) {
                return $group;
            }
        }

        return null;
    }

    public function assignedCncGroup(): ?string
    {
        if ($this->isCNC()) {
            return $this->cncGroup();
        }

        $area = $this->assignedArea() ?: \App\Support\VehicleBranches::areaFor($this->branch);

        return self::cncGroupForArea($area);
    }

    public function designatedLtoDepartment(): ?string
    {
        $area = $this->assignedArea() ?: \App\Support\VehicleBranches::areaFor($this->branch);

        return $area ? 'LTO '.$area.' Department' : null;
    }

    public function isLTOAdmin(): bool
    {
        return $this->role === self::ROLE_LTO_ADMIN;
    }

    public function isLtoUser(): bool
    {
        return $this->isLTOStaff() || $this->isLTOSupervisor() || $this->isLTOAdmin();
    }

    public function isDealers(): bool
    {
        return in_array($this->role, [self::ROLE_DEALERS, self::ROLE_DEALERS_LEGACY], true);
    }

    public function isDealerAdmin(): bool
    {
        return $this->isDealers();
    }

    public function isDealerGM(): bool
    {
        return $this->role === self::ROLE_DEALER_GM;
    }

    public function isCentralAdmin(): bool
    {
        return $this->role === self::ROLE_CENTRAL_ADMIN;
    }

    /** Dealer-facing access with dealer receipt status displays. */
    public function isDealerPortalViewer(): bool
    {
        return $this->isDealers() || $this->isCentralAdmin() || $this->isGM();
    }

    public function isBrandScopedViewer(): bool
    {
        return false;
    }

    public function isGM(): bool
    {
        return $this->role === self::ROLE_GM;
    }

    public function isCNC(): bool
    {
        return in_array($this->role, [self::ROLE_CNC, self::ROLE_CNC_STAFF], true);
    }

    public function isCncStaff(): bool
    {
        return $this->role === self::ROLE_CNC_STAFF;
    }

    public function cncGroup(): ?string
    {
        $group = strtoupper(trim((string) $this->region));

        return $this->isCNC() && isset(self::CNC_AREAS[$group]) ? $group : null;
    }

    /** @return list<string> */
    public function cncAreas(): array
    {
        if (! $this->isCNC()) {
            return [];
        }

        return $this->accessibleAreas();
    }

    public function transmittalLabel(): string
    {
        return 'Transmittal';
    }

    public function canEditFees(): bool
    {
        return strtolower(trim((string) $this->status)) === 'active'
            && $this->isLTOAdmin();
    }

    public function canViewRfpFees(): bool
    {
        return ! ($this->isDealers() || $this->isGM() || $this->isLTOAdmin() || $this->isDealerGM() || $this->isCentralAdmin() || $this->isCNC());
    }

    public function canManageStaff(): bool
    {
        return $this->isITAdmin();
    }

    public function canProcessLTO(): bool
    {
        return in_array($this->role, [self::ROLE_IT_ADMIN, self::ROLE_LTO_SUPERVISOR, 'LTO Manager', self::ROLE_LTO_STAFF], true);
    }

    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class, 'requested_by');
    }
}
