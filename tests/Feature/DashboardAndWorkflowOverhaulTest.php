<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\DealerReceivingStage;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DashboardAndWorkflowOverhaulTest extends TestCase
{
    use RefreshDatabase;

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function createReadyVehicle(User $staff, array $recordAttrs = [], bool $withDocs = true): array
    {
        $record = LtoRecord::create(array_merge([
            'cs_no' => 'OVH-'.uniqid(),
            'brand' => 'HONDA',
            'model' => 'CITY',
            'customer' => 'Test Customer',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'engine_no' => 'ENG123456',
            'chassis_no' => 'CHS123456',
            'plate_assignment' => 'ABC 1234',
            'mv_file_no' => '1301-0001234',
            'status' => $withDocs ? 'Registered' : 'Funds Requested',
            'yana_status' => $withDocs ? 'Registered' : 'Funds Requested',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => true,
            'original_cr_confirmed_at' => now(),
            'original_cr_confirmed_by' => $staff->id,
            'has_physical_plate' => true,
            'physical_plate_confirmed_at' => now(),
            'physical_plate_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ], $recordAttrs));

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-'.uniqid(),
            'brand' => $record->brand,
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'from_region' => $record->region,
            'request_series_code' => 'REG HON 11 '.random_int(1000, 9999).' 26',
            'status' => $withDocs ? 'Registered' : 'Funds Requested',
            'requested_by' => $staff->id,
            'closed_at' => $withDocs ? now() : null,
        ]);

        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id,
            'lto_record_id' => $record->id,
            'amount' => 3500,
            'registration_verified_at' => $withDocs ? now() : null,
            'registration_verified_by' => $withDocs ? $staff->id : null,
        ]);

        if ($withDocs) {
            $disk = (string) config('registration-documents.disk', 'registration_documents');
            foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
                $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
                Storage::disk($disk)->put($path, '%PDF-1.4 Test');
                VehicleRegistrationDocument::create([
                    'payment_request_item_id' => $item->id,
                    'document_type' => $type,
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $name,
                    'mime_type' => 'application/pdf',
                    'size' => 14,
                    'uploaded_by' => $staff->id,
                ]);
            }
        }

        return [$record, $rfp, $item];
    }

    public function test_dashboard_cards_match_sheet4_for_lto_dealer_and_cnc_and_hide_timeline_tab(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        // Create financing and cash records
        $this->createReadyVehicle($staff, ['cs_no' => 'CASH-READY-1', 'transmittal_type' => 'Cash', 'outstanding_balance' => 0]);
        $this->createReadyVehicle($staff, ['cs_no' => 'FIN-PENDING-1', 'transmittal_type' => 'Financing', 'outstanding_balance' => 250000, 'financing_company' => 'BDO'], withDocs: false);

        // LTO Staff & LTO Admin: 5 cards (LTO Admin also sees Registration Transfers or 4 if cannot view transfers)
        $staffDash = $this->actingAs($staff)->get(route('dashboard'))->assertOk();
        $staffDash->assertSee('Vehicle')
            ->assertSee('Vehicle Uploaded')
            ->assertSee('Completed Registration')
            ->assertSee('Request for Payment')
            ->assertSee('For RFP Registration')
            ->assertSee('For RFP Short Payment')
            ->assertSee('LTO Registration Status')
            ->assertSee('Documents not yet complete')
            ->assertSee('Documents complete')
            ->assertSee('Transmittal')
            ->assertSee('Registration Transfers')
            ->assertSee('Transfer out')
            ->assertSee('Transfer in')
            ->assertDontSee('Processing Timeline');

        $adminDash = $this->actingAs($ltoAdmin)->get(route('dashboard'))->assertOk();
        $adminDash->assertSee('Vehicle')
            ->assertSee('Request for Payment')
            ->assertSee('LTO Registration Status')
            ->assertSee('Transmittal')
            ->assertDontSee('Processing Timeline');

        // Dealer: 3 cards per Sheet 4
        $dealerDash = $this->actingAs($dealer)->get(route('dashboard'))->assertOk();
        $dealerDash->assertSee('LTO Registration Status')
            ->assertSee('Awaiting OR or CR upload')
            ->assertSee('OR and CR uploaded')
            ->assertSee(route('lto.index', ['scope' => 'units', 'unit_status' => 'registration_completed']))
            ->assertSee('Transmittal from LTO')
            ->assertSee('Awaiting the next signed transmittal from LTO')
            ->assertSee('LTO uploaded the signed transmittal for the current step')
            ->assertSee('aria-label="Open Customer Transmittals overview"', false)
            ->assertSee('title="Transmittals"', false)
            ->assertSee('Awaiting saved customer receipt for a signed transmittal')
            ->assertSee('All documents submitted to customer')
            ->assertDontSee('Request for Payment')
            ->assertDontSee('Processing Timeline');

        // CNC: 3 cards per Sheet 4 + lowkey "(Accounts With Outstanding AR)"
        $cncDash = $this->actingAs($cnc)->get(route('dashboard'))->assertOk();
        $cncDash->assertSee('For LTO Registration Processing')
            ->assertSee('(Accounts With Outstanding AR)')
            ->assertSee('Transmittal from LTO')
            ->assertSee('Awaiting the signed Original CR transmittal from LTO')
            ->assertSee('LTO transmitted Original CR to CNC and uploaded the signed scan')
            ->assertSee('aria-label="Open Bank Transmittals overview"', false)
            ->assertSee('title="Transmittals"', false)
            ->assertSee('Original CR not yet confirmed submitted to bank')
            ->assertSee('Confirmed that Original CR is submitted to bank')
            ->assertDontSee('Request for Payment')
            ->assertDontSee('Processing Timeline');
        $cncLtoCard = '//section[@aria-labelledby="dashboardTransmittalFromLtoTitle"]';
        $cncXpath = $this->xpath($cncDash->getContent());
        $pendingCncUrl = route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']);
        $completedCncUrl = route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']);
        $this->assertSame([$pendingCncUrl, $pendingCncUrl, $completedCncUrl], array_map(
            fn ($link) => $link->getAttribute('href'),
            iterator_to_array($cncXpath->query($cncLtoCard.'//a')),
        ));

        // Verify all new drilldown routes work without errors
        $this->actingAs($staff)->get(route('lto.index', ['unit_status' => 'registration_pending']))->assertOk();
        $this->actingAs($staff)->get(route('lto.index', ['unit_status' => 'registration_completed']))->assertOk();
        $this->actingAs($dealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))->assertOk();
        $this->actingAs($dealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))->assertOk();
        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']))->assertOk();
        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'lto_transmitted']))->assertOk();
    }

    public function test_registration_pending_count_matches_vehicles_with_outstanding_registration_requirements(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $financing = ['transmittal_type' => 'Financing', 'outstanding_balance' => 250000, 'financing_company' => 'BDO'];
        [$awaitingUpload, $uploadRequest, $uploadItem] = $this->createReadyVehicle($staff, [
            'cs_no' => 'PENDING-UPLOAD', 'has_physical_plate' => false, 'physical_plate_confirmed_at' => null, ...$financing,
        ], withDocs: false);
        $uploadRequest->update(['status' => PaymentRequest::STATUS_FOR_APPROVAL]);

        [$awaitingOriginalCr, $originalCrRequest] = $this->createReadyVehicle($staff, [
            'cs_no' => 'PENDING-ORIGINAL-CR', 'has_original_cr' => false, 'original_cr_confirmed_at' => null, ...$financing,
        ]);
        $originalCrRequest->update(['status' => 'Processing', 'closed_at' => null]);

        [$awaitingPlate, $plateRequest] = $this->createReadyVehicle($staff, [
            'cs_no' => 'PENDING-PLATE', 'has_physical_plate' => false, 'physical_plate_confirmed_at' => null, ...$financing,
        ]);
        $plateRequest->update(['status' => 'Processing', 'closed_at' => null]);

        $forRfp = $awaitingUpload->replicate();
        $forRfp->fill(['cs_no' => 'PENDING-FOR-RFP', 'status' => 'For Request', 'yana_status' => 'For Request'])->save();

        $imported = $awaitingUpload->replicate();
        $imported->fill(['cs_no' => 'PENDING-IMPORTED', 'status' => 'On Going', 'yana_status' => 'Closed', 'imported_closed_at' => now()])->save();

        [, $cancelled] = $this->createReadyVehicle($staff, ['cs_no' => 'PENDING-CANCELLED', ...$financing], withDocs: false);
        $cancelled->update(['status' => 'Cancelled']);

        [$completed, , $completedItem] = $this->createReadyVehicle($staff, ['cs_no' => 'PENDING-COMPLETED', ...$financing]);

        $commonIds = [$awaitingUpload->id, $awaitingOriginalCr->id, $imported->id];
        foreach ([$staff, $ltoAdmin, $dealer, $cnc] as $viewer) {
            $expectedIds = match (true) {
                $viewer->isCNC() => $commonIds,
                $viewer->isDealerPortalViewer() => [$awaitingUpload->id, $imported->id],
                default => [...$commonIds, $awaitingPlate->id],
            };

            $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
                ->assertViewHas('registrationPendingCount', count($expectedIds));
            $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'registration_pending']))->assertOk()
                ->assertViewHas('totalFilteredUnits', count($expectedIds))
                ->assertViewHas('rows', function ($rows) use ($expectedIds) {
                    $this->assertEqualsCanonicalizing($expectedIds, $rows->pluck('record.id')->all());

                    return true;
                });
        }

        foreach ($completedItem->registrationDocuments as $document) {
            $uploadItem->registrationDocuments()->save($document->replicate());
        }

        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', 1)
            ->assertViewHas('registrationCompletedCount', 4)
            ->assertViewHas('ltoTransmittalPendingCount', 4);
        $expectedCompletedIds = [$awaitingUpload->id, $awaitingOriginalCr->id, $awaitingPlate->id, $completed->id];
        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'registration_completed']))->assertOk()
            ->assertViewHas('totalFilteredUnits', count($expectedCompletedIds))
            ->assertViewHas('rows', function ($rows) use ($expectedCompletedIds) {
                $this->assertEqualsCanonicalizing($expectedCompletedIds, $rows->pluck('record.id')->all());

                return true;
            });
    }

    #[TestWith([0])]
    #[TestWith([26000])]
    public function test_lto_dashboard_counts_move_with_each_partial_transmittal_handoff(int $balance): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        [$record, $rfp] = $this->createReadyVehicle($staff, [
            'status' => 'Under Registration',
            'yana_status' => 'Under Registration',
            'transmittal_type' => $balance > 0 ? 'Financing' : 'Cash',
            'outstanding_balance' => $balance,
            'has_original_cr' => $balance === 0,
            'original_cr_confirmed_at' => $balance === 0 ? now() : null,
            'original_cr_confirmed_by' => $balance === 0 ? $staff->id : null,
            'has_physical_plate' => false,
            'physical_plate_confirmed_at' => null,
            'physical_plate_confirmed_by' => null,
        ]);
        $rfp->update(['status' => 'Processing', 'closed_at' => null]);

        $this->assertLtoVehicleStage($staff, $record, 'registration_pending');
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal', 'search' => $record->cs_no]))->assertOk()
            ->assertSee('value="for_transmittal" selected', false)
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$record->id]);

        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'step_destination' => 'dealer',
            'include_original_cr' => $balance === 0,
            'include_physical_plate' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $primary = $record->fresh()->customerTransmittal;
        $this->assertLtoVehicleStage($staff, $record, 'pending_transit');

        $this->uploadSignedTransmittal($staff, $primary);
        $this->assertLtoVehicleStage($staff, $record, 'pending_transit');
        $this->saveDealerTransmittalReceipt($dealer, $record, $primary);
        $this->assertFalse($record->fresh()->has_physical_plate);
        $this->assertLtoVehicleStage($staff, $record, 'registration_pending');

        $this->patchJson(route('lto.physical-plate.update', $record), [
            'has_physical_plate' => true,
            'physical_plate_confirmed' => true,
        ])->assertOk()->assertJsonPath('has_physical_plate', true);
        $this->assertLtoVehicleStage($staff, $record, $balance === 0 ? 'pending_transit' : 'registration_pending');

        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$record->id],
            'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $plate = $record->fresh()->physicalPlateTransmittal;
        $this->assertSame(2, $plate->stepNumber());
        $this->assertLtoVehicleStage($staff, $record, 'pending_transit');
        $this->uploadSignedTransmittal($staff, $plate);
        $this->saveDealerTransmittalReceipt($dealer, $record, $plate);

        if ($balance > 0) {
            $this->assertLtoVehicleStage($staff, $record, 'registration_pending');
            $this->patchJson(route('lto.original-cr.update', $record), [
                'has_original_cr' => true,
                'original_cr_confirmed' => true,
            ])->assertOk()->assertJsonPath('has_original_cr', true);
            $this->assertLtoVehicleStage($staff, $record, 'pending_transit');

            $this->post(route('customer-transmittals.store'), [
                'record_ids' => [$record->id],
                'type' => CustomerTransmittal::TYPE_ORIGINAL_CR,
            ])->assertRedirect()->assertSessionHasNoErrors();
            $originalCr = $record->fresh()->originalCrTransmittal;
            $this->assertSame(3, $originalCr->stepNumber());
            $this->assertTrue($originalCr->isCncDestination());
            $this->uploadSignedTransmittal($staff, $originalCr);
            $this->assertLtoVehicleStage($staff, $record, 'pending_transit');

            $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
            $this->actingAs($cnc)->patchJson(route('lto.bank-transmittal.update', $record), [
                'completed' => true,
                'confirmed' => true,
            ])->assertOk()->assertJsonPath('completed', true);
        }

        $this->assertLtoVehicleStage($staff, $record, 'transmitted');
    }

    private function assertLtoVehicleStage(User $staff, LtoRecord $record, string $stage): void
    {
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('registrationPendingCount', (int) ($stage === 'registration_pending'))
            ->assertViewHas('pendingTransitCount', (int) ($stage === 'pending_transit'))
            ->assertViewHas('transmittedCount', (int) ($stage === 'transmitted'));

        $registrationIds = $stage === 'registration_pending' ? [$record->id] : [];
        $this->get(route('lto.index', ['scope' => 'units', 'unit_status' => 'registration_pending']))->assertOk()
            ->assertViewHas('totalFilteredUnits', count($registrationIds))
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('record.id')->all() === $registrationIds);

        foreach (['pending_transit', 'transmitted'] as $status) {
            $transmittalIds = $stage === $status ? [$record->id] : [];
            $this->get(route('customer-transmittals.index', ['transmittal_status' => $status]))->assertOk()
                ->assertViewHas('units', fn ($units) => $units->total() === count($transmittalIds)
                    && $units->getCollection()->modelKeys() === $transmittalIds);
        }
    }

    private function uploadSignedTransmittal(User $staff, CustomerTransmittal $form): void
    {
        $this->actingAs($staff)->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->createWithContent('signed-transmittal.pdf', '%PDF-1.4 signed transmittal'),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function saveDealerTransmittalReceipt(User $dealer, LtoRecord $record, CustomerTransmittal $form): void
    {
        $stage = app(DealerReceivingStage::class)->stageForForm($record->fresh(), $form->fresh());
        $this->actingAs($dealer)->post(route('lto.receipt-documents.upload', $record), [
            'transmittal_stage' => $stage,
            'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => UploadedFile::fake()->createWithContent('signed-receipt.pdf', '%PDF-1.4 signed receipt'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch(route('lto.receipt-confirmation.update', $record), [
            'transmittal_stage' => $stage,
            ...CustomerTransmittal::formChecklist($form->formVehicles()[0], $form->type),
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_lto_table_eye_menu_removes_badges_checkboxes_progress_bar_and_hides_dealer_filters(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        [$record, $rfp] = $this->createReadyVehicle($staff, ['cs_no' => 'LTO-ROW-01']);

        // LTO Staff view of LTO table
        $staffResp = $this->actingAs($staff)->get(route('lto.index'))->assertOk();
        $staffXpath = $this->xpath($staffResp->getContent());

        // No checkboxes inside CR Original / Physical Plate document buttons
        $this->assertSame(0, $staffXpath->query('//td[@data-vehicle-documents]//input[@type="checkbox"]')->length);
        // Click-to-confirm still active on both badges
        $this->assertSame(1, $staffXpath->query('//tr[@id="lto-vehicle-row-'.$record->id.'"]//button[@data-original-cr-edit and @role="switch"]')->length);
        $this->assertSame(1, $staffXpath->query('//tr[@id="lto-vehicle-row-'.$record->id.'"]//button[@data-physical-plate-edit and @role="switch"]')->length);
        // No workflow status badge, no series chip, no OR/CR progress bar
        $this->assertSame(0, $staffXpath->query('//span[@data-vehicle-status-badge]')->length);
        $this->assertSame(0, $staffXpath->query('//*[contains(@class,"unified-linked-request-chip")]')->length);
        $this->assertSame(0, $staffXpath->query('//*[contains(@class,"registration-progress")]')->length);
        // Clickable row opens unified single-page record view directly (no eye icon or underlined CS link)
        $this->assertSame(0, $staffXpath->query('//tr[@id="lto-vehicle-row-'.$record->id.'"]//*[@data-view-dropdown]')->length);
        $this->assertSame(0, $staffXpath->query('//tr[@id="lto-vehicle-row-'.$record->id.'"]//a[contains(@class,"unified-strong-link")]')->length);
        $this->assertSame(0, $staffXpath->query('//tr[@id="lto-vehicle-row-'.$record->id.'"]//a[@aria-label="View vehicle '.$record->cs_no.'"]')->length);
        $rowHref = $staffXpath->evaluate('string(//tr[@id="lto-vehicle-row-'.$record->id.'"]/@data-row-href)');
        $this->assertStringContainsString('section=', $rowHref);
        $unifiedShow = $this->actingAs($staff)->get($rowHref)->assertOk();
        $unifiedShow->assertSee('id="section-vehicle"', false)
            ->assertSee('id="section-request"', false)
            ->assertSee($rfp->request_series_code);
        // LTO Staff keeps Brand, Branch, Region filters
        $this->assertSame(1, $staffXpath->query('//select[@name="brand"]')->length);
        $this->assertSame(1, $staffXpath->query('//select[@name="branch"]')->length);
        $this->assertSame(1, $staffXpath->query('//select[@name="area"]')->length);

        // Dealer view of LTO table: Brand, Branch, Region filters removed!
        $dealerResp = $this->actingAs($dealer)->get(route('lto.index'))->assertOk();
        $dealerXpath = $this->xpath($dealerResp->getContent());
        $this->assertSame(0, $dealerXpath->query('//select[@name="brand"]')->length);
        $this->assertSame(0, $dealerXpath->query('//select[@name="branch"]')->length);
        $this->assertSame(0, $dealerXpath->query('//select[@name="area"]')->length);
        // Release Month & Search still remain
        $this->assertSame(1, $dealerXpath->query('//input[@name="release_month"]')->length);
        $this->assertSame(1, $dealerXpath->query('//input[@name="search"]')->length);
    }

    public function test_confirmed_buttons_display_yes_instead_of_confirmed(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        [$record, $rfp] = $this->createReadyVehicle($staff, [
            'cs_no' => 'YES-BTN-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 300000,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'bank_transmittal_completed_at' => now(),
            'bank_transmittal_completed_by' => $cnc->id,
        ]);

        // LTO Show page: Physical Plate & Original CR buttons show "Yes"
        $ltoShow = $this->actingAs($staff)->get(route('lto.show', $record))->assertOk();
        $ltoXpath = $this->xpath($ltoShow->getContent());
        $this->assertSame('Yes', trim((string) $ltoXpath->evaluate('string(//button[@data-confirm-physical-plate])')));
        $this->assertSame('Yes', trim((string) $ltoXpath->evaluate('string(//button[@data-confirm-original-cr])')));
        $this->assertSame(0, $ltoXpath->query('//span[@data-vehicle-status-badge]')->length);

        // RFP Show page for CNC: Bank Transmittal button shows "Yes"
        $rfpShow = $this->actingAs($cnc)->get(route('rfp.show', $rfp))->assertOk();
        $rfpXpath = $this->xpath($rfpShow->getContent());
        $this->assertSame('Yes', trim((string) $rfpXpath->evaluate('string(//button[@data-confirm-bank-transmittal])')));
        $this->assertSame(0, $rfpXpath->query('//span[@data-request-status-badge]')->length);
    }

    public function test_transmitted_documents_red_green_conditions_transmittal_form_revision_and_cnc_signed_form_access(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        [$finRecord, $finRfp] = $this->createReadyVehicle($staff, [
            'cs_no' => 'TX-FIN-01',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 450000,
            'financing_company' => 'BPI',
        ]);

        // 1. LTO Transmittals index: Transmittal Type filter removed, #transmittalGroupDestination has All/Dealer/CNC (All default)
        $ltoTxIndex = $this->actingAs($staff)->get(route('customer-transmittals.index'))->assertOk();
        $ltoTxXpath = $this->xpath($ltoTxIndex->getContent());
        $this->assertSame(0, $ltoTxXpath->query('//select[@id="transmittalHeaderFilter"]')->length);
        $options = array_map(fn ($o) => trim($o->textContent), iterator_to_array($ltoTxXpath->query('//select[@id="transmittalGroupDestination"]/option')));
        $this->assertSame(['All', 'Dealer', 'CNC'], $options);
        $this->assertSame('true', $ltoTxXpath->query('//select[@id="transmittalGroupDestination"]')->item(0)?->getAttribute('data-auto-filter'));
        // Before any signed transmittal: all 4 badges are RED (data-document-available="false")
        $this->assertSame(4, $ltoTxXpath->query('//tr[@id="transmittal-unit-'.$finRecord->id.'"]//td[@data-vehicle-documents]//*[@data-document-available="false"]')->length);

        // CNC Bank Transmittal before signed scan: ONLY CR Original badge shown, and RED
        $cncBefore = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk();
        $cncBeforeXpath = $this->xpath($cncBefore->getContent());
        $cncBadges = iterator_to_array($cncBeforeXpath->query('//tr[@id="transmittal-unit-'.$finRecord->id.'"]//td[@data-vehicle-documents]//*[@data-document-available]'));
        $this->assertCount(1, $cncBadges);
        $this->assertSame('CR Original', trim($cncBadges[0]->textContent));
        $this->assertSame('false', $cncBadges[0]->getAttribute('data-document-available'));

        // Dealer Customer Transmittal before signed scan: OR, CR Copy, Physical Plate (NO CR Original since outstanding_balance > 0), all RED
        $dealerBefore = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk();
        $dealerBeforeXpath = $this->xpath($dealerBefore->getContent());
        $dealerBadges = iterator_to_array($dealerBeforeXpath->query('//tr[@id="transmittal-unit-'.$finRecord->id.'"]//td[@data-vehicle-documents]//*[@data-document-available]'));
        $this->assertSame(['OR', 'CR Copy', 'Physical Plate'], array_map(fn ($el) => trim($el->textContent), $dealerBadges));
        $this->assertSame(['false', 'false', 'false'], array_map(fn ($el) => $el->getAttribute('data-document-available'), $dealerBadges));

        // 2. Preview Transmittal Form revision: exact 8 columns, no Engine/Chassis/vehicle-extra
        $previewResp = $this->actingAs($staff)->get(route('customer-transmittals.create', [
            'record_ids' => [$finRecord->id],
            'type' => 'cash',
            'configure' => true,
        ]))->assertOk();
        $previewXpath = $this->xpath($previewResp->getContent());
        $headers = array_map(fn ($th) => trim($th->textContent), iterator_to_array($previewXpath->query('//table[contains(@class,"transmittal-vehicles")]/thead/tr/th')));
        $this->assertSame(['#', 'Customer Name', 'Vehicle / CS No.', 'Plate / MV File No.', 'OR', 'CR Copy', 'CR Original', 'Physical Plate'], $headers);
        $this->assertSame(0, $previewXpath->query('//tr[contains(@class,"vehicle-extra")]')->length);
        $this->assertSame(4, $previewXpath->query('//td[@data-preview-doc]')->length);

        // 3. Complete Step 1 (Dealer: OR + CR Copy + Physical Plate) and Step 2 (CNC: Original CR) with signed scans
        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $dealerForm = $txWorkflow->create($staff, [$finRecord->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => false,
            'physical_plate' => true,
        ]);
        $txWorkflow->upload($dealerForm, $staff, UploadedFile::fake()->createWithContent('dealer-signed.pdf', '%PDF-1.4 Dealer Signed'));

        // Dealer marks received so Step 2 (CNC Original CR) can be prepared
        $finRecord->refresh()->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);

        // After Dealer signed transmittal: Dealer sees OR, CR Copy, Physical Plate all GREEN!
        $dealerAfter = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk();
        $dealerAfterXpath = $this->xpath($dealerAfter->getContent());
        $dealerBadgesAfter = iterator_to_array($dealerAfterXpath->query('//tr[@id="transmittal-unit-'.$finRecord->id.'"]//td[@data-vehicle-documents]//*[@data-document-available]'));
        $this->assertSame(['true', 'true', 'true'], array_map(fn ($el) => $el->getAttribute('data-document-available'), $dealerBadgesAfter));

        // Step 2: Prepare & upload signed CNC Original CR transmittal
        $cncForm = $txWorkflow->create($staff, [$finRecord->id], CustomerTransmittal::TYPE_ORIGINAL_CR, 'CNC Rep', $staff->name);
        $txWorkflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 CNC Signed'));

        // After CNC signed transmittal: CNC sees CR Original badge GREEN + direct access to signed transmittal form everywhere!
        $cncAfter = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk();
        $cncAfterXpath = $this->xpath($cncAfter->getContent());
        $cncBadgeAfter = $cncAfterXpath->query('//tr[@id="transmittal-unit-'.$finRecord->id.'"]//td[@data-vehicle-documents]//*[@data-document-available]')->item(0);
        $this->assertSame('true', $cncBadgeAfter?->getAttribute('data-document-available'));
        $this->assertStringContainsString(route('customer-transmittals.preview', $cncForm), $cncAfter->getContent());

        // CNC can view signed transmittal form on RFP show, LTO show, Transmittal show, Related Records, inline preview, and download!
        $this->actingAs($cnc)->get(route('rfp.show', $finRfp))->assertOk()
            ->assertSee('data-cnc-signed-transmittal-panel', false)
            ->assertSee(route('customer-transmittals.preview', $cncForm))
            ->assertSee(route('customer-transmittals.show', $cncForm));

        $this->actingAs($cnc)->get(route('lto.show', $finRecord))->assertOk()
            ->assertSee('View Signed Transmittal Form')
            ->assertSee(route('customer-transmittals.preview', $cncForm))
            ->assertSee(route('customer-transmittals.show', $cncForm));

        $this->actingAs($cnc)->get(route('customer-transmittals.show', $cncForm))->assertOk()
            ->assertSee(route('customer-transmittals.preview', $cncForm));

        $this->actingAs($cnc)->get(route('customer-transmittals.preview', $cncForm))->assertOk();
        $this->actingAs($cnc)->get(route('customer-transmittals.preview', [$cncForm, 'download' => 1]))
            ->assertOk()
            ->assertDownload('cnc-signed.pdf');

        $vehicleUrl = route('lto.show', [$finRecord, 'section' => 'vehicle']).'#section-vehicle';
        foreach ([[$dealer, $dealerForm, $dealerAfterXpath], [$cnc, $cncForm, $cncAfterXpath]] as [$viewer, $form, $transmittalsXpath]) {
            $this->actingAs($viewer);
            $dashboard = $this->get(route('dashboard'))->assertOk();
            $this->assertSame($vehicleUrl, $this->xpath($dashboard->getContent())->evaluate(
                'string(//tr[@data-table-row-key="'.$finRecord->id.'"]/@data-row-href)',
            ));

            $records = $this->get(route('lto.index', ['scope' => 'units', 'transmittal_status' => 'lto_transmitted']))->assertOk();
            $this->assertSame($vehicleUrl, $this->xpath($records->getContent())->evaluate(
                'string(//tr[@id="lto-vehicle-row-'.$finRecord->id.'"]/@data-row-href)',
            ));

            $formVehicleUrl = route('lto.show', [$finRecord, 'section' => 'vehicle', 'transmittal_id' => $form->id, 'from' => 'transmittals']).'#section-vehicle';
            $this->assertSame($formVehicleUrl,
                $transmittalsXpath->evaluate('string(//tr[@id="transmittal-unit-'.$finRecord->id.'"]/@data-row-href)'));

            $this->getJson(route('lto.search', ['search' => $finRecord->cs_no]))->assertOk()
                ->assertJsonPath('vehicles.0.url', route('lto.show', $finRecord));
            $this->get(route('lto.show', $finRecord))->assertOk()
                ->assertViewHas('activeSection', 'vehicle')
                ->assertSee('data-active-section="vehicle"', false);
            $this->get(route('lto.show', [$finRecord, 'section' => 'request']))->assertOk()
                ->assertViewHas('activeSection', 'request');
            $this->get(route('lto.show', [$finRecord, 'section' => 'transmittal', 'transmittal_id' => $form->id]))->assertOk()
                ->assertViewHas('activeSection', 'transmittal');

            $this->get(route('customer-transmittals.show', $form))->assertOk()->assertSee($formVehicleUrl);
            $this->get($formVehicleUrl)->assertOk()->assertViewHas('activeSection', 'vehicle');
        }
    }

    public function test_area_transfer_filters_correlate_type_area_and_status(): void
    {
        $ncrSup = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);

        $makeTransfer = function (string $from, string $to, string $status) use ($ncrSup): AreaTransferRequest {
            $v = LtoRecord::create([
                'cs_no' => 'TR-'.uniqid(),
                'brand' => 'HONDA',
                'model' => 'CIVIC',
                'customer' => 'Transfer Cust',
                'branch' => $from,
                'region' => $from,
                'status' => 'Encoded',
                'yana_status' => 'For Request',
            ]);

            return AreaTransferRequest::create([
                'lto_record_id' => $v->id,
                'from_area' => $from,
                'to_area' => $to,
                'status' => $status,
                'requested_by' => $ncrSup->id,
            ]);
        };

        $inFromCebuAccepted = $makeTransfer('CEBU', 'NCR', AreaTransferRequest::STATUS_ACCEPTED);
        $inFromDavaoRejected = $makeTransfer('DAVAO', 'NCR', AreaTransferRequest::STATUS_REJECTED);
        $outToCebuCanceled = $makeTransfer('NCR', 'CEBU', AreaTransferRequest::STATUS_CANCELLED);
        $outToDavaoAccepted = $makeTransfer('NCR', 'DAVAO', AreaTransferRequest::STATUS_ACCEPTED);

        // Verify revised filter markup (Transfer Type, Transfer Area, Transfer Status)
        $index = $this->actingAs($ncrSup)->get(route('transfers.index'))->assertOk();
        $xpath = $this->xpath($index->getContent());
        $this->assertSame(['All Types', 'Transfer In', 'Transfer Out'], array_map(fn ($o) => trim($o->textContent), iterator_to_array($xpath->query('//select[@name="transfer_type"]/option'))));
        $this->assertSame(1, $xpath->query('//select[@name="transfer_area"]')->length);
        $this->assertSame(['All Statuses', 'Available for Transfer', 'Accepted', 'Rejected', 'Canceled'], array_map(fn ($o) => trim($o->textContent), iterator_to_array($xpath->query('//select[@name="status"]/option'))));
        $this->assertStringNotContainsString('Tranfer Area', $index->getContent());
        $this->assertSame(0, $xpath->query('//*[contains(@class,"registration-progress")]')->length);

        // Transfer In must hide the Canceled filter option
        $transferInIndex = $this->actingAs($ncrSup)->get(route('transfers.index', ['transfer_type' => 'in']))->assertOk();
        $transferInXpath = $this->xpath($transferInIndex->getContent());
        $this->assertSame(['All Statuses', 'Accepted', 'Rejected'], array_map(fn ($o) => trim($o->textContent), iterator_to_array($transferInXpath->query('//select[@name="status"]/option'))));

        // Correlated filtering: Transfer In + CEBU + Accepted
        $this->actingAs($ncrSup)->get(route('transfers.index', [
            'transfer_type' => 'in',
            'transfer_area' => 'CEBU',
            'status' => 'accepted',
        ]))->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$inFromCebuAccepted->id]);

        // Correlated filtering: Transfer In + DAVAO + Rejected
        $this->actingAs($ncrSup)->get(route('transfers.index', [
            'transfer_type' => 'in',
            'transfer_area' => 'DAVAO',
            'status' => 'rejected',
        ]))->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$inFromDavaoRejected->id]);

        // Correlated filtering: Transfer Out + CEBU + Canceled
        $this->actingAs($ncrSup)->get(route('transfers.index', [
            'transfer_type' => 'out',
            'transfer_area' => 'CEBU',
            'status' => 'canceled',
        ]))->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$outToCebuCanceled->id]);

        // Correlated filtering: Transfer Out + DAVAO + Accepted
        $this->actingAs($ncrSup)->get(route('transfers.index', [
            'transfer_type' => 'out',
            'transfer_area' => 'DAVAO',
            'status' => 'accepted',
        ]))->assertOk()
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$outToDavaoAccepted->id]);
    }
}
