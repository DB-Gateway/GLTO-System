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

    public const ROLE_DEALERS = 'Dealers';

    public const ROLE_DEALER_GM = 'Dealer GM';

    public const ROLE_CENTRAL_ADMIN = 'Central Admin';

    public const ROLE_CNC = 'CNC';

    public const ROLE_GM = 'GM';

    public const CNC_LUZON = 'LUZON';

    public const CNC_VISMIN = 'VISMIN';

    public const CNC_AREAS = [
        self::CNC_LUZON => ['NCR', 'SOUTH LUZON', 'NORTH LUZON', 'PALAWAN', 'ISABELA', 'CAMARINES SUR'],
        self::CNC_VISMIN => ['NEGROS', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU'],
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
            self::ROLE_GM,
        ];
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
            'lto_table_preferences' => 'array',
            'table_preferences' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if (! $user->isLTOStaff()) {
                if ($user->staff_code !== null) {
                    $user->staff_code = null;
                }

                return;
            }

            if (! $user->exists || ! $user->staff_code || $user->isDirty(['region', 'role'])) {
                $connection = $user->getConnection();
                $region = (string) $user->region;
                $user->staff_code = $connection->transaction(function () use ($connection, $region) {
                    // A separate counter keeps codes stable and prevents reuse after deletion.
                    $connection->table('staff_code_sequences')->insertOrIgnore([
                        'region' => $region, 'last_number' => 0,
                    ]);
                    $sequence = $connection->table('staff_code_sequences')->where('region', $region);
                    $number = $sequence->lockForUpdate()->value('last_number') + 1;
                    $connection->table('staff_code_sequences')->where('region', $region)
                        ->update(['last_number' => $number]);

                    return 'S'.$number;
                });
            }
        });
    }

    public function staffLabel(): string
    {
        return $this->isLTOStaff() && $this->staff_code
            ? $this->staff_code.' - '.($this->assignedArea() ?: 'Unassigned area')
            : 'Unassigned';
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

    public function isLTOManager(): bool
    {
        return $this->isLTOSupervisor();
    }

    public function isLTOStaff(): bool
    {
        return $this->role === self::ROLE_LTO_STAFF;
    }

    public function hasRegionalNotificationScope(): bool
    {
        return $this->isLTOSupervisor() || $this->isLTOStaff() || $this->isDealers() || $this->isGM();
    }

    public function assignedArea(): ?string
    {
        $area = RfpRates::canonicalArea((string) $this->region);

        return in_array($area, self::REGIONS, true) ? $area : null;
    }

    public static function cncGroupForArea(?string $area): ?string
    {
        $canonical = RfpRates::canonicalArea((string) $area);
        foreach (self::CNC_AREAS as $group => $areas) {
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
        return $this->role === self::ROLE_DEALERS;
    }

    public function isDealerGM(): bool
    {
        return $this->role === self::ROLE_DEALER_GM;
    }

    public function isCentralAdmin(): bool
    {
        return $this->role === self::ROLE_CENTRAL_ADMIN;
    }

    /** Dealer-facing, brand-wide read access with dealer receipt status displays. */
    public function isDealerPortalViewer(): bool
    {
        return $this->isDealers() || $this->isCentralAdmin() || $this->isGM();
    }

    public function isBrandScopedViewer(): bool
    {
        return $this->isCentralAdmin();
    }

    public function isGM(): bool
    {
        return $this->role === self::ROLE_GM;
    }

    public function isCNC(): bool
    {
        return $this->role === self::ROLE_CNC;
    }

    public function cncGroup(): ?string
    {
        $group = strtoupper(trim((string) $this->region));

        return $this->isCNC() && isset(self::CNC_AREAS[$group]) ? $group : null;
    }

    /** @return list<string> */
    public function cncAreas(): array
    {
        return self::CNC_AREAS[$this->cncGroup()] ?? [];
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

    public function createdRecords(): HasMany
    {
        return $this->hasMany(LtoRecord::class, 'created_by');
    }

    public function paymentRequests(): HasMany
    {
        return $this->hasMany(PaymentRequest::class, 'requested_by');
    }

    public function requestedTransfers(): HasMany
    {
        return $this->hasMany(AreaTransferRequest::class, 'requested_by');
    }

    public function respondedTransfers(): HasMany
    {
        return $this->hasMany(AreaTransferRequest::class, 'responded_by');
    }
}
