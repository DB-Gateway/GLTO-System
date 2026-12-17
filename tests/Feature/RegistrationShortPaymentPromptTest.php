<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Support\UnifiedShowUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RegistrationShortPaymentPromptTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        RfpRates::ensureModelFeeReferences();

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'Gateway NCR',
            'brand' => 'HONDA',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_rfp_registration_create_page_renders_short_payment_prompt_dialog(): void
    {
        $record = $this->createVehicle();

        $response = $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'region' => 'NCR',
            'record_ids' => [$record->id],
        ]));

        $response->assertOk()
            ->assertSee('Short Payment Confirmation')
            ->assertSee('Expecting any short payment after this?')
            ->assertSee('id="shortPaymentExpectationDialog"', false)
            ->assertSee('id="shortPaymentDecisionInput"', false)
            ->assertSee('class="gls-system-dialog-close" data-sp-dialog-action="cancel"', false)
            ->assertDontSee('data-sp-dialog-action="cancel">Cancel</button>', false);
    }

    public function test_yes_decision_counts_as_pending_in_lto_dashboard_and_requires_conducting_short_payment(): void
    {
        $record = $this->createVehicle();

        $this->post(route('rfp.store'), $this->registrationPayload($record, [
            'short_payment_decision' => 'allowed',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $registration = PaymentRequest::where('request_type', LtoRequestWorkflow::REGISTRATION)->sole();
        $this->assertSame('allowed', $registration->short_payment_decision);
        $this->assertSame($this->staff->id, $registration->short_payment_decided_by);
        $this->assertNotNull($registration->short_payment_decided_at);
        $this->assertTrue($registration->canCreateShortPayment());
        $this->assertTrue($registration->isExpectingShortPayment());

        // Counted as pending in the LTO user dashboard and in the short payment filter
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('forShortPaymentCount', 1);

        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'short_payment']))->assertOk()
            ->assertViewHas('totalFilteredUnits', 1)
            ->assertSee($record->cs_no);

        // RFP show page displays Create RFP Short Payment and Cancel RFP Short Payment, NOT Undo SP Decision
        $this->get(UnifiedShowUrl::forRfp($registration, user: $this->staff))->assertOk()
            ->assertSee('Create RFP Short Payment')
            ->assertSee('Cancel RFP Short Payment')
            ->assertDontSee('Undo SP Decision');

        // Conducting the short payment succeeds
        $this->post(route('rfp.store'), $this->shortPaymentPayload($record, $registration))
            ->assertSessionHasNoErrors()->assertRedirect();

        $shortPayment = PaymentRequest::where('request_type', LtoRequestWorkflow::SHORT_PAYMENT)->sole();
        $this->assertSame($registration->id, $shortPayment->source_rfp_id);
        $this->assertFalse($registration->fresh()->isExpectingShortPayment());

        // Once the short payment is conducted (saved as Paid/Accomplished), it is no longer pending in the dashboard
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('forShortPaymentCount', 0);
    }

    public function test_no_decision_is_not_counted_as_pending_and_still_allows_creating_short_payment(): void
    {
        $record = $this->createVehicle();

        $this->post(route('rfp.store'), $this->registrationPayload($record, [
            'short_payment_decision' => 'none',
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $registration = PaymentRequest::where('request_type', LtoRequestWorkflow::REGISTRATION)->sole();
        $this->assertSame('none', $registration->short_payment_decision);
        $this->assertTrue($registration->canCreateShortPayment());
        $this->assertFalse($registration->isExpectingShortPayment());

        // Not counted as pending in LTO dashboard or short_payment filter
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('forShortPaymentCount', 0);

        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'short_payment']))->assertOk()
            ->assertViewHas('totalFilteredUnits', 0)
            ->assertDontSee($record->cs_no);

        // RFP show page shows Create RFP Short Payment button, hides Cancel RFP Short Payment and Undo SP Decision
        $this->get(UnifiedShowUrl::forRfp($registration, user: $this->staff))->assertOk()
            ->assertSee('Create RFP Short Payment')
            ->assertDontSee('Cancel RFP Short Payment')
            ->assertDontSee('Undo SP Decision');

        // Can open create page for short payment linked to this source_rfp
        $this->get(route('rfp.create', [
            'type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA',
            'region' => 'NCR',
            'record_ids' => [$record->id],
            'source_rfp' => $registration->id,
        ]))->assertOk();

        // Can conduct short payment directly without any undo step
        $this->post(route('rfp.store'), $this->shortPaymentPayload($record, $registration))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertDatabaseHas('payment_requests', [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $registration->id,
        ]);
    }

    public function test_undo_sp_decision_route_is_removed(): void
    {
        $record = $this->createVehicle();
        $this->post(route('rfp.store'), $this->registrationPayload($record, [
            'short_payment_decision' => 'none',
        ]))->assertSessionHasNoErrors();

        $registration = PaymentRequest::where('request_type', LtoRequestWorkflow::REGISTRATION)->sole();

        $this->assertFalse(Route::has('rfp.short-payment-decision.undo'));
        $this->post("/rfp/{$registration->id}/short-payment-decision/undo")
            ->assertNotFound();
    }

    private function createVehicle(array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_merge([
            'brand' => 'HONDA',
            'branch' => 'Gateway NCR',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'Test Customer '.uniqid(),
            'cs_no' => 'CS-SP-'.strtoupper(substr(uniqid(), -6)),
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ], $overrides));
    }

    private function registrationPayload(LtoRecord $record, array $overrides = []): array
    {
        return array_merge([
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now('Asia/Manila')->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::ltoPayeeFor('NCR', 'HONDA'),
            'record_ids' => [$record->id],
        ], $overrides);
    }

    private function shortPaymentPayload(LtoRecord $record, ?PaymentRequest $sourceRfp): array
    {
        $payload = [
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'requested_date' => now('Asia/Manila')->toDateString(),
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::ltoPayeeFor('NCR', 'HONDA'),
            'record_ids' => [$record->id],
            'short_payments' => [
                [
                    'lto_record_id' => $record->id,
                    'item_name' => 'Penalty',
                    'item_description' => 'Late registration penalty',
                    'amount' => '500.00',
                ],
            ],
        ];

        if ($sourceRfp !== null) {
            $payload['source_rfp_id'] = $sourceRfp->id;
        }

        return $payload;
    }
}
