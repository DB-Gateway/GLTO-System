<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ConsolidatedTransmittalTimelineTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('registrationFlows')]
    public function test_transmittal_stays_one_milestone_through_preparation_upload_completion_and_undo(bool $imported, bool $split): void
    {
        Storage::fake('registration_documents');
        Storage::disk('registration_documents')->put('proof.pdf', '%PDF-1.4 registration document');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $this->actingAs($staff);
        [$record, $request] = $this->registration($staff, $imported, ! $split);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $forms = [];

        $assertProgress = function (bool $complete, int $awaitingPreparation, int $awaitingScan) use ($record, $request, $staff, $dealer, $imported, &$forms): void {
            $service = app(RequestTimelineService::class);
            foreach ([$staff, $dealer] as $viewer) {
                $timelines = [[$service->getVehicleTimelineSteps($record->fresh(), $viewer), $viewer === $dealer ? 6 : ($imported ? 3 : 5)]];
                if ($request) {
                    $timelines[] = [$service->getTimelineSteps($request->fresh(), $viewer), $viewer === $dealer ? 6 : 4];
                }
                foreach ($forms as $form) {
                    $timelines[] = [$service->getCustomerTransmittalTimelineSteps($form->fresh(), $viewer), 4];
                }
                foreach ($timelines as [$steps, $count]) {
                    $this->assertCount($count, $steps);
                    $this->assertSame(range(1, $count), array_column($steps, 'step_number'));
                    $transmittals = collect($steps)->filter(fn ($step) => isset($step['customer_transmittal']));
                    $this->assertCount(1, $transmittals);
                    $step = $transmittals->first();
                    $this->assertSame($viewer === $dealer ? 'Customer Transmittal' : 'Dealer Transmittal', $step['title']);
                    $this->assertSame($complete ? 'completed' : 'current', $step['status']);
                    $this->assertSame(1, $step['customer_transmittal']['total']);
                    $this->assertSame((int) $complete, $step['customer_transmittal']['transmitted']);
                    $this->assertSame($awaitingPreparation, $step['customer_transmittal']['awaiting_preparation']);
                    $this->assertSame($awaitingScan, $step['customer_transmittal']['awaiting_scan']);
                    $this->assertSame(array_map(fn ($form) => $form->reference(), $forms), array_column($step['customer_transmittal']['forms'], 'reference'));
                }
            }
        };

        $assertProgress(false, 1, 0);
        $forms[] = $workflow->create($staff, [$record->id]);
        $assertProgress(false, 0, 1);
        $workflow->upload($forms[0], $staff, $this->scan());
        $assertProgress(! $split, $split ? 1 : 0, 0);

        if ($split) {
            $record->update(['has_physical_plate' => true]);
            $assertProgress(false, 1, 0);
            $forms[] = $workflow->create($staff, [$record->id]);
            $assertProgress(false, 0, 1);
            $workflow->upload($forms[1], $staff, $this->scan());
            $assertProgress(true, 0, 0);
        }

        foreach ([$staff, $dealer] as $viewer) {
            $this->actingAs($viewer);
            $urls = [route('lto.show', $record), route('rfp.timeline', ['selected_rfp' => $request?->id ?? -$record->id])];
            if ($request) {
                $urls[] = route('rfp.show', $request);
            }
            foreach ($forms as $form) {
                $urls[] = route('customer-transmittals.show', $form);
            }
            foreach ($urls as $url) {
                $page = $this->get($url)->assertOk();
                $document = new \DOMDocument;
                @$document->loadHTML($page->getContent());
                $xpath = new \DOMXPath($document);
                $panels = $xpath->query('//*[@data-customer-transmittal-timeline]');
                $this->assertCount(1, $panels, $url);
                $this->assertCount(count($forms), $xpath->query('.//*[@data-timeline-transmittal-form]', $panels->item(0)), $url);
                foreach ($forms as $form) {
                    $this->assertStringContainsString($form->reference(), $panels->item(0)->textContent);
                }
            }
        }

        $this->actingAs($staff);
        $workflow->undo(end($forms)->fresh(), $staff);
        $assertProgress(false, 0, 1);
    }

    public static function registrationFlows(): array
    {
        return [
            'RFP with one form' => [false, false],
            'RFP with two forms' => [false, true],
            'import with one form' => [true, false],
            'import with two forms' => [true, true],
        ];
    }

    private function registration(User $staff, bool $imported, bool $plate): array
    {
        $record = LtoRecord::create([
            'cs_no' => 'CONSOLIDATED-TIMELINE', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Timeline Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => $plate, 'transmittal_type' => 'Cash', 'created_by' => $staff->id,
            'imported_closed_at' => $imported ? now() : null, 'imported_closed_by' => $imported ? $staff->id : null,
        ]);
        $request = null;
        $documents = $record->importedRegistrationDocuments();
        if (! $imported) {
            $request = PaymentRequest::create([
                'rfp_number' => 'CONSOLIDATED-RFP', 'request_series_code' => 'HON-NCR-CONSOLIDATED',
                'request_type' => LtoRequestWorkflow::REGISTRATION, 'status' => 'Registered', 'closed_at' => now(),
                'brand' => 'HONDA', 'from_region' => 'NCR', 'requested_by' => $staff->id, 'requested_date' => now(),
            ]);
            $item = $request->items()->create(['lto_record_id' => $record->id, 'has_physical_plate' => $plate, 'amount' => 100]);
            $documents = $item->registrationDocuments();
        }
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $documents->create(['document_type' => $type, 'disk' => 'registration_documents', 'path' => 'proof.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20]);
        }

        return [$record, $request];
    }

    private function scan(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed transmittal');
    }
}
