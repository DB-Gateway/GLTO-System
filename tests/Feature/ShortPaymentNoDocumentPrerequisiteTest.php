<?php

namespace Tests\Feature;

use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShortPaymentNoDocumentPrerequisiteTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
    }

    public function test_vehicle_with_registration_rfp_can_request_short_payment_without_or_cr_or_plate_confirmations(): void
    {
        $record = LtoRecord::create([
            'cs_no' => 'SP-NODOC-001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'JUAN DELA CRUZ',
            'status' => 'Funds Requested',
            'has_physical_plate' => false,
            'has_original_cr' => false,
            'created_by' => $this->staff->id,
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0101',
            'request_series_code' => 'HON NCR 12 101 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::composerPayees('NCR', 'HONDA')[0] ?? 'LTO NCR',
            'total_amount' => 5000.00,
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $this->staff->id,
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
            'registration_verified_at' => null,
            'registration_correction_requested_at' => now(),
            'has_physical_plate' => false,
            'has_original_cr' => false,
        ]);

        // Visible and selectable under lto.index?rfp_type=short_payment without any OR/CR/plate
        $this->actingAs($this->staff)
            ->get(route('lto.index', ['rfp_type' => 'short_payment']))
            ->assertOk()
            ->assertSee('SP-NODOC-001')
            ->assertViewHas('records', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_short_payment_selectable === true);

        // Inline short payment composer works and links parent registration RFP
        $this->actingAs($this->staff)
            ->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'short_payment']))
            ->assertOk()
            ->assertSee('data-request-composer', false);

        $payee = RfpRates::composerPayees('NCR', 'HONDA')[0] ?? 'LTO NCR';
        $payload = [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-12-04',
            'request_series_code' => 'HON NCR 12 202 26',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => $payee,
            'payment_mode' => 'Check',
            'purpose' => 'Short payment without OR/CR/plate',
            'record_ids' => [$record->id],
            'short_payments' => [[
                'lto_record_id' => $record->id,
                'item_name' => 'Penalty',
                'item_description' => 'Late fee',
                'amount' => '750.00',
            ]],
        ];

        $preview = $this->actingAs($this->staff)
            ->post(route('rfp.draft.preview'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        parse_str((string) parse_url($preview->headers->get('Location'), PHP_URL_QUERY), $query);
        $token = $query['draft'] ?? '';
        $this->assertNotEmpty($token);

        $this->actingAs($this->staff)
            ->get(route('rfp.create', ['draft' => $token]))
            ->assertOk()
            ->assertViewHas('sourceRfp', fn ($rfp) => $rfp?->id === $regRfp->id)
            ->assertSee('Pending (Optional)');

        $this->actingAs($this->staff)
            ->post(route('rfp.store'), [...$payload, 'draft_token' => $token, 'source_rfp_id' => $regRfp->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $sp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame($regRfp->id, $sp->source_rfp_id);
        $this->assertSame('750.00', $sp->total_amount);
    }

    public function test_imported_closed_vehicle_can_request_short_payment_without_or_cr_or_plate(): void
    {
        $record = LtoRecord::create([
            'cs_no' => 'SP-IMP-NODOC-001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'MARIA SANTOS',
            'status' => 'Closed',
            'yana_status' => 'Registered',
            'imported_closed_at' => now(),
            'imported_closed_by' => $this->staff->id,
            'has_physical_plate' => false,
            'has_original_cr' => false,
            'created_by' => $this->staff->id,
        ]);

        $this->actingAs($this->staff)
            ->get(route('lto.index', ['rfp_type' => 'short_payment']))
            ->assertOk()
            ->assertSee('SP-IMP-NODOC-001')
            ->assertViewHas('records', fn ($rows) => $rows->firstWhere('id', $record->id)?->rfp_short_payment_selectable === true);

        $payee = RfpRates::composerPayees('NCR', 'HONDA')[0] ?? 'LTO NCR';
        $payload = [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => '2026-12-04',
            'request_series_code' => 'HON NCR 12 203 26',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => $payee,
            'payment_mode' => 'Check',
            'purpose' => 'Short payment for imported closed without OR/CR',
            'record_ids' => [$record->id],
            'short_payments' => [[
                'lto_record_id' => $record->id,
                'item_name' => 'MVUC Fees',
                'item_description' => 'Balance fee',
                'amount' => '1200.00',
            ]],
        ];

        $this->actingAs($this->staff)
            ->post(route('rfp.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $sp = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame('1200.00', $sp->total_amount);
        $this->assertFalse($record->fresh()->hasConfirmedRegistrationDocuments());
    }

    public function test_unrequested_encoded_vehicle_remains_ineligible_while_no_short_payment_decision_is_eligible(): void
    {
        $unrequested = LtoRecord::create([
            'cs_no' => 'SP-UNREQ-001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'PEDRO REYES',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ]);

        $noSpVehicle = LtoRecord::create([
            'cs_no' => 'SP-NONE-001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'ANA CRUZ',
            'status' => 'Funds Requested',
            'created_by' => $this->staff->id,
        ]);
        $noSpRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0102',
            'request_series_code' => 'HON NCR 12 102 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::composerPayees('NCR', 'HONDA')[0] ?? 'LTO NCR',
            'total_amount' => 5000.00,
            'status' => 'Approved',
            'short_payment_decision' => 'none',
            'requested_by' => $this->staff->id,
        ]);
        $noSpRfp->items()->create([
            'lto_record_id' => $noSpVehicle->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
        ]);

        $this->actingAs($this->staff)
            ->get(route('lto.index', ['rfp_type' => 'short_payment']))
            ->assertOk()
            ->assertDontSee('SP-UNREQ-001')
            ->assertSee('SP-NONE-001');
    }

    public function test_dashboard_pending_short_payment_only_shows_allowed_decision_even_without_or_cr_or_plate(): void
    {
        $payee = RfpRates::composerPayees('NCR', 'HONDA')[0] ?? 'LTO NCR';

        // 1. Allowed decision, NO OR/CR/plate -> MUST appear in dashboard pending & be selectable
        $allowedNoDocs = LtoRecord::create([
            'cs_no' => 'DASH-SP-ALLOWED-01',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'ALLOWED NO DOCS',
            'status' => 'Funds Requested',
            'has_physical_plate' => false,
            'has_original_cr' => false,
            'created_by' => $this->staff->id,
        ]);
        $allowedReg = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0201',
            'request_series_code' => 'HON NCR 12 201 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'total_amount' => 5000.00,
            'status' => 'Approved',
            'short_payment_decision' => 'allowed',
            'requested_by' => $this->staff->id,
        ]);
        $allowedReg->items()->create([
            'lto_record_id' => $allowedNoDocs->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
        ]);

        // 2. Allowed decision, NO OR/CR/plate, with a CANCELLED child short payment -> MUST still appear in pending
        $allowedCancelledChild = LtoRecord::create([
            'cs_no' => 'DASH-SP-CANCELLED-02',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'ALLOWED CANCELLED CHILD',
            'status' => 'Funds Requested',
            'has_physical_plate' => false,
            'has_original_cr' => false,
            'created_by' => $this->staff->id,
        ]);
        $allowedReg2 = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0202',
            'request_series_code' => 'HON NCR 12 202 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'total_amount' => 5000.00,
            'status' => 'Approved',
            'short_payment_decision' => 'allowed',
            'requested_by' => $this->staff->id,
        ]);
        $allowedReg2->items()->create([
            'lto_record_id' => $allowedCancelledChild->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
        ]);
        $cancelledChild = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0202-SP',
            'request_series_code' => 'HON NCR 12 299 26',
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $allowedReg2->id,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'total_amount' => 500.00,
            'status' => 'Cancelled',
            'requested_by' => $this->staff->id,
        ]);
        $cancelledChild->items()->create([
            'lto_record_id' => $allowedCancelledChild->id,
            'item_description' => 'Penalty',
            'amount' => 500.00,
        ]);

        // 3. Disallowed decision ('none') -> MUST NOT appear in pending
        $disallowed = LtoRecord::create([
            'cs_no' => 'DASH-SP-NONE-03',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'DISALLOWED SP',
            'status' => 'Funds Requested',
            'created_by' => $this->staff->id,
        ]);
        $disallowedReg = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0203',
            'request_series_code' => 'HON NCR 12 203 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'total_amount' => 5000.00,
            'status' => 'Approved',
            'short_payment_decision' => 'none',
            'requested_by' => $this->staff->id,
        ]);
        $disallowedReg->items()->create([
            'lto_record_id' => $disallowed->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
        ]);

        // 4. Undecided (null) -> MUST NOT appear in pending
        $undecided = LtoRecord::create([
            'cs_no' => 'DASH-SP-NULL-04',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'UNDECIDED SP',
            'status' => 'Funds Requested',
            'created_by' => $this->staff->id,
        ]);
        $undecidedReg = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0204',
            'request_series_code' => 'HON NCR 12 204 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'total_amount' => 5000.00,
            'status' => 'Approved',
            'short_payment_decision' => null,
            'requested_by' => $this->staff->id,
        ]);
        $undecidedReg->items()->create([
            'lto_record_id' => $undecided->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
        ]);

        // Dashboard pending count must be exactly 2 (only the two with decision = 'allowed')
        $this->actingAs($this->staff)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('forShortPaymentCount', 2);

        // Clicking For RFP Short Payment from dashboard shows ONLY the 2 allowed units and both are selectable without OR/CR/plate
        $this->actingAs($this->staff)
            ->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'short_payment']))
            ->assertOk()
            ->assertViewHas('totalFilteredUnits', 2)
            ->assertSee('DASH-SP-ALLOWED-01')
            ->assertSee('DASH-SP-CANCELLED-02')
            ->assertDontSee('DASH-SP-NONE-03')
            ->assertDontSee('DASH-SP-NULL-04')
            ->assertViewHas('records', fn ($rows) => $rows->firstWhere('id', $allowedNoDocs->id)?->rfp_short_payment_selectable === true
                && $rows->firstWhere('id', $allowedCancelledChild->id)?->rfp_short_payment_selectable === true);
    }

    public function test_rfp_create_for_both_registration_and_short_payment_uses_single_column_inline_editable_preview(): void
    {
        $payee = RfpRates::composerPayees('NCR', 'HONDA')[0] ?? 'LTO NCR';
        $record = LtoRecord::create([
            'cs_no' => 'INLINE-EDIT-001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'INLINE EDIT CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ]);

        // 1. RFP Registration starts in single-column preview mode with inline edit controls inside rfp-request-summary
        $regView = $this->actingAs($this->staff)
            ->get(route('rfp.create', [
                'type' => LtoRequestWorkflow::REGISTRATION,
                'brand' => 'HONDA',
                'region' => 'NCR',
                'record_ids' => [$record->id],
            ]))
            ->assertOk()
            ->assertSee('data-rfp-mode="preview"', false)
            ->assertSee('data-rfp-inline-edit="true"', false)
            ->assertSee('id="rfpRequestSummary"', false)
            ->assertSee('class="rfp-summary-control"', false)
            ->assertSee('class="rfp-approval-container"', false)
            ->assertDontSee('<h2 class="rfp-section-title">Request details</h2>', false);

        // 2. RFP Short Payment direct URL (without draft) also starts in single-column preview mode (not 2-container edit mode)
        $regRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-202612-0301',
            'request_series_code' => 'HON NCR 12 301 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_date' => '2026-12-04',
            'payment_mode' => 'Check',
            'check_pay_to' => $payee,
            'total_amount' => 5000.00,
            'status' => 'Approved',
            'short_payment_decision' => 'allowed',
            'requested_by' => $this->staff->id,
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: CITY',
            'amount' => 5000.00,
        ]);

        $this->actingAs($this->staff)
            ->get(route('rfp.create', [
                'type' => LtoRequestWorkflow::SHORT_PAYMENT,
                'brand' => 'HONDA',
                'region' => 'NCR',
                'record_ids' => [$record->id],
                'source_rfp' => $regRfp->id,
            ]))
            ->assertOk()
            ->assertSee('data-rfp-mode="preview"', false)
            ->assertSee('data-rfp-inline-edit="true"', false)
            ->assertSee('id="rfpRequestSummary"', false)
            ->assertSee('class="rfp-summary-control"', false)
            ->assertSee('class="rfp-approval-container"', false)
            ->assertDontSee('<h2 class="rfp-section-title">Request details</h2>', false);
    }

    public function test_rfp_create_payee_dropdown_only_lists_payees_from_schedule_of_fees_for_the_area(): void
    {
        FeePayee::create([
            'area' => 'NCR',
            'channel' => FeePayee::CHANNEL_LTO,
            'payee_name' => 'NCR SCHEDULE PAYEE ONLY',
            'sort_order' => 1,
        ]);
        FeePayee::create([
            'area' => 'CEBU',
            'channel' => FeePayee::CHANNEL_LTO,
            'payee_name' => 'CEBU OTHER AREA PAYEE',
            'sort_order' => 2,
        ]);
        RfpRates::flushCache();

        $record = LtoRecord::create([
            'cs_no' => 'PAYEE-SCOPE-001',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'PAYEE SCOPE CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ]);

        $response = $this->actingAs($this->staff)
            ->get(route('rfp.create', [
                'type' => LtoRequestWorkflow::REGISTRATION,
                'brand' => 'HONDA',
                'region' => 'NCR',
                'record_ids' => [$record->id],
            ]))
            ->assertOk()
            ->assertViewHas('processors', fn (array $processors) => in_array('NCR SCHEDULE PAYEE ONLY', $processors, true)
                && ! in_array('CEBU OTHER AREA PAYEE', $processors, true));

        $response->assertSee('NCR SCHEDULE PAYEE ONLY')
            ->assertDontSee('CEBU OTHER AREA PAYEE');
    }
}
