<?php

namespace App\Services;

use App\Jobs\SendBrowserPush;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoNotification;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\WebPushSubscription;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

class ProcessingNotifications
{
    private const SUBJECTS = [
        PaymentRequest::class => 'payment_request_id',
        AreaTransferRequest::class => 'area_transfer_request_id',
        LtoRecord::class => 'lto_record_id',
        CustomerTransmittal::class => 'customer_transmittal_id',
    ];

    private const REGIONAL_NOTIFICATION_ROLES = [
        User::ROLE_LTO_SUPERVISOR,
        'LTO Manager',
        'Supervisor',
        User::ROLE_LTO_STAFF,
        User::ROLE_DEALERS,
        User::ROLE_DEALERS_LEGACY,
        User::ROLE_GM,
    ];

    private const BRANCH_NOTIFICATION_ROLES = [
        User::ROLE_DEALERS,
        User::ROLE_DEALERS_LEGACY,
        User::ROLE_GM,
    ];

    public function __construct(
        private readonly LtoRequestWorkflow $workflow,
        private readonly CustomerTransmittalWorkflow $transmittals,
    ) {}

    public static function active(User $user): bool
    {
        return strtolower(trim((string) $user->status)) === 'active' && ! $user->must_change_password;
    }

    public function inbox(User $user): Builder
    {
        $query = LtoNotification::query()->where('user_id', $user->id)
            ->where('account_scope', $this->accountScope($user));

        if (! self::active($user)) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasRegionalNotificationScope()) {
            $region = $user->assignedArea();
            if ($region === null) {
                return $query->whereRaw('1 = 0');
            }

            $query->where('region', $region);
        } elseif ($user->isCNC()) {
            $cncAreas = $user->cncAreas();
            if ($cncAreas === []) {
                return $query->whereRaw('1 = 0');
            }

            $query->whereIn('region', $cncAreas);
        } else {
            $allowedAreas = $user->accessibleAreas();
            if ($allowedAreas === []) {
                return $query->whereRaw('1 = 0');
            }
            if (count($allowedAreas) < count(User::REGIONS)) {
                $query->whereIn('region', $allowedAreas);
            }
        }

