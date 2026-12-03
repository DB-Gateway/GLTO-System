<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RequestTimelineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationRequirementsTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('requirements')]
    public function test_or_and_cr_control_badges_steps_and_completed_queries(bool $plate, bool $or, bool $cr): void
    {
        [$staff, $record, $rfp, $item] = $this->registration($plate, $or, $cr);
        $complete = $or && $cr;
        // A stale upload answer must never override the vehicle's current answer.
        $item->update(['has_physical_plate' => ! $plate]);

        foreach (['For Approval', 'Processing', 'To be verified', 'Closed', 'Finished'] as $status) {
            $rfp->update(['status' => $status]);
            $request = $rfp->fresh();
            $this->assertSame($complete, $request->registrationRequirementsComplete());
            if (! $complete) $this->assertSame('On Going', $request->displayStatus());
            $steps = app(RequestTimelineService::class)->getTimelineSteps($request, $staff);
            $this->assertSame(2, $steps[1]['step_number']);
            $this->assertSame('Physical Plate, OR & CR Availability', $steps[1]['title']);
            $this->assertSame($complete ? 'completed' : 'current', $steps[1]['status']);
            $this->assertSame($complete && in_array($status, ['Closed', 'Finished'], true), $steps[2]['status'] === 'completed');
            $this->assertSame($complete, PaymentRequest::query()->withRegistrationRequirements()->whereKey($rfp->id)->exists());
        }

        $this->assertSame($complete, $record->fresh()->registrationRequirementsComplete());
        $this->assertSame($complete, LtoRecord::query()->withRegistrationRequirements()->whereKey($record->id)->exists());
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame($complete, $workflow->completedRegistrationUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertSame(! $complete, $workflow->ongoingRegistrationRequests(PaymentRequest::query())->whereKey($rfp->id)->exists());
        $this->assertSame($complete, $workflow->closedRegistrationRequests(PaymentRequest::query())->whereKey($rfp->id)->exists());
        $steps = app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $staff);
        $this->assertSame('Physical Plate, OR & CR Availability', $steps[1]['title']);
        $this->assertSame($complete, $steps[1]['status'] === 'completed');
        $annotated = $workflow->annotate(collect([$record->fresh()]), user: $staff)->first();
        $this->assertSame($complete ? 'REGISTERED' : 'On Going', $annotated->rfp_status);
    }

    public static function requirements(): array
    {
        return [
            [false, false, false], [false, false, true], [false, true, false], [false, true, true],
            [true, false, false], [true, false, true], [true, true, false], [true, true, true],
        ];
    }

    public function test_document_complete_requests_without_a_plate_are_registered(): void
    {
        [$staff, $record, $rfp] = $this->registration(false, true, true);
        $this->actingAs($staff);
        $this->get(route('lto.show', $record))->assertOk()->assertSeeText('Pending Transmittal');
        foreach ([route('rfp.show', $rfp), route('rfp.timeline')] as $url) {
            $this->get($url)->assertOk()->assertSeeText('Pending Transmittal')->assertSeeText('Physical Plate, OR & CR Availability')
                ->assertSeeText('Physical Plate Available')->assertSeeText('Official Receipt (OR)')->assertSeeText('Certificate of Registration (CR)');
        }
        $this->get(route('rfp.timeline', ['timeline_status' => 'processed']))->assertOk()->assertSeeText($rfp->rfp_number);
        $this->get(route('rfp.timeline', ['timeline_status' => 'processing']))->assertOk()->assertDontSeeText($rfp->rfp_number);
        $this->get(route('rfp.timeline', ['timeline_status' => 'on_going']))->assertOk()->assertDontSeeText($rfp->rfp_number);
        $this->get(route('rfp.export.list', ['scope' => 'timeline', 'timeline_status' => 'processed']))->assertOk()->assertDownload();
        $this->get(route('lto.index', ['unit_status' => 'completed_registration']))->assertOk()->assertSee('id="lto-vehicle-row-'.$record->id.'"', false);
    }

    public function test_detail_pages_show_confirm_buttons_and_saved_undo_in_place_of_plate_switches(): void
    {
        [$staff, $record, $rfp] = $this->registration(false, true, true);
        $this->actingAs($staff);
        foreach ([false, true] as $available) {
            $record->update(['has_physical_plate' => $available]);
            $ltoResponse = $this->get(route('lto.show', $record))->assertOk()
                ->assertSee('physical-plate-confirmation.js')
                ->assertDontSee('data-physical-plate-switch', false);
            $document = new \DOMDocument;
            @$document->loadHTML($ltoResponse->getContent());
            $xpath = new \DOMXPath($document);
            $this->assertSame(1, $xpath->query('//*[@data-saved-physical-plate]//button[@data-confirm-physical-plate]')->length);
            $this->assertSame($available ? 1 : 0, $xpath->query('//*[@data-saved-physical-plate]//button[@data-confirm-physical-plate and @disabled]')->length);
            $this->assertSame($available ? 0 : 1, $xpath->query('//*[@data-saved-physical-plate]//button[@data-undo-physical-plate and @hidden]')->length);

            $this->get(route('rfp.show', $rfp))->assertOk()
                ->assertDontSee('data-saved-physical-plate', false);
        }

        $record->update(['branch' => 'HONDA MAKATI']);
        $viewer = User::factory()->create(['role' => User::ROLE_GM, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $this->actingAs($viewer);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('')->assertDontSee('data-confirm-physical-plate', false);
        $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertDontSee('')->assertDontSee('data-saved-physical-plate', false);
    }

    public function test_plate_toggle_does_not_reopen_a_completed_registration(): void
    {
        [$staff, $record, $rfp] = $this->registration(false, true, true);
        $rfp->update(['status' => 'Processing']);
        $this->actingAs($staff)->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('display_status', 'Pending Transmittal');
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => false, 'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('display_status', 'Pending Transmittal');
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertNotNull($rfp->fresh()->closed_at);
    }

    public function test_one_incomplete_vehicle_keeps_the_entire_batch_on_going(): void
    {
        [$staff, $record, $rfp] = $this->registration(true, true, true);
        $rfp->items()->create(['amount' => 1, 'has_physical_plate' => true, 'unit_snapshot' => ['cs_no' => 'MISSING-DOCS']]);
        $this->assertSame('On Going', $rfp->fresh()->displayStatus());
        $this->assertFalse(PaymentRequest::query()->withRegistrationRequirements()->whereKey($rfp->id)->exists());
        $this->assertSame('current', app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $staff)[1]['status']);
    }

    public function test_corrections_block_completion_after_the_transfer_milestone(): void
    {
        [$staff, $record, $rfp, $item] = $this->registration(true, true, true);
        $item->update(['registration_correction_requested_at' => now()]);
        $rfp->update(['transfer_status' => AreaTransferRequest::STATUS_ACCEPTED, 'transfer_from_area' => 'CEBU', 'transfer_to_area' => 'NCR']);
        $steps = app(RequestTimelineService::class)->getTimelineSteps($rfp->fresh(), $staff);
        $this->assertTrue($steps[1]['is_transfer']);
        $this->assertSame('completed', $steps[1]['status']);
        $this->assertSame('Physical Plate, OR & CR Availability', $steps[2]['title']);
        $this->assertSame('current', $steps[2]['status']);
        $this->assertSame('On Going', $rfp->fresh()->displayStatus());
        $this->assertFalse(PaymentRequest::query()->withRegistrationRequirements()->whereKey($rfp->id)->exists());
    }

    public function test_imported_registration_uses_the_same_requirements(): void
    {
        [$staff, $record] = $this->registration(false, false, false);
        $record->paymentRequestItems()->delete();
        $record->update(['imported_closed_at' => now(), 'yana_status' => 'Closed']);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $record->importedRegistrationDocuments()->create($this->document($type));
        }
        $this->assertTrue($record->fresh()->registrationRequirementsComplete());
        $this->actingAs($staff)->get(route('lto.show', $record))->assertOk()->assertSeeText('Pending Transmittal');
        $this->assertSame('completed', app(RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $staff)[1]['status']);
    }

    public function test_sign_off_does_not_flag_an_optional_physical_plate(): void
    {
        [$staff, $record, $rfp] = $this->registration(false, true, true);
        Storage::fake('registration_documents');
        foreach ($rfp->items()->first()->registrationDocuments as $document) {
            Storage::disk($document->disk)->put($document->path, 'registration document');
        }
        $this->actingAs($staff)->postJson(route('rfp.finish', $rfp), ['verified' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['official_receipt', 'certificate_of_registration'])
            ->assertJsonMissingValidationErrors('registration');
        $this->assertSame('Closed', $rfp->fresh()->status);
        $this->assertSame('REGISTERED', $rfp->fresh()->displayStatus());
    }

    public function test_a_newer_registration_with_missing_documents_overrides_an_older_complete_one(): void
    {
        [$staff, $record, $rfp] = $this->registration(true, true, true);
        $newer = $rfp->replicate();
        $newer->rfp_number = 'RFP-'.Str::uuid();
        $newer->status = 'Processing';
        $newer->save();
        $newer->items()->create(['lto_record_id' => $record->id, 'amount' => 1]);
        $this->assertFalse($record->fresh()->registrationRequirementsComplete());
        $this->assertFalse(LtoRecord::query()->withRegistrationRequirements()->whereKey($record->id)->exists());
    }

    private function registration(bool $plate, bool $or, bool $cr): array
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create(['cs_no' => 'REQUIREMENTS-'.Str::uuid(), 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Requirements Customer',
            'branch' => 'NCR', 'region' => 'NCR', 'status' => 'Closed', 'has_physical_plate' => $plate, 'created_by' => $staff->id]);
        $rfp = PaymentRequest::create(['rfp_number' => 'RFP-'.Str::uuid(), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check', 'check_pay_to' => 'LTO NCR',
            'total_amount' => 1, 'status' => 'Closed', 'requested_by' => $staff->id]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'amount' => 1, 'has_physical_plate' => $plate]);
        foreach (['official_receipt' => $or, 'certificate_of_registration' => $cr] as $type => $uploaded) {
            if ($uploaded) {
                $item->registrationDocuments()->create($this->document($type));
            }
        }

        return [$staff, $record, $rfp, $item];
    }

    private function document(string $type): array
    {
        return ['document_type' => $type, 'disk' => 'registration_documents', 'path' => Str::uuid().'.pdf',
            'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100];
    }
}
