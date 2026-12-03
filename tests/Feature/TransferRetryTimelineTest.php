<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RequestTimelineService;
use App\Services\TransferTimeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferRetryTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_retry_continues_the_original_three_steps_and_only_latest_rejection_pauses_processing(): void
    {
        [$source, $destination, $record] = $this->vehicle();
        $first = $this->attempt($record, $source, $destination, 'Rejected', 3, 'Original endorsement', 'Missing signature');
        $timeline = app(TransferTimeline::class);
        $steps = $timeline->steps([$first]);
        $this->assertSame([1, 2, 3], array_column($steps, 'step_number'));
        $this->assertSame(['Initiated', 'Area review', 'Rejected'], array_column($steps, 'transfer_phase_title'));
        $this->assertSame(['completed', 'completed', 'current'], array_column($steps, 'status'));
        $this->assertSame('Awaiting correction or cancellation', $steps[2]['role_label']);

        $retry = $this->attempt($record, $source, $destination, 'Awaiting Approval', 2, 'Signed endorsement added');
        $steps = $timeline->steps([$first, $retry]);
        $this->assertSame(range(1, 6), array_column($steps, 'step_number'));
        $this->assertSame(['completed', 'completed', 'completed', 'completed', 'current', 'pending'], array_column($steps, 'status'));
        $this->assertSame('Rejected', $steps[2]['transfer_outcome']);
        $this->assertSame('Missing signature', $steps[2]['transfer_context']['reason']);
        $this->assertSame(['Resubmitted', 'Area review', 'Awaiting decision'], array_column(array_slice($steps, 3), 'transfer_phase_title'));
        $this->assertSame('Signed endorsement added', $steps[3]['transfer_context']['remarks']);

        $retry->update(['status' => 'Rejected', 'response_notes' => 'Please attach authorization.', 'responded_at' => now()->subHour()]);
        $last = $this->attempt($record, $source, $destination, 'Accepted', 1, 'Authorization added');
        $record->update(['transfer_status' => 'Transferred', 'region' => 'CEBU']);
        $steps = $timeline->steps([$first->fresh(), $retry->fresh(), $last]);
        $this->assertSame(range(1, 9), array_column($steps, 'step_number'));
        $this->assertSame(array_fill(0, 9, 'completed'), array_column($steps, 'status'));
        $decisions = array_values(array_filter($steps, fn ($step) => $step['transfer_phase'] === 'decision'));
        $this->assertSame(['Rejected', 'Rejected', 'Approved'], array_column($decisions, 'transfer_outcome'));
        $this->assertSame('Accepted', $steps[8]['transfer_phase_title']);

        $this->actingAs($destination)->get(route('transfers.show', $last))->assertOk()
            ->assertSeeInOrder(['Step 1: Initiated', 'Step 2: Area review', 'Step 3: Rejected', 'Step 4: Resubmitted', 'Step 5: Area review', 'Step 6: Rejected', 'Step 7: Resubmitted', 'Step 8: Area review', 'Step 9: Accepted']);

        $processing = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $destination);
        $attemptSteps = array_values(array_filter($processing, fn ($step) => $step['is_transfer'] ?? false));
        $this->assertCount(9, $attemptSteps);
        $this->assertSame(range(2, 10), array_column($attemptSteps, 'step_number'));
        $this->assertEmpty(array_filter($attemptSteps, fn ($step) => $step['status'] === 'current'));
    }

    public function test_new_rfp_and_processing_history_retain_all_vehicle_transfer_attempts_and_files(): void
    {
        [$source, $destination, $record] = $this->vehicle();
        $first = $this->attempt($record, $source, $destination, 'Rejected', 3, 'Initial transfer remarks', 'Wrong endorsement');
        $approved = $this->attempt($record, $source, $destination, 'Accepted', 1, 'Corrected endorsement attached');
        foreach ([$first, $approved] as $attempt) {
            $attempt->documents()->create(['disk' => 'local', 'path' => 'timeline/'.$attempt->id.'.pdf', 'original_name' => 'endorsement-'.$attempt->id.'.pdf', 'mime_type' => 'application/pdf', 'size' => 2048]);
        }
        $record->update(['transfer_status' => 'Transferred', 'region' => 'CEBU', 'branch' => 'CEBU']);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-TRANSFER-HISTORY', 'request_series_code' => 'HON CEB 11 101 26',
            'request_type' => 'LTO Registration Fees', 'from_region' => 'CEBU', 'brand' => 'HONDA',
            'requested_date' => now()->toDateString(), 'payment_mode' => 'Check', 'check_pay_to' => 'LTO CEBU',
            'total_amount' => 100, 'amount_in_words' => 'ONE HUNDRED PESOS ONLY', 'status' => 'For Approval', 'requested_by' => $destination->id,
        ]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Registration', 'amount' => 100]);

        $service = app(RequestTimelineService::class);
        $steps = $service->getTimelineSteps($rfp->fresh(), $destination);
        $this->assertSame(range(1, 9), array_column($steps, 'step_number'));
        $this->assertSame('Rejected', $steps[2]['transfer_outcome']);
        $this->assertSame('Approved', $steps[5]['transfer_outcome']);
        $this->assertSame('Request Created (RFP Submitted)', $steps[6]['title']);
        $this->assertSame('endorsement-'.$first->id.'.pdf', $steps[0]['transfer_context']['documents'][0]['name']);

        $historyPage = $this->actingAs($destination)->get(route('rfp.timeline', ['timeline_status' => 'all']))->assertOk()
            ->assertSee('Initial transfer remarks')->assertSee('Wrong endorsement')->assertSee('Corrected endorsement attached')
            ->assertSee('endorsement-'.$first->id.'.pdf')->assertSee('endorsement-'.$approved->id.'.pdf')
            ->assertSee('Step 4: Transfer resubmitted:');
        $html = new \DOMDocument;
        @$html->loadHTML($historyPage->getContent());
        $xpath = new \DOMXPath($html);
        $filename = $xpath->query('//a[@data-preview-url="'.route('transfers.documents.preview', [$first, $first->documents()->first()]).'"]');
        $this->assertCount(1, $filename);
        $this->assertSame('endorsement-'.$first->id.'.pdf', trim($filename->item(0)->textContent));
        $this->assertCount(1, $xpath->query('//*[@data-document-viewer="transfer"]'));
        $this->assertCount(0, $xpath->query('//*[@data-document-viewer="transfer"]/ancestor::tr'));
        $this->get(route('lto.show', $record))->assertOk()->assertSee('Initial transfer remarks')->assertSee('Wrong endorsement');
    }

    public function test_cancelling_a_rejected_transfer_keeps_rejection_and_adds_cancellation_step(): void
    {
        [$source, $destination, $record] = $this->vehicle();
        $transfer = $this->attempt($record, $source, $destination, 'Cancelled', 3, 'Original request', 'Signature missing');
        $transfer->update(['undo_history' => [[
            'action' => 'cancel_rejected', 'cancelled_at' => now()->subHour()->toIso8601String(),
            'cancelled_by' => $source->id, 'cancelled_by_name' => $source->name,
            'reason' => 'We will process in the source area.', 'previous_status' => 'Rejected',
        ]]]);
        $steps = app(TransferTimeline::class)->steps([$transfer]);
        $this->assertSame([1, 2, 3, 4], array_column($steps, 'step_number'));
        $this->assertSame(['Initiated', 'Area review', 'Rejected', 'Cancelled'], array_column($steps, 'transfer_phase_title'));
        $this->assertSame('Signature missing', $steps[2]['transfer_context']['reason']);
        $this->assertSame('We will process in the source area.', $steps[3]['details']);
        $this->assertSame($source->name, $steps[3]['actor']);
        $this->assertSame(array_fill(0, 4, 'completed'), array_column($steps, 'status'));
        $history = $transfer->undo_history;
        $history[0]['undone_at'] = now()->toIso8601String();
        $transfer->update(['status' => 'Rejected', 'undo_history' => $history]);
        $restored = app(TransferTimeline::class)->steps([$transfer]);
        $this->assertCount(3, $restored);
        $this->assertSame('current', $restored[2]['status']);
        $this->assertSame('Signature missing', $restored[2]['transfer_context']['reason']);
    }

    private function vehicle(): array
    {
        $source = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'NCR', 'status' => 'active']);
        $destination = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'region' => 'CEBU', 'status' => 'active']);
        $record = LtoRecord::create(['brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'RETRY-TIMELINE', 'customer' => 'TRANSFER CUSTOMER',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'region' => 'NCR', 'branch' => 'NCR', 'created_by' => $source->id]);

        return [$source, $destination, $record];
    }

    private function attempt(LtoRecord $record, User $source, User $destination, string $status, int $hoursAgo, string $remarks, ?string $reason = null): AreaTransferRequest
    {
        return AreaTransferRequest::forceCreate([
            'lto_record_id' => $record->id, 'from_area' => 'NCR', 'to_area' => 'CEBU', 'status' => $status,
            'requested_by' => $source->id, 'responded_by' => $status === 'Awaiting Approval' ? null : $destination->id,
            'responded_at' => $status === 'Awaiting Approval' ? null : now()->subHours($hoursAgo)->addMinutes(10),
            'transfer_notes' => $remarks, 'response_notes' => $reason, 'created_at' => now()->subHours($hoursAgo),
        ]);
    }
}
