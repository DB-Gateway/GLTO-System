<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LifecycleProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_requirements_wait_while_documents_are_in_progress(): void
    {
        [$user, $record, $rfp] = $this->registration();
        // Old closure metadata must not activate closure while documents are missing.
        $rfp->update(['status' => 'Closed', 'closed_at' => now()]);
        $steps = app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user);
        $this->assertSame(['completed', 'current', 'pending', 'pending'], array_column($steps, 'status'));
        $this->assertOnlyCurrent($steps, 'OR & CR Availability');
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $user), 'LTO Documents Processing');
    }

    public function test_a_vehicle_without_an_rfp_does_not_activate_submission_after_step_two(): void
    {
        [$user, $record, $rfp] = $this->registration();
        $rfp->items()->delete();
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $user);
        $this->assertSame(['completed', 'current', 'pending', 'pending'], array_column($steps, 'status'));
    }

    #[DataProvider('transferTargets')]
    public function test_an_awaiting_transfer_keeps_three_stages_and_pauses_registration_until_acceptance(string $target): void
    {
        [$user, $record, $rfp] = $this->registration();
        $transfer = $this->transfer($target === 'vehicle' ? $record : $rfp, $user);
        $documentTitle = $target === 'vehicle' ? 'LTO Documents Processing' : 'OR & CR Availability';
        $service = app(RequestTimelineService::class);
        $steps = $target === 'vehicle'
            ? $service->getVehicleTimelineSteps($record->fresh(), $user)
            : $service->getTimelineSteps($rfp->fresh(), $user);
        $this->assertCount(6, $steps);
        $this->assertOnlyCurrent($steps, 'Area review: NCR → CEBU');
        $transferSteps = array_values(array_filter($steps, fn ($step) => $step['is_transfer'] ?? false));
        $this->assertSame(['initiation', 'decision'], array_column($transferSteps, 'transfer_phase'));
        $this->assertSame(['completed', 'current'], array_column($transferSteps, 'status'));
        $this->assertSame('pending', collect($steps)->firstWhere('title', $documentTitle)['status']);

        $transfer->update(['status' => AreaTransferRequest::STATUS_ACCEPTED, 'responded_by' => $user->id, 'responded_at' => now()]);
        $accepted = $target === 'vehicle'
            ? $service->getVehicleTimelineSteps($record->fresh(), $user)
            : $service->getTimelineSteps($rfp->fresh(), $user);
        $this->assertSame('completed', $accepted[1]['status']);
        $this->assertOnlyCurrent($accepted, $documentTitle);
    }

    public static function transferTargets(): array
    {
        return [['vehicle'], ['request']];
    }

    public function test_vehicle_lifecycle_uses_the_transfer_of_its_linked_rfp(): void
    {
        [$user, $record, $rfp] = $this->registration();
        $transfer = $this->transfer($rfp, $user);
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $user);
        $this->assertCount(6, $steps);
        $this->assertOnlyCurrent($steps, 'Area review: NCR → CEBU');
        $this->assertSame('pending', collect($steps)->firstWhere('title', 'LTO Documents Processing')['status']);

        $transfer->update(['status' => AreaTransferRequest::STATUS_ACCEPTED, 'responded_at' => now()]);
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $user), 'LTO Documents Processing');
    }

    public function test_rejected_transfers_pause_registration_until_cancelled(): void
    {
        [$user, $record, $rfp] = $this->registration();
        $transfer = $this->transfer($rfp, $user);
        $transfer->update(['status' => AreaTransferRequest::STATUS_REJECTED, 'responded_at' => now()]);
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user), 'Transfer rejected: NCR → CEBU');
        $transfer->update(['status' => AreaTransferRequest::STATUS_CANCELLED]);
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user), 'OR & CR Availability');
    }

    public function test_completed_requirements_activate_closure_and_finished_requests_have_no_active_step(): void
    {
        [$user, $record, $rfp] = $this->registration();
        $record->update(['has_physical_plate' => true, 'has_original_cr' => true]);
        $this->documents($rfp->items()->first());
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user), 'Request Registered & Final Sign-off');
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $user), 'Transmittal');
        $rfp->update(['status' => 'Finished', 'finished_at' => now()]);
        $steps = app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user);
        $this->assertEmpty(array_filter($steps, fn ($step) => $step['status'] === 'current'));
        $this->assertSame(['completed', 'completed', 'completed', 'pending'], array_column($steps, 'status'));
    }

    public function test_terminal_requests_have_no_active_lifecycle_step(): void
    {
        [$user, $record, $rfp] = $this->registration();
        foreach (['Cancelled', 'Rejected'] as $status) {
            $rfp->update(['status' => $status]);
            $steps = app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user);
            $this->assertEmpty(array_filter($steps, fn ($step) => $step['status'] === 'current'));
            $this->assertSame('failed', end($steps)['status']);
        }
    }

    public function test_imported_registrations_pause_their_requirements_during_transfer(): void
    {
        [$user, $record] = $this->registration();
        $record->update(['imported_closed_at' => now()]);
        $transfer = $this->transfer($record, $user);
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $user);
        $this->assertCount(5, $steps);
        $this->assertSame(range(1, 5), array_column($steps, 'step_number'));
        $this->assertOnlyCurrent($steps, 'Area review: NCR → CEBU');
        $this->assertSame('pending', $steps[4]['status']);
    }

    public function test_pending_transfers_pause_short_payment_substeps_and_standalone_payment_progress(): void
    {
        [$user, $record, $rfp] = $this->registration();
        $short = $rfp->replicate();
        $short->fill(['rfp_number' => 'RFP-'.Str::uuid(), 'source_rfp_id' => $rfp->id,
            'request_type' => LtoRequestWorkflow::SHORT_PAYMENT, 'status' => 'Approved'])->save();
        $short->items()->create(['lto_record_id' => $record->id, 'amount' => 1]);
        $this->transfer($rfp, $user);
        $steps = app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $user);
        $this->assertOnlyCurrent($steps, 'Area review: NCR → CEBU');
        $substeps = collect($steps)->flatMap(fn ($step) => $step['short_payments'] ?? [])->flatMap(fn ($group) => $group['steps']);
        $this->assertNotEmpty($substeps);
        $this->assertCount(0, $substeps->where('status', 'current'));
        $this->transfer($short, $user);
        $this->assertOnlyCurrent(app(RequestTimelineService::class)->getTimelineSteps($short->fresh(), $user), 'Area review: NCR → CEBU');
    }

    public function test_all_three_pages_render_one_active_main_step_before_and_after_transfer_acceptance(): void
    {
        [$user, $record, $rfp] = $this->registration();
        $this->actingAs($user);
        $documentTitles = ['OR & CR Availability', 'LTO Documents Processing'];
        $pages = [
            [route('rfp.show', $rfp), $documentTitles],
            [route('lto.show', $record), $documentTitles],
            [route('rfp.timeline'), $documentTitles],
        ];
        foreach ($pages as [$url, $title]) {
            $this->assertPageCurrent($url, $title);
        }
        $transfer = $this->transfer($rfp, $user);
        foreach ($pages as [$url]) {
            $this->assertPageCurrent($url, 'Area review: NCR → CEBU');
        }
        $transfer->update(['status' => AreaTransferRequest::STATUS_ACCEPTED, 'responded_at' => now()]);
        foreach ($pages as [$url, $title]) {
            $this->assertPageCurrent($url, $title);
        }
    }

    private function assertOnlyCurrent(array $steps, string $title): void
    {
        $this->assertSame([$title], array_values(array_column(array_filter($steps, fn ($step) => $step['status'] === 'current'), 'title')));
    }

    private function assertPageCurrent(string $url, string|array $titles): void
    {
        $html = $this->followingRedirects()->get($url)->assertOk()->getContent();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $nodes = (new \DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " timeline-step-item ") and contains(concat(" ", normalize-space(@class), " "), " step-current ")]');
        $this->assertCount(1, $nodes);
        $text = $nodes->item(0)->textContent;
        $this->assertTrue(
            collect((array) $titles)->contains(fn (string $title): bool => str_contains($text, $title)),
            'The active lifecycle step did not contain any expected title: '.implode(', ', (array) $titles)
        );
    }

    private function registration(): array
    {
        $user = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create(['brand' => 'HONDA', 'branch' => 'NCR', 'region' => 'NCR', 'model' => 'CITY',
            'customer' => 'Lifecycle Customer', 'cs_no' => 'LIFECYCLE-'.Str::uuid(), 'status' => 'Under Registration',
            'yana_status' => 'For Request', 'created_by' => $user->id]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR',
            'total_amount' => 1, 'status' => 'Processing', 'requested_by' => $user->id]);
        $rfp->items()->create(['lto_record_id' => $record->id, 'amount' => 1]);

        return [$user, $record, $rfp];
    }

    private function transfer(LtoRecord|PaymentRequest $target, User $user): AreaTransferRequest
    {
        return AreaTransferRequest::create([
            $target instanceof LtoRecord ? 'lto_record_id' : 'payment_request_id' => $target->id,
            'from_area' => 'NCR', 'to_area' => 'CEBU', 'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $user->id,
        ]);
    }

    private function documents($item): void
    {
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $item->registrationDocuments()->create(['document_type' => $type, 'disk' => 'registration_documents',
                'path' => $type.'.pdf', 'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100]);
        }
    }
}
