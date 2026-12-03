<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RegistrationSaveRequestRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('registration_documents');
    }

    public function test_physical_plate_confirmation_is_enabled_on_a_new_request(): void
    {
        [$staff, $rfp] = $this->request();
        $response = $this->actingAs($staff)->get(route('rfp.show', $rfp))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//*[@data-physical-plate-container and @data-loading-exempt]//button[@data-confirm-physical-plate and not(@disabled)]')->length);
        $response->assertSee('data-plate-locked="false"', false);
    }

    public function test_save_request_requires_or_and_cr_together(): void
    {
        [$staff, $rfp, $item] = $this->request();

        $this->actingAs($staff)->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('only-or.pdf'),
            'has_physical_plate' => true,
        ])->assertSessionHasErrors('registration');

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->actingAs($staff)->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('SAVE REQUEST CUSTOMER OR.pdf'),
            'certificate_of_registration' => $this->pdf('SAVE REQUEST CUSTOMER CR.pdf'),
            'has_physical_plate' => true,
            'mismatch_acknowledged' => true,
        ])->assertSessionHasErrors('physical_plate_confirmed');

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame('Approved', $rfp->fresh()->status);
    }

    public function test_saved_partial_and_registered_requests_show_save_and_require_request_undo_first(): void
    {
        foreach ([false, true] as $hasPhysicalPlate) {
            [$staff, $rfp, $item] = $this->request();
            $this->actingAs($staff);
            $item->record->update(['has_original_cr' => true]);
            $this->savePair($rfp, $item, $hasPhysicalPlate);
            $response = $this->get(route('rfp.show', $rfp))->assertOk();
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $this->assertSame(1, $xpath->query('//form[@data-registration-saved="true"]//button[@data-vehicle-upload-submit and @disabled and not(@hidden)]')->length);
            $this->assertSame(1, $xpath->query('//button[@data-undo-registration-request and not(@hidden)]')->length);
            $this->assertSame(1, $xpath->query('//button[@data-undo-registration-request and contains(concat(" ", normalize-space(@class), " "), " btn-secondary ") and not(contains(concat(" ", normalize-space(@class), " "), " btn-primary "))]')->length);
            $this->assertSame(2, $xpath->query('//button[@data-undo-registration-document and @hidden and @disabled]')->length);
            $plate = '//*[@data-physical-plate-container]//button[@data-confirm-physical-plate and @disabled and not(@hidden)]';
            $this->assertSame($hasPhysicalPlate ? 'Yes' : 'Confirm', $xpath->evaluate('normalize-space('.$plate.')'));
            $this->assertSame(0, $xpath->query('//*[@data-physical-plate-answer]')->length);
            $this->assertSame(1, $xpath->query('//button[@data-undo-physical-plate and @hidden and @disabled]')->length);
        }
    }

    public function test_or_cr_without_plate_is_partial_and_the_plate_confirmation_stays_locked_until_undo(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $recordId = $item->lto_record_id;
        $item->record->update(['has_original_cr' => true]);
        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('tone-cyan">Completed Registration</span>', false)
            ->assertDontSee('tone-green">Completed Transmittal</span>', false);

        $this->savePair($rfp, $item);

        $record = $item->record->fresh();
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertTrue($record->isPartiallyRegistered());
        $this->assertFalse($rfp->fresh()->registrationRequirementsComplete());
        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSeeText('Partially Registered')
            ->assertSee('data-plate-locked="true"', false)
            ->assertSeeText('Undo Request');

        $this->assertSame('Pending Transmittal (LTO)', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record, $staff));
        $this->assertSame('Pending Transmittal (LTO)', app(LtoRequestWorkflow::class)->requestDisplayStatus($rfp->fresh(), $staff));
        $this->assertTrue(app(LtoRequestWorkflow::class)->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->get(route('lto.index'))->assertOk()->assertSeeText('Pending Transmittal (LTO)');
        $this->assertDashboardBadge($recordId, 'Pending Transmittal (LTO)', 'amber');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 0);

        foreach ($item->registrationDocuments()->get() as $document) {
            $this->post(route('rfp.registration.undo', [$rfp, $item, $document]))
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertSee('data-plate-locked="false"', false);

        $this->savePair($rfp, $item, hasPhysicalPlate: true);
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertTrue($rfp->fresh()->registrationRequirementsComplete());
        $this->assertSame('REGISTERED', app(LtoRequestWorkflow::class)->requestDisplayStatus($rfp->fresh(), $staff));
        $this->assertSame('REGISTERED', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record->fresh(), $staff));
        $this->assertTrue(app(LtoRequestWorkflow::class)->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertDashboardBadge($recordId, 'Completed Registration', 'cyan');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 0);

        $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Pending Transmittal (LTO)', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record->fresh(), $staff));
        $this->assertSame('Pending Transmittal (LTO)', app(LtoRequestWorkflow::class)->requestDisplayStatus($rfp->fresh(), $staff));
        $this->assertTrue(app(LtoRequestWorkflow::class)->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->assertDashboardBadge($recordId, 'Pending Transmittal (LTO)', 'amber');

        $transmittal = $record->fresh()->customerTransmittal;
        $this->post(route('customer-transmittals.upload', $transmittal), [
            'document' => UploadedFile::fake()->createWithContent('signed-transmittal.pdf', "%PDF-1.4\nSigned transmittal"),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Pending Transmittal (Dealer)', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record->fresh(), $staff));
        $this->assertSame('Pending Transmittal (Dealer)', app(LtoRequestWorkflow::class)->requestDisplayStatus($rfp->fresh(), $staff));
        $this->assertDashboardBadge($recordId, 'Pending Transmittal (Dealer)', 'amber');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 0);

        $record->fresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $this->assertSame('Transmitted', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record->fresh(), $staff));
        $this->assertSame('Transmitted', app(LtoRequestWorkflow::class)->requestDisplayStatus($rfp->fresh(), $staff));
        $this->assertDashboardBadge($recordId, 'Completed Transmittal', 'green');
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 0)->assertViewHas('transmittedCount', 1);
    }

    public function test_undo_request_reopens_only_the_selected_vehicle_and_save_restores_registration(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $item->record->update(['has_original_cr' => true]);
        $this->savePair($rfp, $item, true);
        $otherRecord = $item->record->replicate();
        $otherRecord->cs_no = 'OTHER-'.Str::uuid();
        $otherRecord->save();
        $other = $rfp->items()->create(['lto_record_id' => $otherRecord->id, 'amount' => 1, 'has_physical_plate' => true]);
        $documentIds = $item->registrationDocuments()->pluck('id')->all();
        $this->postJson(route('rfp.registration.reopen', [$rfp, $item]))->assertOk();
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertNotNull($item->fresh()->registration_correction_requested_at);
        $this->assertNull($other->fresh()->registration_correction_requested_at);
        $this->assertSame($documentIds, $item->registrationDocuments()->pluck('id')->all());
        $this->assertTrue($item->record->fresh()->has_physical_plate);
        $this->assertSame('On Going', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($item->record->fresh(), $staff));
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSeeText('In Progress')->assertSee('data-registration-reopened="true"', false);
        $other->delete();
        $this->postJson(route('rfp.registration.save', [$rfp, $item]))->assertOk();
        $this->assertNull($item->fresh()->registration_correction_requested_at);
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertSame($documentIds, $item->registrationDocuments()->pluck('id')->all());
    }

    public function test_plate_is_saved_before_documents_and_document_upload_and_undo_preserve_it(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $item->record->update(['has_original_cr' => true]);
        $this->patchJson(route('rfp.registration.physical-plate', [$rfp, $item]), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('has_physical_plate', true);
        $this->assertTrue($item->record->fresh()->has_physical_plate);
        $this->assertSame(0, $item->registrationDocuments()->count());
        $this->assertSame('On Going', $rfp->fresh()->displayStatus());
        $this->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('SAVE REQUEST CUSTOMER OR.pdf'),
            'certificate_of_registration' => $this->pdf('SAVE REQUEST CUSTOMER CR.pdf'),
            'mismatch_acknowledged' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($item->record->fresh()->has_physical_plate);
        $this->assertSame('REGISTERED', $rfp->fresh()->displayStatus());
        $document = $item->registrationDocuments()->first();
        $this->post(route('rfp.registration.undo', [$rfp, $item, $document]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($item->record->fresh()->has_physical_plate);
        $this->assertTrue($item->fresh()->has_physical_plate);
    }

    public function test_original_cr_confirmation_is_optional_and_locks_when_the_request_is_saved(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $record = $item->record;
        $record->update(['financing_company' => 'BPI', 'outstanding_balance' => 1250.50]);
        $item->update(['unit_snapshot' => ['outstanding_balance' => 0]]);

        $otherRecord = $record->replicate()->fill(['cs_no' => 'OTHER-'.Str::uuid(), 'outstanding_balance' => 0]);
        $otherRecord->save();
        $otherItem = $rfp->items()->create(['lto_record_id' => $otherRecord->id, 'amount' => 1]);

        $update = route('rfp.registration.original-cr', [$rfp, $item]);
        $confirm = ['has_original_cr' => true, 'original_cr_confirmed' => true];
        $undo = ['has_original_cr' => false, 'original_cr_confirmed' => true];
        $vehicle = '//*[@id="vehicle-registration-'.$item->id.'"]';
        $otherVehicle = '//*[@id="vehicle-registration-'.$otherItem->id.'"]';
        $response = $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertDontSeeText('Confirm when the Original Certificate of Registration (CR) copy is secured and available.');
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('BPI', $xpath->evaluate('normalize-space('.$vehicle.'//dl/div[dt="Financing Company"]/dd)'));
        $this->assertSame('₱1,250.50', $xpath->evaluate('normalize-space('.$vehicle.'//dl/div[dt="Outstanding Balance"]/dd)'));
        $this->assertSame(1, $xpath->query($vehicle.'//div[@data-physical-plate-container]/following-sibling::div[@data-original-cr-panel]//button[@data-confirm-original-cr and not(@disabled)]')->length);
        $this->assertSame(1, $xpath->query($otherVehicle.'//form[@data-registration-saved="false"]//button[@data-confirm-original-cr and not(@disabled) and not(@hidden)]')->length);

        $this->patchJson($update, $confirm)->assertOk()->assertJsonPath('has_original_cr', true);
        $this->assertTrue($record->fresh()->has_original_cr);
        $this->assertFalse((bool) $otherItem->fresh()->has_original_cr);
        $this->patchJson(route('rfp.registration.original-cr', [$rfp, $otherItem]), $confirm)
            ->assertOk()->assertJsonPath('has_original_cr', true);
        $this->patchJson($update, $undo)->assertOk()->assertJsonPath('has_original_cr', false);

        $this->savePair($rfp, $item);
        $response = $this->get(route('rfp.show', $rfp))->assertOk();
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $originalCr = $vehicle.'//form[@data-registration-saved="true"]//button[@data-confirm-original-cr and @disabled and not(@hidden)]';
        $this->assertSame('Confirm', $xpath->evaluate('normalize-space('.$originalCr.')'));
        $this->patchJson($update, $confirm)->assertUnprocessable()->assertJsonValidationErrors('has_original_cr');

        $this->postJson(route('rfp.registration.reopen', [$rfp, $item]))->assertOk();
        $this->patchJson($update, $confirm)->assertOk()->assertJsonPath('has_original_cr', true);
        $this->postJson(route('rfp.registration.save', [$rfp, $item]))->assertOk();
        $this->assertTrue($item->fresh()->has_original_cr);
        $response = $this->get(route('rfp.show', $rfp))->assertOk();
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('Confirmed', $xpath->evaluate('normalize-space('.$originalCr.')'));
        $this->assertSame(1, $xpath->query($vehicle.'//button[@data-undo-original-cr and @hidden and @disabled]')->length);
        $this->assertSame(0, $xpath->query($vehicle.'//*[@data-original-cr-value]')->length);

        $this->patchJson($update, $undo)->assertUnprocessable()->assertJsonValidationErrors('has_original_cr');
        $item->refresh();
        $this->assertTrue($item->has_original_cr);
        $this->assertNull($item->registration_correction_requested_at);
        $this->assertCount(2, $item->registrationDocuments);
        $this->assertTrue($otherItem->fresh()->has_original_cr);
    }

    public function test_plate_undo_requires_reopening_the_saved_request_and_preserves_documents(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $record = $item->record;
        $record->update(['has_original_cr' => true]);
        $this->savePair($rfp, $item, hasPhysicalPlate: true);
        $documentIds = $item->registrationDocuments()->pluck('id')->all();

        $vehiclePage = route('lto.show', [$record, 'section' => 'vehicle']);
        $plateUndo = '//*[@id="vehicle-registration-'.$item->id.'"]//*[@data-physical-plate-container]//button[@data-undo-physical-plate';
        $document = new \DOMDocument;
        @$document->loadHTML($this->get($vehiclePage)->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query($plateUndo.' and @hidden and @disabled]')->length);

        $update = route('rfp.registration.physical-plate', [$rfp, $item]);
        $undo = ['has_physical_plate' => false, 'physical_plate_confirmed' => true];
        $this->patchJson($update, $undo)->assertUnprocessable()->assertJsonValidationErrors('has_physical_plate');
        $this->assertTrue($record->fresh()->has_physical_plate);

        $this->postJson(route('rfp.registration.reopen', [$rfp, $item]))->assertOk();
        @$document->loadHTML($this->get($vehiclePage)->assertOk()->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query($plateUndo.' and not(@hidden) and not(@disabled)]')->length);

        $this->patchJson($update, $undo)->assertOk()->assertJsonPath('has_physical_plate', false);
        $this->assertFalse($record->fresh()->has_physical_plate);
        $this->postJson(route('rfp.registration.save', [$rfp, $item]))->assertOk();
        $this->assertSame('Partially Registered', $rfp->fresh()->displayStatus());
        $this->assertSame($documentIds, $item->registrationDocuments()->pluck('id')->all());
    }

    public function test_signed_partial_transmittal_advances_rfp_vehicle_progress_without_completing_plate_requirement(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $this->savePair($rfp, $item);

        $this->post(route('customer-transmittals.store'), ['record_ids' => [$item->record->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $transmittal = $item->record->fresh()->customerTransmittal;

        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertViewHas('registrationProgressCount', 0)
            ->assertSeeText('0 / 1 vehicles progressed');

        $this->post(route('customer-transmittals.upload', $transmittal), [
            'document' => UploadedFile::fake()->createWithContent('signed-partial-transmittal.pdf', "%PDF-1.4\nSigned partial transmittal"),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($transmittal->fresh()->isTransmitted());
        $this->assertFalse($rfp->fresh()->registrationRequirementsComplete());
        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertViewHas('registrationProgressCount', 1)
            ->assertSeeText('1 / 1 vehicles progressed')
            ->assertSeeText('Signed transmittal uploaded');

        $this->post(route('customer-transmittals.undo', $transmittal))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('rfp.show', $rfp))
            ->assertOk()
            ->assertViewHas('registrationProgressCount', 0)
            ->assertSeeText('0 / 1 vehicles progressed');
    }

    public function test_original_cr_confirmation_completes_a_saved_registration_with_a_confirmed_plate(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $this->savePair($rfp, $item, hasPhysicalPlate: true);
        $record = $item->record->fresh();
        $this->assertTrue($record->isPartiallyRegistered());
        $this->assertSame('Processing', $rfp->fresh()->status);
        $this->assertSame('Partially Registered', $rfp->fresh()->displayStatus());
        $this->assertFalse(PaymentRequest::query()->withRegistrationRequirements()->whereKey($rfp->id)->exists());
        $this->assertFalse(LtoRecord::query()->withRegistrationRequirements()->whereKey($record->id)->exists());
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSeeText('PENDING TRANSMITTAL (LTO)')
            ->assertSeeText('Confirm the Original CR Copy for each vehicle to complete registration.');
        $this->get(route('lto.index', ['rfp_status' => 'Pending Transmittal']))->assertOk()->assertSeeText($rfp->rfp_number);

        $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('customer-transmittals.upload', $record->fresh()->customerTransmittal), [
            'document' => UploadedFile::fake()->createWithContent('signed-transmittal.pdf', "%PDF-1.4\nSigned transmittal"),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $workflow = app(LtoRequestWorkflow::class);
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->requestDisplayStatus($rfp->fresh(), $staff));
        $this->assertSame('Pending Transmittal (Dealer)', $workflow->vehicleDisplayStatus($record->fresh(), $staff));
        $this->assertTrue($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSeeText('Open vehicle record to confirm');

        $update = route('lto.original-cr.update', $record);
        $this->patchJson($update, ['has_original_cr' => true, 'original_cr_confirmed' => true])
            ->assertOk()->assertJsonPath('has_original_cr', true);
        $this->assertSame('Registered', $rfp->fresh()->status);
        $this->assertTrue($record->fresh()->registrationRequirementsComplete());
        $this->assertTrue(PaymentRequest::query()->withRegistrationRequirements()->whereKey($rfp->id)->exists());
        $this->assertTrue(LtoRecord::query()->withRegistrationRequirements()->whereKey($record->id)->exists());
        $this->assertFalse($workflow->completedTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());

        $record->fresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $this->assertTrue($workflow->completedTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());

        $this->patchJson($update, ['has_original_cr' => false, 'original_cr_confirmed' => true])
            ->assertOk()->assertJsonPath('has_original_cr', false);
        $this->assertSame('Partially Registered', $rfp->fresh()->displayStatus());
        $this->assertFalse($workflow->completedTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
    }

    public function test_original_cr_can_be_confirmed_for_a_request_vehicle_without_a_live_record(): void
    {
        [$staff, $rfp, $item] = $this->request();
        $this->actingAs($staff);
        $item->update(['lto_record_id' => null, 'unit_snapshot' => $item->record->getAttributes()]);

        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('data-confirm-original-cr', false);
        $this->patchJson(route('rfp.registration.original-cr', [$rfp, $item]), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk()->assertJsonPath('has_original_cr', true);
        $this->savePair($rfp, $item, hasPhysicalPlate: true);
        $this->assertTrue($rfp->fresh()->registrationRequirementsComplete());
        $this->assertTrue(PaymentRequest::query()->withRegistrationRequirements()->whereKey($rfp->id)->exists());
    }

    public function test_confirmed_plate_and_original_cr_complete_registration_even_with_an_outstanding_short_payment(): void
    {
        [$staff, $rfp, $item] = $this->request();
        PaymentRequest::create([
            'rfp_number' => 'SHORT-'.Str::uuid(), 'request_type' => 'LTO Fees - Short Payment',
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR', 'total_amount' => 1, 'status' => 'For Approval',
            'source_rfp_id' => $rfp->id, 'requested_by' => $staff->id,
        ]);

        $this->actingAs($staff);
        $item->record->update(['has_original_cr' => true]);
        $this->savePair($rfp, $item, hasPhysicalPlate: true);

        $this->assertTrue($rfp->fresh()->hasUnpaidShortPayments());
        $this->assertSame('Registered', $rfp->fresh()->status);
    }

    /** @return array{User, PaymentRequest, PaymentRequestItem} */
    private function request(): array
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'cs_no' => 'SAVE-'.Str::uuid(), 'brand' => 'HONDA', 'model' => 'CITY',
            'customer' => 'SAVE REQUEST CUSTOMER', 'branch' => 'NCR', 'region' => 'NCR',
            'engine_no' => 'ENGINE-1', 'chassis_no' => 'CHASSIS-1',
            'mv_file_no' => 'MV-1', 'plate_assignment' => 'ABC 123',
            'address' => '1 MAIN STREET', 'color' => 'RED',
            'status' => 'Under Registration', 'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'from_region' => 'NCR', 'brand' => 'HONDA', 'payment_mode' => 'Check',
            'check_pay_to' => 'LTO NCR', 'total_amount' => 1, 'status' => 'Approved',
            'requested_by' => $staff->id,
        ]);
        $item = $rfp->items()->create(['lto_record_id' => $record->id, 'amount' => 1]);

        return [$staff, $rfp, $item];
    }

    private function savePair(PaymentRequest $rfp, PaymentRequestItem $item, bool $hasPhysicalPlate = false): void
    {
        $this->post(route('rfp.registration.upload', [$rfp, $item]), [
            'official_receipt' => $this->pdf('SAVE REQUEST CUSTOMER OR.pdf'),
            'certificate_of_registration' => $this->pdf('SAVE REQUEST CUSTOMER CR.pdf'),
            'has_physical_plate' => $hasPhysicalPlate,
            'physical_plate_confirmed' => $hasPhysicalPlate,
            'mismatch_acknowledged' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function assertDashboardBadge(int $recordId, string $label, string $tone): void
    {
        $response = $this->get(route('dashboard'))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $badge = sprintf(
            '//*[@data-table-row-key="%d"]//*[contains(@class, "status-card-tone-badge tone-%s")]',
            $recordId,
            $tone,
        );

        $this->assertSame($label, $xpath->evaluate('normalize-space('.$badge.')'));
    }

    private function pdf(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'registration-save-request-');
        $pdf = new Dompdf;
        $title = str_contains($name, ' OR.') ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION';
        $pdf->loadHtml('<p>'.$title.'</p><p>ENGINE NO: ENGINE-1</p><p>CHASSIS NO: CHASSIS-1</p><p>OWNER\'S NAME: SAVE REQUEST CUSTOMER</p><p>MV FILE NO: MV-1</p><p>PLATE NO: ABC 123</p><p>ADDRESS: 1 MAIN STREET</p><p>COLOR: RED</p>');
        $pdf->render();
        file_put_contents($path, $pdf->output());
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }
}
