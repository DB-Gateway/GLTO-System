<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\RfpRates;
use App\Support\VehicleBranches;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Provision branch-specific dealership accounts matching the exact 95-dealer roster. */
class RegionalDealerAccountsSeeder extends Seeder
{
    /** All tables and foreign-key columns that reference users.id. */
    public const USER_REFERENCE_COLUMNS = [
        ['area_fee_rates', 'updated_by'],
        ['area_transfer_requests', 'assigned_by'],
        ['area_transfer_requests', 'assigned_to'],
        ['area_transfer_requests', 'requested_by'],
        ['area_transfer_requests', 'responded_by'],
        ['cancelled_registration_upload_records', 'user_id'],
        ['customer_transmittals', 'prepared_by'],
        ['customer_transmittals', 'uploaded_by'],
        ['dealer_receipt_documents', 'uploaded_by'],
        ['fee_payees', 'updated_by'],
        ['imported_registration_documents', 'uploaded_by'],
        ['imported_timeline_undo_audits', 'user_id'],
        ['lto_notifications', 'user_id'],
        ['lto_records', 'bank_transmittal_completed_by'],
        ['lto_records', 'created_by'],
        ['lto_records', 'dealer_cr_acknowledged_by'],
        ['lto_records', 'dealer_receipt_updated_by'],
        ['lto_records', 'imported_closed_by'],
        ['lto_records', 'original_cr_confirmed_by'],
        ['lto_records', 'updated_by'],
        ['manual_vehicle_documents', 'uploaded_by'],
        ['payment_requests', 'approved_by'],
        ['payment_requests', 'closed_by'],
        ['payment_requests', 'finished_by'],
        ['payment_requests', 'requested_by'],
        ['payment_requests', 'short_payment_decided_by'],
        ['payment_request_items', 'registration_verified_by'],
        ['scoped_fee_rates', 'updated_by'],
        ['vehicle_import_drafts', 'user_id'],
        ['vehicle_registration_documents', 'uploaded_by'],
        ['web_push_subscriptions', 'user_id'],
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $activeRoster = VehicleBranches::dealerEntries();
            $activeUserIds = [];

            foreach ($activeRoster as $branch) {
                $slug = Str::slug($branch['branch'], '');
                $username = 'dealer-admin.'.$slug;
                $email = 'dealer.'.$slug.'@glps.gateway.com';
                $names = VehicleBranches::namesFor($branch['branch']);

                $dealer = User::whereIn('role', User::dealerRoles())
                    ->where(function ($query) use ($username, $email, $names) {
                        $query->where('username', $username)
                            ->orWhere('email', $email)
                            ->orWhereIn(DB::raw("UPPER(REPLACE(TRIM(branch), 'ñ', 'Ñ'))"), $names);
                    })
                    ->first();

                $previousScope = $dealer ? self::notificationScope($dealer) : null;

                if (! $dealer) {
                    $dealer = new User();
                    $dealer->password = Hash::make('password');
                }

                $dealer->name = $branch['label'];
                $dealer->username = $username;
                $dealer->email = $email;
                $dealer->role = User::ROLE_DEALERS;
                $dealer->brand = $branch['brand'];
                $dealer->branch = $branch['branch'];
                $dealer->region = $branch['region'];
                $dealer->accessible_areas = [$branch['region']];
                $dealer->status = 'active';
                $dealer->must_change_password = false;
                $dealer->save();

                $activeUserIds[] = $dealer->id;

                $newScope = self::notificationScope($dealer);
                if ($previousScope !== null && $previousScope !== $newScope && Schema::hasTable('lto_notifications')) {
                    DB::table('lto_notifications')
                        ->where('user_id', $dealer->id)
                        ->where('account_scope', $previousScope)
                        ->update(['account_scope' => $newScope]);
                }
            }

            // Remove regional (Palawan, Negros, NCR, etc.) and obsolete non-roster dealer accounts
            // when they hold no historical references; otherwise retire them and revoke sessions.
            $obsoleteDealers = User::whereIn('role', User::dealerRoles())
                ->whereNotIn('id', $activeUserIds)
                ->get();

            foreach ($obsoleteDealers as $obsolete) {
                if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                    DB::table('sessions')->where('user_id', $obsolete->id)->delete();
                }

                if (self::hasForeignReferences($obsolete->id)) {
                    $obsolete->forceFill([
                        'status' => 'inactive',
                        'remember_token' => null,
                    ])->save();
                } else {
                    $obsolete->delete();
                }
            }
        });
    }

    public static function hasForeignReferences(int $userId): bool
    {
        foreach (self::USER_REFERENCE_COLUMNS as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                if (DB::table($table)->where($column, $userId)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function notificationScope(User $user): string
    {
        $areaKey = $user->usesAreaCheckboxes()
            ? implode(',', $user->accessibleAreas())
            : $user->assignedArea();

        return hash('sha256', json_encode([$user->roleLabel(), $areaKey, $user->brand, $user->branch], JSON_THROW_ON_ERROR));
    }
}
