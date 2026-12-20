<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GmAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_gm_role_is_available_without_operational_or_user_management_permissions(): void
    {
        $gm = $this->gm();

        $this->assertContains(User::ROLE_GM, User::getRoles());
        $this->assertTrue($gm->isGM());
        $this->assertFalse($gm->canEditFees());
        $this->assertFalse($gm->isITAdmin());
        $this->assertFalse($gm->isLTOSupervisor());
        $this->assertFalse($gm->canProcessLTO());
        $this->assertFalse($gm->canManageStaff());
    }

    #[DataProvider('feeEditors')]
    public function test_fee_edit_permission_is_exclusive_to_active_lto_admins(string $role, string $status, bool $allowed): void
    {
        $user = new User(['role' => $role, 'status' => $status]);

        $this->assertSame($allowed, $user->canEditFees());
    }

    public static function feeEditors(): array
    {
        return [
            'active GM' => [User::ROLE_GM, 'active', false],
            'GM status capitalization' => [User::ROLE_GM, ' Active ', false],
            'inactive GM' => [User::ROLE_GM, 'inactive', false],
            'unspecified GM status' => [User::ROLE_GM, '', false],
            'IT administrator' => [User::ROLE_IT_ADMIN, 'active', false],
            'LTO admin' => [User::ROLE_LTO_ADMIN, 'active', true],
            'admin status capitalization' => [User::ROLE_LTO_ADMIN, ' Active ', true],
            'inactive LTO admin' => [User::ROLE_LTO_ADMIN, 'inactive', false],
            'LTO supervisor' => [User::ROLE_LTO_SUPERVISOR, 'active', false],
            'supervisor status capitalization' => [User::ROLE_LTO_SUPERVISOR, ' Active ', false],
            'inactive supervisor' => [User::ROLE_LTO_SUPERVISOR, 'inactive', false],
            'unspecified supervisor status' => [User::ROLE_LTO_SUPERVISOR, '', false],
            'LTO staff' => [User::ROLE_LTO_STAFF, 'active', false],
            'dealer' => [User::ROLE_DEALERS, 'active', false],
        ];
    }

    public function test_gm_can_review_and_export_existing_records_and_requests(): void
    {
        $record = $this->record();
        $rfp = $this->paymentRequest($record);
        $this->actingAs($this->gm());

        foreach ([
            route('dashboard'), route('lto.index'), route('lto.show', $record),
            route('rfp.index'), route('rfp.show', $rfp),
            route('fees.lookup', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR']),
            route('profile.edit'),
        ] as $url) {
            $response = $this->followingRedirects()->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
        }
        $this->followingRedirects()->get(route('lto.export'))->assertOk();
        $this->get(route('rfp.export', $rfp))->assertForbidden();
        $this->get(route('rfp.print', $rfp))->assertForbidden();
        $this->get(route('fees.index'))->assertForbidden();
    }

    public function test_gm_can_preview_registration_images_and_inactive_gm_is_forbidden(): void
    {
        Storage::fake('registration_documents');
        $contents = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jB8sAAAAASUVORK5CYII=');
        $attributes = [
            'document_type' => 'official_receipt', 'disk' => 'registration_documents',
            'original_name' => 'receipt.png', 'mime_type' => 'image/png', 'size' => strlen($contents),
        ];

        $record = $this->record();
        $record->update(['status' => 'Closed', 'yana_status' => 'Registered', 'imported_closed_at' => now()]);
        $importedPath = "imported-registrations/{$record->id}/receipt.png";
        Storage::disk('registration_documents')->put($importedPath, $contents);
        $importedDocument = $record->importedRegistrationDocuments()->create([...$attributes, 'path' => $importedPath]);

        $rfp = $this->paymentRequest($record);
        $item = $rfp->items()->sole();
        $rfpPath = "requests/{$rfp->id}/vehicles/{$item->id}/receipt.png";
        Storage::disk('registration_documents')->put($rfpPath, $contents);
        $rfpDocument = $item->registrationDocuments()->create([...$attributes, 'path' => $rfpPath]);

        foreach ([
            route('lto.imported-registration.preview', [$record, $importedDocument]),
            route('rfp.registration.preview', [$rfp, $item, $rfpDocument]),
        ] as $url) {
            $response = $this->actingAs($this->gm())->get($url);
            $this->assertSame(200, $response->getStatusCode(), $url);
            $response
                ->assertHeader('Content-Type', 'image/png')
                ->assertHeader('Content-Disposition', 'inline; filename="registration-document"');
            $this->assertSame($contents, $response->streamedContent());
            $this->actingAs($this->gm(['status' => 'inactive']))->get($url)->assertRedirect();
        }
    }

    public function test_gm_direct_and_spoofed_operational_requests_are_forbidden_without_changes(): void
    {
        $gm = $this->gm();
        $record = $this->record();
        $rfp = $this->paymentRequest();
        $fee = $this->fee();
        $other = User::factory()->create(['role' => User::ROLE_LTO_STAFF]);
        $this->actingAs($gm);

        foreach ([
            route('lto.create'), route('lto.edit', $record), route('rfp.create'),
            route('rfp.import'), route('rfp.series', ['brand' => 'HONDA', 'from_region' => 'NCR']),
            route('users.index'), route('admin.lto-data-reset.index'),
        ] as $url) {
            $this->get($url)->assertForbidden();
        }
        foreach ([
            ['POST', route('lto.store')], ['POST', route('lto.import')], ['POST', route('lto.assign')],
            ['PATCH', route('lto.update', $record)], ['PATCH', route('lto.status', $record)], ['DELETE', route('lto.destroy', $record)],
            ['POST', route('rfp.store')], ['POST', route('rfp.import.preview')], ['POST', route('rfp.import.store')],
            ['POST', route('rfp.approve', $rfp)], ['POST', route('fees.store')], ['DELETE', route('fees.destroy', $fee)],
            ['POST', route('users.store')], ['PATCH', route('users.update', $other)], ['DELETE', route('users.destroy', $other)],
            ['DELETE', route('profile.destroy')], ['DELETE', route('admin.lto-data-reset.destroy')],
        ] as [$method, $url]) {
            $this->call($method, $url, ['role' => User::ROLE_IT_ADMIN, 'status' => 'Completed', 'lto_fee' => 1])->assertForbidden();
        }
        $this->post(route('lto.update', $record), ['_method' => 'DELETE'])->assertForbidden();
        $this->post(route('fees.destroy', $fee), ['_method' => 'DELETE'])->assertForbidden();

        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseCount('payment_requests', 1);
        $this->assertDatabaseCount('model_fee_references', 1);
        $this->assertDatabaseCount('users', 2);
        $this->assertSame('Released', $record->fresh()->status);
        $this->assertSame('Pending', $rfp->fresh()->status);
        $this->assertSame(User::ROLE_GM, $gm->fresh()->role);
    }

    public function test_gm_cannot_update_fee_amounts_on_an_existing_reference(): void
    {
        $fee = $this->fee();
        $this->actingAs($this->gm())->patch(route('fees.update', $fee), [
            'lto_fee' => '6100.25', 'pnp_fee' => '300.50', 'misc_fee' => '450.75',
            'brand' => 'FORGED', 'model' => 'FORGED', 'region' => 'CEBU', 'total_fee' => 1,
        ])->assertForbidden();

        $fee->refresh();
        $this->assertSame('5000.00', $fee->lto_fee);
        $this->assertSame('200.00', $fee->pnp_fee);
        $this->assertSame('150.00', $fee->misc_fee);
        $this->assertSame('5350.00', $fee->total_fee);
        $this->assertSame('HONDA', $fee->brand);
        $this->assertSame('CITY', $fee->model);
        $this->assertSame('NCR', $fee->region);
    }

    public function test_inactive_gm_cannot_update_fee_amounts(): void
    {
        $fee = $this->fee();
        $this->actingAs($this->gm(['status' => 'inactive']))->patch(route('fees.update', $fee), [
            'lto_fee' => 1, 'pnp_fee' => 1, 'misc_fee' => 1,
        ])->assertRedirect();

        $this->assertSame('5000.00', $fee->fresh()->lto_fee);
    }

    public function test_gm_cannot_update_area_amounts_or_audit_fields(): void
    {
        $gm = $this->gm();
        $before = AreaFeeRate::where('area', 'NCR')->sole()->getRawOriginal();
        $this->actingAs($gm)->patch(route('fees.area.update', ['area' => 'NCR']), [
            'lto_fee' => '650.25', 'pnp_fee' => '250.50', 'misc_fee' => '180.75',
            'area' => 'CEBU', 'updated_by' => 999999, 'total' => 1,
        ])->assertForbidden();

        $rate = AreaFeeRate::where('area', 'NCR')->sole();
        $this->assertSame($before, $rate->getRawOriginal());
        $this->assertDatabaseCount('area_fee_rates', 10);
    }

    public function test_gm_cannot_add_sop_or_plate_charges_to_fee_updates(): void
    {
        $fee = $this->fee();
        $this->actingAs($this->gm());
        $areaRate = AreaFeeRate::where('area', 'NCR')->sole();
        $areaLtoFeeBefore = $areaRate->lto_fee;
        $payload = ['lto_fee' => 1, 'pnp_fee' => 1, 'misc_fee' => 1,
            'pnp_sop' => 10000, 'lto_sop' => 10000, 'plate_ending_fee' => 5000, 'short_payment_amount' => 5000];

        foreach ([route('fees.update', $fee), route('fees.area.update', ['area' => 'NCR'])] as $url) {
            $this->patch($url, $payload)->assertForbidden();
        }

        $this->assertSame('5000.00', $fee->fresh()->lto_fee);
        $this->assertSame($areaLtoFeeBefore, AreaFeeRate::where('area', 'NCR')->sole()->lto_fee);
    }

    #[DataProvider('nonSupervisorRoles')]
    public function test_other_roles_cannot_update_any_fee_amounts(string $role): void
    {
        $fee = $this->fee();
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']));
        $areaRate = AreaFeeRate::where('area', 'NCR')->sole();
        $areaLtoFeeBefore = $areaRate->lto_fee;
        $payload = ['lto_fee' => 1, 'pnp_fee' => 1, 'misc_fee' => 1];

        $this->patch(route('fees.update', $fee), $payload)->assertForbidden();
        $this->patch(route('fees.area.update', ['area' => 'NCR']), $payload)->assertForbidden();

        $this->assertSame('5000.00', $fee->fresh()->lto_fee);
        $this->assertSame($areaLtoFeeBefore, AreaFeeRate::where('area', 'NCR')->sole()->lto_fee);
    }

    public static function nonSupervisorRoles(): array
    {
        return [
            'IT administrator' => [User::ROLE_IT_ADMIN],
            'GM' => [User::ROLE_GM],
            'LTO staff' => [User::ROLE_LTO_STAFF],
            'dealer' => [User::ROLE_DEALERS],
        ];
    }

    public function test_gm_can_update_own_profile_and_password_and_log_out_without_escalating_role(): void
    {
        $gm = $this->gm();
        $this->actingAs($gm)->patch(route('profile.update'), [
            'name' => 'Gateway GM', 'email' => $gm->email, 'role' => User::ROLE_IT_ADMIN,
            'status' => 'inactive', 'id' => 999999,
        ])->assertRedirect(route('profile.edit'))->assertSessionHasNoErrors();
        $this->assertSame('Gateway GM', $gm->fresh()->name);
        $this->assertSame(User::ROLE_GM, $gm->fresh()->role);
        $this->assertSame('active', $gm->fresh()->status);

        $this->put(route('password.update'), [
            'current_password' => 'password', 'password' => 'new-gm-password', 'password_confirmation' => 'new-gm-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-gm-password', $gm->fresh()->password));
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    private function gm(array $overrides = []): User
    {
        return User::factory()->create(array_replace([
            'role' => User::ROLE_GM,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
            'brand' => 'HONDA',
        ], $overrides));
    }

    private function record(): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'GM Review Customer',
            'cs_no' => 'GM-REVIEW-001', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
            'status' => 'Released', 'lto_fee' => 5000, 'pnp_fee' => 200, 'misc_fee' => 150,
        ]);
    }

    private function fee(): ModelFeeReference
    {
        return ModelFeeReference::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR',
            'lto_fee' => 5000, 'pnp_fee' => 200, 'misc_fee' => 150,
        ]);
    }

    private function paymentRequest(?LtoRecord $record = null): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-0001', 'request_series_code' => 'Hon NCR 10 001 26',
            'request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => 'AUGUSTO CEASAR CRUZ (liaison)',
            'requested_date' => '2026-10-15', 'total_amount' => 5350,
            'amount_in_words' => RfpRates::amountInWords('5350.00'), 'status' => 'Pending',
        ]);
        $rfp->items()->create(['lto_record_id' => $record?->id, 'item_description' => 'Registration fees', 'amount' => 5350]);

        return $rfp;
    }
}
