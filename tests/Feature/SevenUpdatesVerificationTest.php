<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\LtoRecordEditHistory;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\ShortPaymentDraft;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Services\RfpSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SevenUpdatesVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake((string) config('registration-documents.disk', 'registration_documents'));
        RfpRates::ensureModelFeeReferences();
    }

    private function makeVehicle(User $creator, string $csNo = 'UPD001', array $overrides = []): LtoRecord
    {
        return LtoRecord::create([
            'cs_no' => $csNo,
            'brand' => 'HONDA',
            'model' => 'CITY 1.5 S CVT',
            'color' => 'WHITE',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'customer' => 'JUAN DELA CRUZ',
            'engine_no' => 'ENG-'.$csNo,
            'chassis_no' => 'CHS-'.$csNo,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'transmittal_type' => 'Cash',
            'created_by' => $creator->id,
            ...$overrides,
        ]);
    }

    public function test_terminology_uses_create_instead_of_prepare_and_generate_in_previews(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $vehicle = $this->makeVehicle($staff, 'TERM001');

        $this->actingAs($staff)->get(route('lto.index', ['rfp_type' => 'registration']))
            ->assertOk()
            ->assertSee('Create RFP Registration')
            ->assertDontSee('Prepare RFP Registration');

        $this->actingAs($staff)->get(route('lto.index', ['rfp_type' => 'short_payment']))
            ->assertOk()
            ->assertSee('Create RFP Short Payment')
            ->assertDontSee('Prepare RFP Short Payment');

        $this->actingAs($staff)->get(route('transfers.index'))
            ->assertOk()
            ->assertSee('Create Transfer')
            ->assertSee('Generate Transfer Request')
            ->assertDontSee('Prepare Transfer')
            ->assertDontSee('Submit Transfer Request');

        $this->actingAs($staff)->get(route('rfp.create', ['type' => LtoRequestWorkflow::REGISTRATION, 'record_ids' => [$vehicle->id]]))
            ->assertOk()
            ->assertSee('Generate Request')
            ->assertDontSee('Submit request');
    }

    public function test_short_payment_and_registration_print_preview_share_columns_and_hide_other_request_details(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $vehicle = $this->makeVehicle($staff, 'PRN001', ['engine_no' => 'ENG-UNIQUE-77', 'chassis_no' => 'CHS-UNIQUE-88']);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-0001',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'Hon NCR 12 001 26',
            'requested_date' => '2026-12-07',
            'check_pay_to' => 'LTO',
            'total_amount' => 5000,
            'status' => 'Paid',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $regRfp->id,
            'lto_record_id' => $vehicle->id,
            'amount' => 5000,
            'unit_snapshot' => [
                'branch' => 'HONDA MAKATI',
                'customer' => 'JUAN DELA CRUZ',
                'cs_no' => 'PRN001',
                'engine_no' => 'ENG-UNIQUE-77',
                'chassis_no' => 'CHS-UNIQUE-88',
                'model' => 'CITY 1.5 S CVT',
                'lto_fee' => 2000,
                'additional_fees' => [
                    ['lto_record_id' => $vehicle->id, 'item_name' => 'Regular Plate Request', 'plate_number' => '7', 'item_description' => 'Plate Ending', 'amount' => 1500],
                    ['lto_record_id' => $vehicle->id, 'item_name' => 'Penalty', 'plate_number' => null, 'item_description' => 'SECRET LATE PENALTY NOTE', 'amount' => 1500],
                ],
            ],
        ]);

        $spRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-0002',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $regRfp->id,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'Hon NCR 12 002 26',
            'requested_date' => '2026-12-07',
            'check_pay_to' => 'LTO',
            'total_amount' => 4500,
            'status' => 'Paid',
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $spRfp->id,
            'lto_record_id' => $vehicle->id,
            'short_type' => 'Special Plate Request',
            'plate_number' => 'VIP 999',
            'item_description' => 'Special Plate Request',
            'amount' => 3000,
            'unit_snapshot' => [
                'branch' => 'HONDA MAKATI',
                'customer' => 'JUAN DELA CRUZ',
                'cs_no' => 'PRN001',
                'engine_no' => 'ENG-UNIQUE-77',
                'chassis_no' => 'CHS-UNIQUE-88',
                'model' => 'CITY 1.5 S CVT',
            ],
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $spRfp->id,
            'lto_record_id' => $vehicle->id,
            'short_type' => 'Balance Plate',
            'item_description' => 'SECRET BALANCE PLATE DETAIL',
            'amount' => 1500,
            'unit_snapshot' => [
                'branch' => 'HONDA MAKATI',
                'customer' => 'JUAN DELA CRUZ',
                'cs_no' => 'PRN001',
                'engine_no' => 'ENG-UNIQUE-77',
                'chassis_no' => 'CHS-UNIQUE-88',
                'model' => 'CITY 1.5 S CVT',
            ],
        ]);

        $spHtml = view('rfp.print', ['rfp' => $spRfp->load('items.record')])->render();
        $this->assertStringContainsString('ENGINE', $spHtml);
        $this->assertStringContainsString('CHASSIS', $spHtml);
        $this->assertStringContainsString('ENG-UNIQUE-77', $spHtml);
        $this->assertStringContainsString('CHS-UNIQUE-88', $spHtml);
        $this->assertStringContainsString('PLATE REQUEST', $spHtml);
        $this->assertStringContainsString('BALANCE PLATE', $spHtml);
        $this->assertStringNotContainsString('VIP 999', $spHtml);
        $this->assertStringNotContainsString('SECRET BALANCE PLATE DETAIL', $spHtml);

        $regHtml = view('rfp.print', ['rfp' => $regRfp->load('items.record')])->render();
        $this->assertStringNotContainsString('SECRET LATE PENALTY NOTE', $regHtml);
        $this->assertStringNotContainsString('Plate Ending Number is:', $regHtml);

        // Vehicle Records table displays 4 dedicated columns with both amount AND details
        $indexHtml = $this->actingAs($staff)->get(route('lto.index'))->assertOk()->getContent();
        $this->assertStringContainsString('PLATE ENDING', $indexHtml);
        $this->assertStringContainsString('SPECIAL PLATE', $indexHtml);
        $this->assertStringContainsString('BALANCE PLATE', $indexHtml);
        $this->assertStringContainsString('PENALTY', $indexHtml);
        $this->assertStringContainsString('VIP 999', $indexHtml);
        $this->assertStringContainsString('SECRET BALANCE PLATE DETAIL', $indexHtml);
        $this->assertStringContainsString('SECRET LATE PENALTY NOTE', $indexHtml);
        $this->assertStringContainsString('₱3,000.00', $indexHtml);
        $this->assertStringContainsString('₱1,500.00', $indexHtml);
    }

    public function test_cancel_short_payment_removed_and_only_unpreviewed_draft_counts_as_pending(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $vehicle = $this->makeVehicle($staff, 'SPD001');
        $payee = RfpRates::composerPayeesForArea('NCR', 'HONDA')[0] ?? 'LTO';

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-12-0010',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'Hon NCR 12 010 26',
            'status' => 'Paid',
            'short_payment_decision' => 'allowed', // Legacy flag must NOT count as pending anymore
            'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $regRfp->id,
            'lto_record_id' => $vehicle->id,
            'amount' => 1500,
        ]);

        // Cancel route is gone (404) and button is absent
        $this->actingAs($staff)->post("/rfp/{$regRfp->id}/cancel-short-payment")->assertNotFound();
        $this->actingAs($staff)->get(route('lto.show', ['record' => $vehicle, 'section' => 'request', 'rfp_id' => $regRfp->id]))
            ->assertOk()
            ->assertDontSee('Cancel RFP Short Payment');

        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame(0, $workflow->processingShortPaymentUnits(LtoRecord::query())->count());

        // Clicking "Create RFP Short Payment" persists a pending draft -> counts as 1 on Dashboard
        $draftResp = $this->actingAs($staff)->postJson(route('rfp.short-payment-draft.store'), [
            'record_ids' => [$vehicle->id],
            'source_rfp_id' => $regRfp->id,
        ])->assertOk();
        $draftToken = $draftResp->json('token');
        $this->assertNotEmpty($draftToken);
        $this->assertSame(1, $workflow->processingShortPaymentUnits(LtoRecord::query())->count());
        $this->assertSame(0, (int) DB::table('payment_request_sequences')->where('scope', RfpSeries::scopeKey('HONDA', 'NCR', '2026-12-07'))->value('value'));

        // Clicking "Preview Request" transitions draft to `previewed` (no longer pending draft) and STILL does not increment series
        $suggested = RfpSeries::code('HONDA', 'NCR', '2026-12-07');
        $previewResp = $this->actingAs($staff)->post(route('rfp.draft.preview'), [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'from_region' => 'NCR',
            'from_department' => 'LTO NCR Department',
            'to_department' => 'Finance Department',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'requested_date' => '2026-12-07',
            'request_series_code' => $suggested,
            'request_series_code_manual' => '0',
            'short_payment_draft_token' => $draftToken,
            'convenience_fee' => '0.00',
            'record_ids' => [$vehicle->id],
            'short_payments' => [
                ['lto_record_id' => $vehicle->id, 'item_name' => 'Penalty', 'item_description' => 'Late fee', 'amount' => '500.00'],
            ],
        ]);
        $previewResp->assertRedirect();
        $this->assertSame(ShortPaymentDraft::STATUS_PREVIEWED, ShortPaymentDraft::where('token', $draftToken)->value('status'));
        $this->assertSame(0, $workflow->processingShortPaymentUnits(LtoRecord::query())->count());
        $this->assertSame(0, (int) DB::table('payment_request_sequences')->where('scope', RfpSeries::scopeKey('HONDA', 'NCR', '2026-12-07'))->value('value'));
    }

    public function test_concurrent_users_with_same_previewed_series_auto_increment_without_duplicates(): void
    {
        $staffA = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $staffB = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        \App\Models\ModelFeeReference::updateOrCreate(
            ['brand' => 'HONDA', 'model' => 'CITY 1.5 S CVT', 'region' => 'NCR'],
            ['lto_fee' => 2000, 'pnp_fee' => 500, 'misc_fee' => 500, 'pnp_sop' => 0, 'lto_sop' => 0, 'convenience_fee' => 60, 'lto_convenience_fee' => 60, 'service_fee' => 1399, 'use_model_fees' => true]
        );
        $vehA = $this->makeVehicle($staffA, 'CONCA01');
        $vehB = $this->makeVehicle($staffB, 'CONCB01');
        $payees = RfpRates::composerPayeesForArea('NCR', 'HONDA');
        $payee = collect($payees)->first(fn ($p) => $p !== 'Others' && ! RfpRates::isThirdPartyPayee($p, 'NCR', 'HONDA')) ?? ($payees[0] ?? 'LTO');

        $date = '2026-12-07';
        $suggested = RfpSeries::code('HONDA', 'NCR', $date);
        $this->assertSame('Hon NCR 12 001 26', $suggested);

        // Both staff preview and submit with the same untouched suggested code (`request_series_code_manual = 0`)
        foreach ([[$staffA, $vehA], [$staffB, $vehB]] as [$actor, $veh]) {
            $this->actingAs($actor)->post(route('rfp.store'), [
                'request_type' => LtoRequestWorkflow::REGISTRATION,
                'brand' => 'HONDA',
                'branch' => 'HONDA MAKATI',
                'from_region' => 'NCR',
                'from_department' => 'LTO NCR Department',
                'to_department' => 'Finance Department',
                'payment_mode' => 'Check',
                'check_pay_to' => $payee,
                'convenience_fee' => '60.00',
                'requested_date' => $date,
                'request_series_code' => $suggested,
                'request_series_code_manual' => '0',
                'record_ids' => [$veh->id],
            ])->assertSessionHasNoErrors()->assertRedirect();
        }

        $codes = PaymentRequest::query()->orderBy('id')->pluck('request_series_code')->all();
        $this->assertSame(['Hon NCR 12 001 26', 'Hon NCR 12 002 26'], $codes);
        $this->assertSame(2, (int) DB::table('payment_request_sequences')->where('scope', RfpSeries::scopeKey('HONDA', 'NCR', $date))->value('value'));
    }

    public function test_all_lto_users_can_edit_with_clickable_history_and_it_admin_can_audit_undo_and_delete(): void
    {
        $itAdmin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'region' => 'NCR', 'password' => bcrypt('secret123')]);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $vehicle = $this->makeVehicle($staff, 'EDIT001', ['color' => 'WHITE']);

        // Non-IT-Admin blocked from Activity Logs
        $this->actingAs($ltoAdmin)->get(route('admin.activity-logs.index'))->assertForbidden();
        $this->actingAs($staff)->get(route('admin.activity-logs.index'))->assertForbidden();

        // LTO Admin can access edit form and update vehicle
        $this->actingAs($ltoAdmin)->get(route('lto.edit', $vehicle))->assertOk();
        $this->actingAs($ltoAdmin)->put(route('lto.update', $vehicle), [
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY 1.5 S CVT',
            'color' => 'METEOROID GRAY',
            'cs_no' => 'EDIT001',
            'customer' => 'JUAN DELA CRUZ',
            'yana_status' => 'For Request',
        ])->assertRedirect();

        $this->assertSame('METEOROID GRAY', $vehicle->fresh()->color);

        // Edit history recorded with previous value, updated value, actor, timestamp
        $history = LtoRecordEditHistory::query()->where('lto_record_id', $vehicle->id)->where('field', 'color')->first();
        $this->assertNotNull($history);
        $this->assertSame('WHITE', $history->old_value);
        $this->assertSame('METEOROID GRAY', $history->new_value);
        $this->assertSame($ltoAdmin->name, $history->edited_by_name);
        $this->assertNotNull($history->edited_at);

        // Show page renders clickable edit history trigger and modal
        $this->actingAs($ltoAdmin)->get(route('lto.show', $vehicle))
            ->assertOk()
            ->assertSee('data-edit-history-field="color"', false)
            ->assertSee('vehicle-field-edit-history-modal', false)
            ->assertSee('WHITE');

        // IT Admin sees the action in Activity Logs and can undo it
        $log = UserActivityLog::query()->where('action', 'vehicle.updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->canBeUndone());

        $this->actingAs($itAdmin)->get(route('admin.activity-logs.index'))
            ->assertOk()
            ->assertSee('EDIT001');

        $this->actingAs($itAdmin)->post(route('admin.activity-logs.undo', $log), [
            'password' => 'secret123',
        ])->assertRedirect();

        $this->assertSame('WHITE', $vehicle->fresh()->color);
        $this->assertNotNull($log->fresh()->undone_at);
        $this->assertSame(2, LtoRecordEditHistory::query()->where('lto_record_id', $vehicle->id)->where('field', 'color')->count());

        // IT Admin can delete a Transfer request and restore it via Activity Log undo
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $vehicle->id,
            'from_area' => 'NCR',
            'to_area' => 'CEBU',
            'request_series_code' => 'Hon CEB 12 001 26',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'requested_by' => $staff->id,
        ]);
        $this->actingAs($itAdmin)->delete(route('transfers.admin.destroy', $transfer), [
            'password' => 'secret123',
        ])->assertRedirect();
        $this->assertDatabaseMissing('area_transfer_requests', ['id' => $transfer->id]);

        $deleteLog = UserActivityLog::query()->where('action', 'transfer.deleted')->latest('id')->first();
        $this->assertNotNull($deleteLog);
        $this->actingAs($itAdmin)->post(route('admin.activity-logs.undo', $deleteLog), [
            'password' => 'secret123',
        ])->assertRedirect();
        $this->assertDatabaseHas('area_transfer_requests', ['id' => $transfer->id]);

        // IT Admin can delete a Customer Transmittal and unlink vehicle
        $transmittal = CustomerTransmittal::create([
            'type' => CustomerTransmittal::TYPE_CASH,
            'status' => CustomerTransmittal::STATUS_PENDING,
            'prepared_by' => $staff->id,
            'prepared_by_name' => $staff->name,
            'records_count' => 1,
            'vehicles' => [['id' => $vehicle->id, 'cs_no' => $vehicle->cs_no]],
        ]);
        $vehicle->update(['customer_transmittal_id' => $transmittal->id]);
        $this->actingAs($itAdmin)->delete(route('customer-transmittals.admin.destroy', $transmittal), [
            'password' => 'secret123',
        ])->assertRedirect();
        $this->assertDatabaseMissing('customer_transmittals', ['id' => $transmittal->id]);
        $this->assertNull($vehicle->fresh()->customer_transmittal_id);
    }
}
