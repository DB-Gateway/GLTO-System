<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentRequestQueueActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Manila']);

        $this->supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'region' => 'NCR',
            'status' => 'active',
        ]);

        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'NCR',
            'status' => 'active',
        ]);
    }

    private function createPendingRfp(string $type = 'LTO Registration Fees'): PaymentRequest
    {
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.strtoupper(uniqid()),
            'request_series_code' => 'TEST-NCR-'.strtoupper(uniqid()),
            'request_type' => $type,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR',
            'total_amount' => 5000.00,
            'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'requested_by' => $this->staff->id,
            'requested_date' => '2026-10-19',
        ]);

        $record = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'cs_no' => 'CS-'.strtoupper(uniqid()),
            'customer' => 'Test Customer',
            'model' => 'CITY',
            'status' => 'Under Registration',
        ]);

        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'CITY Fees',
            'amount' => 5000.00,
        ]);

        return $rfp;
    }

    public function test_supervisor_sees_request_selection_and_approval_actions_in_combined_queue(): void
    {
        $rfp = $this->createPendingRfp();

        $response = $this->actingAs($this->supervisor)->followingRedirects()->get(route('rfp.queue'));

        $response->assertOk();
        $response->assertSee('data-queue-selection-bar', false);
        $response->assertSee('data-batch-approve', false);
        $response->assertSee('data-batch-reject', false);
        $response->assertSee('data-select-all-rfps', false);
        $response->assertSee('data-rfp-select', false);
        $response->assertSee('data-approve-request', false);
        $response->assertSee('data-reject-request', false);
        $response->assertSee('Approve', false);
        $response->assertSee('Reject', false);
    }

    public function test_staff_does_not_see_request_selection_or_approval_actions_in_combined_queue(): void
    {
        $rfp = $this->createPendingRfp();

        $response = $this->actingAs($this->staff)->followingRedirects()->get(route('rfp.queue'));

        $response->assertOk();
        $response->assertDontSee('data-queue-selection-bar', false);
        $response->assertDontSee('data-batch-approve', false);
        $response->assertDontSee('data-batch-reject', false);
        $response->assertDontSee('data-select-all-rfps', false);
        $response->assertDontSee('data-rfp-select', false);
        $response->assertDontSee('data-approve-request', false);
        $response->assertDontSee('data-reject-request', false);
    }

    public function test_supervisor_can_reject_pending_payment_request(): void
    {
        $rfp = $this->createPendingRfp();

        $response = $this->actingAs($this->supervisor)->post(route('rfp.reject', $rfp), [
            'reason' => 'Invalid rate applied for this region.',
        ]);

        $response->assertSessionHas('success');
        $rfp->refresh();
        $this->assertSame('Rejected', $rfp->status);
        $this->assertStringContainsString('Rejected by '.$this->supervisor->name, $rfp->notes);
        $this->assertStringContainsString('Invalid rate applied for this region.', $rfp->notes);
    }

    public function test_supervisor_can_batch_approve_multiple_pending_payment_requests(): void
    {
        $rfp1 = $this->createPendingRfp('LTO Registration Fees');
        $rfp2 = $this->createPendingRfp('LTO Fees - Short Payment');

        $response = $this->actingAs($this->supervisor)->post(route('rfp.batch.approve'), [
            'rfp_ids' => [$rfp1->id, $rfp2->id],
            'short_payment_decision' => 'allowed',
        ]);

        $response->assertSessionHas('success');

        $rfp1->refresh();
        $rfp2->refresh();

        $this->assertSame('Approved', $rfp1->status);
        $this->assertSame($this->supervisor->id, $rfp1->approved_by);
        $this->assertSame('allowed', $rfp1->short_payment_decision);

        $this->assertSame('Approved', $rfp2->status);
        $this->assertSame($this->supervisor->id, $rfp2->approved_by);
    }

    public function test_supervisor_can_batch_reject_multiple_pending_payment_requests(): void
    {
        $rfp1 = $this->createPendingRfp('LTO Registration Fees');
        $rfp2 = $this->createPendingRfp('LTO Fees - Short Payment');

        $response = $this->actingAs($this->supervisor)->post(route('rfp.batch.reject'), [
            'rfp_ids' => [$rfp1->id, $rfp2->id],
            'reason' => 'Batch rejection due to budget freeze.',
        ]);

        $response->assertSessionHas('success');

        $rfp1->refresh();
        $rfp2->refresh();

        $this->assertSame('Rejected', $rfp1->status);
        $this->assertSame('Rejected', $rfp2->status);
        $this->assertStringContainsString('Batch rejection due to budget freeze.', $rfp1->notes);
        $this->assertStringContainsString('Batch rejection due to budget freeze.', $rfp2->notes);
    }

    public function test_staff_cannot_reject_or_batch_action_payment_requests(): void
    {
        $rfp = $this->createPendingRfp();

        $this->actingAs($this->staff)->post(route('rfp.reject', $rfp))
            ->assertForbidden();

        $this->actingAs($this->staff)->post(route('rfp.batch.approve'), ['rfp_ids' => [$rfp->id]])
            ->assertForbidden();

        $this->actingAs($this->staff)->post(route('rfp.batch.reject'), ['rfp_ids' => [$rfp->id]])
            ->assertForbidden();
    }

    public function test_non_pending_requests_cannot_be_rejected_or_batch_actioned(): void
    {
        $rfp = $this->createPendingRfp();
        $rfp->update(['status' => 'Paid']);

        $response = $this->actingAs($this->supervisor)->post(route('rfp.reject', $rfp));
        $response->assertSessionHas('error', 'Only requests awaiting approval can be rejected.');
        $this->assertSame('Paid', $rfp->fresh()->status);

        $batchApprove = $this->actingAs($this->supervisor)->post(route('rfp.batch.approve'), [
            'rfp_ids' => [$rfp->id],
        ]);
        $batchApprove->assertSessionHas('error', 'No eligible requests awaiting approval were approved.');
        $this->assertSame('Paid', $rfp->fresh()->status);

        $batchReject = $this->actingAs($this->supervisor)->post(route('rfp.batch.reject'), [
            'rfp_ids' => [$rfp->id],
        ]);
        $batchReject->assertSessionHas('error', 'No eligible requests awaiting approval were rejected.');
        $this->assertSame('Paid', $rfp->fresh()->status);
    }
}
