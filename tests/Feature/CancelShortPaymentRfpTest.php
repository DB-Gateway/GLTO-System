<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Support\UnifiedShowUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CancelShortPaymentRfpTest extends TestCase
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
            'branch' => 'MITSUBISHI SUCAT',
            'brand' => 'MITSUBISHI',
        ]);
    }

    public function test_cancelling_short_payment_rfp_removes_only_that_request_from_dashboard_pending_card(): void
    {
        $this->actingAs($this->staff);

        [$firstRecord, $firstReg, $firstSp] = $this->createVehicleWithShortPayment('CS-CANCEL-001', 'RFP-SP-CANCEL-001', 'Mit NCR 10 001 26');
        [$secondRecord, $secondReg, $secondSp] = $this->createVehicleWithShortPayment('CS-KEEP-002', 'RFP-SP-KEEP-002', 'Mit NCR 10 002 26');

        // Both vehicles are initially counted in the dashboard "For RFP Short Payment" card.
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('forShortPaymentCount', 2);

        // Button is visible on the short payment RFP page and on the linked registration RFP page.
        $this->get(route('rfp.show', $firstSp))
            ->assertOk()
            ->assertSee('Cancel RFP Short Payment')
            ->assertSee(route('rfp.cancel-short-payment', $firstSp), false);

        $this->get(route('rfp.show', $firstReg))
            ->assertOk()
            ->assertSee('Cancel RFP Short Payment')
            ->assertSee(route('rfp.cancel-short-payment', $firstSp), false);

        // Cancel only the first short payment RFP.
        $this->from(route('rfp.show', $firstSp))
            ->post(route('rfp.cancel-short-payment', $firstSp))
            ->assertRedirect(route('rfp.show', $firstSp))
            ->assertSessionHas('success');

        $firstSp->refresh();
        $firstRecord->refresh();
        $secondSp->refresh();
        $secondRecord->refresh();

        $this->assertSame('Cancelled', $firstSp->status);
        $this->assertSame('Cancelled', $firstRecord->short_payment_status);
        $this->assertEquals(0.0, (float) $firstRecord->short_payment_amount);
        $this->assertNotSame(LtoRequestWorkflow::FOR_SHORT_PAYMENT, $firstRecord->status);

        // Second short payment request remains untouched.
        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $secondSp->status);
        $this->assertSame(LtoRequestWorkflow::FOR_SHORT_PAYMENT, $secondRecord->status);

        // Dashboard pending short payment count drops from 2 to 1.
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('forShortPaymentCount', 1);

        // Short payment filter only returns the still-pending vehicle.
        $filtered = $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'short_payment']))
            ->assertOk()
            ->assertViewHas('forShortPaymentCount', 1);
        $filtered->assertDontSee('CS-CANCEL-001');
        $filtered->assertSee('CS-KEEP-002');

        // Cancelled short payment RFP no longer shows the cancel button.
        $this->get(route('rfp.show', $firstSp))
            ->assertOk()
            ->assertSee('Short Payment Cancelled')
            ->assertDontSee('Cancel RFP Short Payment');
    }

    public function test_cannot_cancel_registration_rfp_or_already_cancelled_short_payment(): void
    {
        $this->actingAs($this->staff);

        [, $regRfp, $spRfp] = $this->createVehicleWithShortPayment('CS-GUARD-001', 'RFP-SP-GUARD-001', 'Mit NCR 10 003 26');

        $this->postJson(route('rfp.cancel-short-payment', $regRfp))
            ->assertStatus(422);

        $this->postJson(route('rfp.cancel-short-payment', $spRfp))
            ->assertOk()
            ->assertJson(['success' => true, 'status' => 'Cancelled']);

        // Second cancellation attempt is rejected.
        $this->postJson(route('rfp.cancel-short-payment', $spRfp))
            ->assertStatus(422);
    }

    public function test_unauthorized_role_cannot_cancel_short_payment(): void
    {
        $this->actingAs($this->staff);
        [, , $spRfp] = $this->createVehicleWithShortPayment('CS-AUTH-001', 'RFP-SP-AUTH-001', 'Mit NCR 10 004 26');

        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'MITSUBISHI SUCAT',
            'brand' => 'MITSUBISHI',
        ]);

        $this->actingAs($dealer)
            ->post(route('rfp.cancel-short-payment', $spRfp))
            ->assertForbidden();

        $this->assertSame(PaymentRequest::STATUS_FOR_APPROVAL, $spRfp->fresh()->status);
    }

    public function test_can_cancel_pending_short_payment_on_registration_rfp_before_sp_is_requested(): void
    {
        $this->actingAs($this->staff);

        $record = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI SUCAT',
            'region' => 'NCR',
            'model' => 'XPANDER',
            'customer' => 'Pending SP Customer',
            'cs_no' => 'CS-PEND-SP-001',
            'status' => 'Under Registration',
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'REG-PEND-SP-001',
            'request_series_code' => 'Mit NCR 10 801 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'status' => 'Processing',
            'total_amount' => 5000.00,
            'short_payment_decision' => 'allowed',
            'requested_by' => $this->staff->id,
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_name' => 'LTO Registration',
            'amount' => 5000.00,
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('forShortPaymentCount', 1);

        $this->get(UnifiedShowUrl::forRfp($regRfp, user: $this->staff))
            ->assertOk()
            ->assertSee('Cancel RFP Short Payment')
            ->assertSee(route('rfp.cancel-short-payment', $regRfp), false)
            ->assertDontSee('rfp-short-payment-decision-banner', false);

        $this->from(UnifiedShowUrl::forRfp($regRfp, user: $this->staff))
            ->post(route('rfp.cancel-short-payment', $regRfp))
            ->assertRedirect(UnifiedShowUrl::forRfp($regRfp, user: $this->staff))
            ->assertSessionHas('success');

        $regRfp->refresh();
        $this->assertSame('none', $regRfp->short_payment_decision);
        $this->assertFalse($regRfp->isExpectingShortPayment());
        $this->assertTrue($regRfp->canCreateShortPayment());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('forShortPaymentCount', 0);

        $this->get(UnifiedShowUrl::forRfp($regRfp, user: $this->staff))
            ->assertOk()
            ->assertDontSee('Cancel RFP Short Payment')
            ->assertSee('Create RFP Short Payment');

        // Second cancel attempt is rejected.
        $this->postJson(route('rfp.cancel-short-payment', $regRfp))
            ->assertStatus(422);
    }

    private function createVehicleWithShortPayment(string $csNo, string $spRfpNumber, string $spSeries): array
    {
        $record = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI SUCAT',
            'region' => 'NCR',
            'model' => 'XPANDER',
            'customer' => 'Test Customer '.$csNo,
            'cs_no' => $csNo,
            'status' => LtoRequestWorkflow::FOR_SHORT_PAYMENT,
            'short_payment_status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'short_payment_amount' => 750.00,
            'created_by' => $this->staff->id,
            'updated_by' => $this->staff->id,
        ]);

        $regRfp = PaymentRequest::create([
            'rfp_number' => 'REG-'.$csNo,
            'request_series_code' => 'Mit NCR 10 9'.substr($csNo, -2).' 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'status' => 'Processing',
            'total_amount' => 5000.00,
            'requested_by' => $this->staff->id,
        ]);
        $regRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_name' => 'LTO Registration',
            'amount' => 5000.00,
        ]);

        $spRfp = PaymentRequest::create([
            'rfp_number' => $spRfpNumber,
            'request_series_code' => $spSeries,
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'source_rfp_id' => $regRfp->id,
            'from_region' => 'NCR',
            'brand' => 'MITSUBISHI',
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'total_amount' => 750.00,
            'rate_snapshot' => ['short_payment_record_ids' => [$record->id]],
            'requested_by' => $this->staff->id,
        ]);
        $spRfp->items()->create([
            'lto_record_id' => $record->id,
            'item_name' => 'MVUC Fees',
            'short_type' => 'MVUC Fees',
            'amount' => 750.00,
        ]);

        return [$record, $regRfp, $spRfp];
    }
}