        $subjectRows = (clone $query)->get(array_values(self::SUBJECTS));
        if ($subjectRows->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $idsByColumn = [];
        foreach (self::SUBJECTS as $column) {
            $ids = $subjectRows->pluck($column)->filter()->unique()->values()->all();
            if ($ids !== []) {
                $idsByColumn[$column] = $ids;
            }
        }

        if ($idsByColumn === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $inbox) use ($user, $idsByColumn) {
            foreach (self::SUBJECTS as $class => $column) {
                if (empty($idsByColumn[$column])) {
                    continue;
                }
                $visible = $this->visibleSubjects($user, $class);
                $qualifiedKey = $visible->getModel()->getQualifiedKeyName();
                $inbox->orWhereIn($column, $visible->whereIn($qualifiedKey, $idsByColumn[$column])->select($qualifiedKey));
            }
        });
    }

    public function send(
        Model $subject,
        string $kind,
        string $title,
        string $message,
        string $area,
        Closure $recipient,
        ?int $actor = null,
        ?string $event = null,
    ): void {
        $region = RfpRates::canonicalArea($area);
        if ($region === '') {
            return;
        }

        $column = self::SUBJECTS[$subject::class];
        $event ??= (string) Str::uuid();
        $time = now();
        $pushConfigured = WebPushService::configured();

        $this->candidateUsersQuery($region, $actor)
            ->chunkById(100, function ($users) use ($subject, $kind, $title, $message, $recipient, $region, $column, $event, $time, $pushConfigured) {
                $eligible = [];
                $candidateIds = [];
                foreach ($users as $user) {
                    if (! self::active($user)
                        || ! $user->canAccessArea($region)
                        || ! $recipient($user)) {
                        continue;
                    }
                    $scope = $this->accountScope($user);
                    $id = Uuid::uuid5(Uuid::NAMESPACE_URL, implode(':', [
                        'glps', $column, $subject->id, $user->id, $scope, $region, $kind, $event,
                    ]))->toString();
                    $eligible[] = [$user, $scope, $id];
                    $candidateIds[] = $id;
                }

                if ($eligible === []) {
                    return;
                }

                // Skip expensive per-user visibility subqueries for deterministic events already recorded (e.g. daily reminders).
                $alreadySent = array_flip(
                    LtoNotification::query()->whereKey($candidateIds)->pluck('id')->all()
                );

                $rows = [];
                $pushTargets = [];
                $scopeVisibilityCache = [];

                foreach ($eligible as [$user, $scope, $id]) {
                    if (isset($alreadySent[$id])) {
                        continue;
                    }

                    $cacheKey = $user->isLTOStaff() ? 'u:'.$user->id : 's:'.$scope;
                    if (! array_key_exists($cacheKey, $scopeVisibilityCache)) {
                        $scopeVisibilityCache[$cacheKey] = ($user->isITAdmin() && $user->hasAllAreaAccess())
                            || $this->visibleSubjects($user, $subject::class)->whereKey($subject->id)->exists();
                    }
                    if (! $scopeVisibilityCache[$cacheKey]) {
                        continue;
                    }

                    $rows[] = [
                        'id' => $id,
                        'user_id' => $user->id,
                        $column => $subject->id,
                        'account_scope' => $scope,
                        'region' => $region,
                        'kind' => $kind,
                        'title' => $title,
                        'message' => $message,
                        'created_at' => $time,
                        'updated_at' => $time,
                    ];

                    if ($pushConfigured) {
                        $pushTargets[$id] = $user->id;
                    }
                }

                $this->insertNotificationsBatch($rows, $pushTargets, $pushConfigured);
            });
    }

    /**
     * Batch-notify recipients for multiple vehicles in the same area, avoiding N*M user scans.
     *
     * @param  Collection<int, LtoRecord>  $vehicles
     * @param  callable(LtoRecord): string  $titleFor
     * @param  callable(LtoRecord): string  $messageFor
     */
    public function sendToVehicles(
        Collection $vehicles,
        string $kind,
        callable $titleFor,
        callable $messageFor,
        string $area,
        Closure $recipient,
        ?int $actor = null,
        ?string $event = null,
    ): void {
        if ($vehicles->isEmpty()) {
            return;
        }

        $region = RfpRates::canonicalArea($area);
        if ($region === '') {
            return;
        }

        $vehiclesById = $vehicles->keyBy('id');
        $vehicleIds = $vehiclesById->keys()->all();
        $column = self::SUBJECTS[LtoRecord::class];
        $time = now();
        $pushConfigured = WebPushService::configured();

        $this->candidateUsersQuery($region, $actor)
            ->chunkById(100, function ($users) use ($vehiclesById, $vehicleIds, $kind, $titleFor, $messageFor, $recipient, $region, $column, $event, $time, $pushConfigured) {
                $rows = [];
                $pushTargets = [];

                foreach ($users as $user) {
                    if (! self::active($user)
                        || ! $user->canAccessArea($region)
                        || ! $recipient($user)) {
                        continue;
                    }

                    $visibleIds = $this->visibleVehicles($user)
                        ->whereKey($vehicleIds)
                        ->pluck('lto_records.id')
                        ->all();

                    if ($visibleIds === []) {
                        continue;
                    }

                    $scope = $this->accountScope($user);
                    foreach ($visibleIds as $vehicleId) {
                        $vehicle = $vehiclesById->get($vehicleId);
                        if (! $vehicle) {
                            continue;
                        }

                        $itemEvent = $event ?? (string) Str::uuid();
                        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, implode(':', [
                            'glps', $column, $vehicle->id, $user->id, $scope, $region, $kind, $itemEvent,
                        ]))->toString();

                        $rows[] = [
                            'id' => $id,
                            'user_id' => $user->id,
                            $column => $vehicle->id,
                            'account_scope' => $scope,
                            'region' => $region,
                            'kind' => $kind,
                            'title' => $titleFor($vehicle),
                            'message' => $messageFor($vehicle),
                            'created_at' => $time,
                            'updated_at' => $time,
                        ];

                        if ($pushConfigured) {
                            $pushTargets[$id] = $user->id;
                        }
                    }
                }

                $this->insertNotificationsBatch($rows, $pushTargets, $pushConfigured);
            });
    }

    public function registrationDocumentsReady(PaymentRequest $request, User $actor): void
    {
        $request->getConnection()->afterCommit(function () use ($request, $actor) {
            try {
                $current = $request->fresh();
                if (! $current || $current->status !== 'Processing') {
                    return;
                }
                $area = RfpRates::canonicalArea((string) $current->from_region);
                $reference = $current->request_series_code ?: $current->rfp_number;
                $this->send($current, 'registration_documents', 'Registration documents uploaded',
                    "The OR and CR for a vehicle on {$reference} are on file.", $area,
                    fn (User $user) => $user->canAccessArea($area) && $user->can('upload-registration-documents'), $actor->id);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function retireReminders(Model $subject, array $actions = []): void
    {
        LtoNotification::query()->where(self::SUBJECTS[$subject::class], $subject->id)
            ->whereIn('kind', ['upcoming', 'ageing', ...$actions])->whereNull('read_at')->update(['read_at' => now()]);
    }

    /**
     * @param  class-string<Model>  $subjectClass
     * @param  list<int>  $subjectIds
     */
    public function retireRemindersMany(string $subjectClass, array $subjectIds, array $actions = []): void
    {
        if ($subjectIds === []) {
            return;
        }

        LtoNotification::query()
            ->whereIn(self::SUBJECTS[$subjectClass], $subjectIds)
            ->whereIn('kind', ['upcoming', 'ageing', ...$actions])
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    private function candidateUsersQuery(string $region, ?int $actor): Builder
    {
        $aliases = $this->workflow->areaAliases($region);

        return User::query()
            ->whereRaw('LOWER(TRIM(status)) = ?', ['active'])
            ->where('must_change_password', false)
            ->when($actor !== null, fn (Builder $query) => $query->whereKeyNot($actor))
            ->where(function (Builder $scope) use ($aliases) {
                $scope->whereNotIn('role', self::BRANCH_NOTIFICATION_ROLES)
                    ->orWhere(function (Builder $branchRole) use ($aliases) {
                        $branchRole->whereIn('role', self::BRANCH_NOTIFICATION_ROLES)
                            ->whereIn(DB::raw('UPPER(TRIM(region))'), $aliases);
                    });
            });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $pushTargets
     */
    private function insertNotificationsBatch(array $rows, array $pushTargets, bool $pushConfigured): void
    {
        if ($rows === []) {
            return;
        }

        $existingIds = [];
        if ($pushConfigured && $pushTargets !== []) {
            $existingIds = array_flip(
                LtoNotification::query()
                    ->whereKey(array_keys($pushTargets))
                    ->pluck('id')
                    ->all()
            );
        }

        LtoNotification::query()->insertOrIgnore($rows);

        if (! $pushConfigured || $pushTargets === []) {
            return;
        }

        $newTargets = array_diff_key($pushTargets, $existingIds);
        if ($newTargets === []) {
            return;
        }

        $subscriptionsByUser = WebPushSubscription::query()
            ->whereIn('user_id', array_values(array_unique($newTargets)))
            ->get(['id', 'user_id'])
            ->groupBy('user_id');

        foreach ($newTargets as $notificationId => $userId) {
            $subscriptions = $subscriptionsByUser->get($userId);
            if (! $subscriptions) {
                continue;
            }
            foreach ($subscriptions as $subscription) {
                SendBrowserPush::dispatch($subscription->id, $userId, $notificationId);
            }
        }
    }

    private function visibleSubjects(User $user, string $class): Builder
    {
        return match ($class) {
            PaymentRequest::class => $this->workflow->visibleRequests($user),
            AreaTransferRequest::class => $user->can('view-area-transfers')
                ? $this->workflow->visibleTransfers($user) : AreaTransferRequest::query()->whereRaw('1 = 0'),
            LtoRecord::class => $this->visibleVehicles($user),
            CustomerTransmittal::class => $user->can('view-customer-transmittals')
                ? $this->transmittals->visibleTransmittals($user) : CustomerTransmittal::query()->whereRaw('1 = 0'),
        };
    }

    private function visibleVehicles(User $user): Builder
    {
        $visible = $this->workflow->visibleRecords($user);
        if ($user->isDealers() || $user->isGM()) {
            $this->workflow->withoutInaccessiblePaymentRequests($visible, $user);
        }

        return $visible;
    }

    private function accountScope(User $user): string
    {
        $areaKey = $user->usesAreaCheckboxes()
            ? implode(',', $user->accessibleAreas())
            : $user->assignedArea();

        return hash('sha256', json_encode([$user->roleLabel(), $areaKey, $user->brand, $user->branch], JSON_THROW_ON_ERROR));
    }
}
