<?php

namespace App\Providers;

use App\Models\AccountAreaAccess;
use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Observers\LtoWorkflowObserver;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use App\Support\SchemaCache;
use App\Support\VehicleBranches;
use App\Support\WorkflowCache;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Prohibit destructive database commands (migrate:fresh, db:wipe, migrate:reset)
        // unless explicitly authorized by the developer with ALLOW_DESTRUCTIVE_DATABASE_COMMANDS=true.
        DB::prohibitDestructiveCommands(
            ! $this->app->runningUnitTests() && ! filter_var(env('ALLOW_DESTRUCTIVE_DATABASE_COMMANDS', false), FILTER_VALIDATE_BOOLEAN)
        );

        // Strict guard: Tests are strictly restricted to SQLite :memory: to safeguard the MySQL database.
        if ($this->app->runningUnitTests()) {
            $default = config('database.default');
            $database = config("database.connections.{$default}.database");

            if ($default !== 'sqlite' || ($database !== ':memory:' && ! str_contains((string) $database, 'test'))) {
                throw new \RuntimeException(
                    "DATABASE INTEGRITY GUARD: Unit tests attempted to run against connection [{$default}] with database [{$database}]. "
                    . "Tests are restricted strictly to SQLite in-memory to prevent development data loss."
                );
            }
        }

        Paginator::defaultView('pagination.gls');

        PaymentRequest::observe(LtoWorkflowObserver::class);
        AreaTransferRequest::observe(LtoWorkflowObserver::class);
        CustomerTransmittal::observe(LtoWorkflowObserver::class);
        LtoRecord::observe(LtoWorkflowObserver::class);

        $this->app['events']->listen(RequestHandled::class, static function (): void {
            RfpRates::flushCache();
            VehicleFeeCatalog::flushCache();
            WorkflowCache::flushRequestMemo();
            SchemaCache::flush();
            \App\Services\RegistrationDocumentAcceptance::flushHashMemo();
        });

        $this->app['events']->listen(MigrationsEnded::class, static function (): void {
            RfpRates::flushCache();
            VehicleFeeCatalog::flushCache();
            RfpRates::invalidateModelFeeSyncCache();
            VehicleBranches::clearCache();
            AccountAreaAccess::flush();
            SchemaCache::flush();
            WorkflowCache::bump();
        });

        DB::listen(static function (QueryExecuted $query): void {
            $raw = $query->sql;
            if ($raw === '') {
                return;
            }
            $c0 = $raw[0];
            if (($c0 === 's' || $c0 === 'S') && isset($raw[1]) && ($raw[1] === 'e' || $raw[1] === 'E' || $raw[1] === 'h' || $raw[1] === 'H' || $raw[1] === 'a' || $raw[1] === 'A')) {
                return;
            }
            $sql = ltrim($raw, " \t\n\r\0\x0B(");
            $head = strtoupper(substr($sql, 0, 7));
            if (str_starts_with($head, 'SELECT')
                || str_starts_with($head, 'PRAGMA')
                || str_starts_with($head, 'SHOW')
                || str_starts_with($head, 'EXPLAIN')
                || str_starts_with($head, 'BEGIN')
                || str_starts_with($head, 'COMMIT')
                || str_starts_with($head, 'ROLLBAC')
                || str_starts_with($head, 'SAVEPOI')
                || str_starts_with($head, 'RELEASE')) {
                return;
            }

            $lower = strtolower($sql);
            if (str_contains($lower, 'account_area_access')) {
                AccountAreaAccess::flush();
            }
            if (str_contains($lower, 'dealership_branches')) {
                VehicleBranches::clearCache();
            }
            if (str_starts_with($head, 'DROP')
                || str_starts_with($head, 'ALTER')
                || str_starts_with($head, 'CREATE')) {
                SchemaCache::flush();
            }
            if (! str_contains($lower, 'cache')
                && (WorkflowCache::touchesWatchedTable($lower)
                    || str_starts_with($head, 'DROP')
                    || str_starts_with($head, 'ALTER')
                    || str_starts_with($head, 'TRUNCAT'))) {
                WorkflowCache::bump();
            }

            if (str_contains($lower, 'area_fee_rates')
                || str_contains($lower, 'scoped_fee_rates')
                || str_contains($lower, 'fee_payees')
                || str_contains($lower, 'model_fee_references')
                || str_contains($lower, 'fee_model_aliases')
                || str_contains($lower, 'excluded_fee_models')
                || str_starts_with($head, 'DROP')
                || str_starts_with($head, 'ALTER')
                || str_starts_with($head, 'CREATE')) {
                RfpRates::flushCache();
                VehicleFeeCatalog::flushCache();
                if (! str_contains($lower, 'cache')) {
                    RfpRates::invalidateModelFeeSyncCache();
                }
            }
        });

        Gate::define('reset-lto-data', fn (User $user) => $user->isITAdmin() && $user->status === 'active');

        $active = fn (User $user) => strtolower(trim((string) $user->status)) === 'active';

        Gate::define('backup-database', fn (User $user) => $active($user) && $user->isITAdmin());

        Gate::define('administer-processing-records', fn (User $user) => $active($user) && $user->isITAdmin());

        Gate::define('create-payment-requests', fn (User $user) => $active($user) && ($user->isLTOStaff() || $user->isLTOSupervisor()));
        Gate::define('manage-vehicle-records', fn (User $user) => $active($user) && ($user->isLTOStaff() || $user->isLTOSupervisor()));
        Gate::define('edit-vehicle-records', fn (User $user) => $active($user) && $user->isLtoUser());
        Gate::define('upload-registration-documents', fn (User $user) => $active($user) && ($user->isLTOStaff() || $user->isLTOSupervisor()));
        Gate::define('upload-dealer-receipt-documents', fn (User $user) => $active($user) && $user->isDealers());
        Gate::define('handle-customer-receipts', fn (User $user) => $active($user) && $user->isDealers());
        Gate::define('delete-vehicle-records', fn (User $user) => $active($user) && $user->isITAdmin());
        Gate::define('approve-payment-requests', fn (User $user) => $active($user)
            && ($user->isITAdmin() || $user->isLTOSupervisor()));
        Gate::define('mark-payment-requests-paid', function (User $user, ?PaymentRequest $rfp = null) use ($active) {
            if (! $active($user) || (! $user->isLTOStaff() && ! $user->isLTOSupervisor() && ! $user->isITAdmin())) {
                return false;
            }
            if ($rfp && $rfp->request_type === 'LTO Fees - Short Payment') {
                return false;
            }

            return true;
        });
        Gate::define('finish-lto-requests', fn (User $user) => $active($user) && ($user->isLTOSupervisor() || $user->isLTOStaff()));
        Gate::define('transfer-area-requests', fn (User $user) => $active($user)
            && $user->isLTOSupervisor());
        Gate::define('request-area-transfers', fn (User $user) => $active($user)
            && ($user->isLTOStaff() || $user->isLTOSupervisor()));
        Gate::define('prepare-area-transfer-series', fn (User $user) => $active($user)
            && ($user->isLTOStaff() || $user->isLTOSupervisor()));
        Gate::define('cancel-area-transfers', fn (User $user) => $active($user)
            && ($user->isITAdmin() || $user->isLTOSupervisor() || $user->isLTOStaff()));
        Gate::define('view-area-transfers', fn (User $user) => $active($user)
            && ($user->isITAdmin() || $user->isLTOAdmin() || $user->isLTOSupervisor() || $user->isLTOStaff()));
        Gate::define('view-customer-transmittals', fn (User $user) => $active($user)
            && ($user->isLTOStaff() || $user->isLTOSupervisor() || $user->isITAdmin() || $user->isLTOAdmin() || $user->isDealerPortalViewer() || $user->isCNC()));
        Gate::define('confirm-bank-transmittal', fn (User $user) => $active($user) && $user->isCNC());
        Gate::define('review-registration-documents', fn (User $user) => $active($user) && ($user->isLTOSupervisor() || $user->isLTOStaff()));
        Gate::define('manage-user-accounts', fn (User $user) => $active($user) && $user->canManageStaff());
        Gate::define('view-fee-amounts', fn (User $user) => $user->canEditFees());
        Gate::define('edit-fee-amounts', fn (User $user) => $user->canEditFees());

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function (\Illuminate\Auth\Events\Login $event): void {
            if ($event->user instanceof User) {
                \App\Services\UserActivityLogger::record(
                    module: 'Auth',
                    action: 'auth.login',
                    description: "Signed in: {$event->user->name} ({$event->user->role}).",
                    subject: $event->user,
                    subjectLabel: $event->user->email ?: $event->user->username ?: $event->user->name,
                    actor: $event->user,
                );
            }
        });

        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Logout::class, function (\Illuminate\Auth\Events\Logout $event): void {
            if ($event->user instanceof User) {
                \App\Services\UserActivityLogger::record(
                    module: 'Auth',
                    action: 'auth.logout',
                    description: "Signed out: {$event->user->name} ({$event->user->role}).",
                    subject: $event->user,
                    subjectLabel: $event->user->email ?: $event->user->username ?: $event->user->name,
                    actor: $event->user,
                );
            }
        });
    }
}
