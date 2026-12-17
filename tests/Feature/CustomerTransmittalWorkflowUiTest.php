<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerTransmittalWorkflowUiTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'customer_transmittal_ui_'.Str::lower(Str::random(12));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    public function test_sidebar_shows_customer_transmittals_tab_and_marks_it_active(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $inactive = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'inactive', 'region' => 'NCR']);

        $unassigned = User::factory()->create(['role' => 'Viewer', 'status' => 'active']);

        foreach ([$staff, $dealer, $cnc] as $viewer) {
            $response = $this->actingAs($viewer)->get(route('customer-transmittals.index'))->assertOk();
            $xpath = $this->xpath($response);
            $this->assertSame(1, $xpath->query('//aside//nav//a[@href="'.route('customer-transmittals.index').'" and @aria-current="page"]')->length);
            $this->assertSame(0, $xpath->query('//select[@name="transmittal_status"]')->length);
            if ($viewer === $cnc) {
                $response->assertSeeText('Bank Transmittal · All Transmittal');
                $this->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()
                    ->assertSeeText('Bank Transmittal Forms');
            }
        }

        $this->assertFalse($inactive->can('view-customer-transmittals'));
        $this->actingAs($inactive)->get(route('customer-transmittals.index'))->assertRedirect();
        $this->actingAs($unassigned)->get(route('customer-transmittals.index'))->assertForbidden();
    }

    public function test_index_renders_pending_transit_table_and_forms_table_and_supports_filters(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff);

        $cashPending = $this->readyRecord($staff, ['transmittal_type' => 'Cash', 'customer' => 'CASH PENDING UNIT', 'cs_no' => 'CS-CASH-001']);
        $finPending = $this->readyRecord($staff, ['transmittal_type' => 'Financing', 'customer' => 'FIN PENDING UNIT', 'cs_no' => 'CS-FIN-002']);
        $bundled = $this->readyRecord($staff, ['transmittal_type' => 'Cash', 'customer' => 'FORM MEMBER UNIT', 'cs_no' => 'CS-FORM-003']);
        $form = app(CustomerTransmittalWorkflow::class)->create($staff, [$bundled->id]);

        $forTab = $this->get(route('customer-transmittals.index'))->assertOk()
            ->assertViewHas('transmittalStatus', '')
            ->assertSee('CS-CASH-001')
            ->assertSee('CS-FIN-002')
            ->assertSee('CS-FORM-003')
            ->assertDontSee('Preview Transmittal')
            ->assertDontSee('transfers-switch-container');

        $forXpath = $this->xpath($forTab);
        $this->assertSame(0, $forXpath->query('//form[@id="transmittalPrepareForm"]')->length);
        $this->assertSame(0, $forXpath->query('//form[@data-transmittal-filter-form]//*[@name="transmittal_status"]')->length);
        $this->assertSame(1, $forXpath->query('//input[@data-transmittal-unit-box and @value="'.$cashPending->id.'"]')->length);
        $this->assertSame(1, $forXpath->query('//input[@data-transmittal-unit-box and @value="'.$finPending->id.'"]')->length);
        $this->assertSame(0, $forXpath->query('//input[@data-transmittal-unit-box and @value="'.$bundled->id.'"]')->length);
        $this->assertSame(1, $forXpath->query('//tr[@data-record-id="'.$bundled->id.'"]//a[@href="'.route('customer-transmittals.show', $form).'#signedTransmittal"]')->length);
        $this->assertSame(0, $forXpath->query('//a[@data-transmittal-prepare-action]')->length);
        $this->assertSame(1, $forXpath->query('//select[@data-transmittal-group-destination]')->length);
        $this->assertSame(['Dealer', 'CNC'], array_map(fn ($option) => trim($option->textContent), iterator_to_array($forXpath->query('//select[@data-transmittal-group-destination]/option'))));
        $this->assertSame(1, $forXpath->query('//a[@data-transmittal-group-prepare]')->length);
        $this->assertSame(1, $forXpath->query('//select[@name="brand"]')->length);
        $this->assertSame(1, $forXpath->query('//select[@name="branch"]')->length);

        $filteredCash = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal', 'type' => 'cash']))->assertOk();
        $filteredCash->assertSee('CS-CASH-001')->assertDontSee('CS-FIN-002');

        $formsTab = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'forms']))->assertOk();
        $formsTab->assertSee($form->reference())
            ->assertSee('CS-FORM-003')
            ->assertSee('Upload Signed Scan')
            ->assertSee(route('customer-transmittals.show', $form).'#signedTransmittal');

        $formsXpath = $this->xpath($formsTab);
        $this->assertSame(1, $formsXpath->query('//button[contains(concat(" ",normalize-space(@class)," ")," unified-group-toggle-btn ") and @data-toggle-transmittal-grouping]')->length);
        $this->assertSame(0, $formsXpath->query('//tr[contains(concat(" ",normalize-space(@class)," ")," unified-request-group-row ")]')->length);
        $this->assertSame(1, $formsXpath->query('//tr[@data-row-kind="unit" and @data-transmittal-id="'.$form->id.'"]')->length);

        $followUpPending = $this->readyRecord($staff, ['has_physical_plate' => false, 'cs_no' => 'CS-SIGNED-PENDING-004']);
        $completed = $this->readyRecord($staff, [
            'cs_no' => 'CS-SIGNED-COMPLETE-005',
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $workflow = app(CustomerTransmittalWorkflow::class);
        $signedForm = $workflow->create($staff, [$followUpPending->id, $completed->id]);
        $workflow->upload($signedForm, $staff, UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned transmittal"));

        $pendingIds = [$cashPending->id, $finPending->id, $bundled->id, $followUpPending->id];
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', count($pendingIds))->assertViewHas('transmittedCount', 1);
        foreach (['pending_transit', 'pending', 'incomplete'] as $status) {
            $this->get(route('customer-transmittals.index', ['transmittal_status' => $status]))->assertOk()
                ->assertViewHas('transmittalStatus', 'pending_transit')
                ->assertViewHas('units', fn ($units) => $units->getCollection()->pluck('id')->sort()->values()->all() === $pendingIds)
                ->assertSee($bundled->cs_no)->assertSee($followUpPending->cs_no)->assertDontSee($completed->cs_no)
                ->assertDontSee('Incomplete Transmittal');
        }
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$completed->id])
            ->assertSee($completed->cs_no)->assertDontSee($bundled->cs_no)->assertDontSee($followUpPending->cs_no);
        $this->get(route('customer-transmittals.index', ['search' => $signedForm->reference()]))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->pluck('id')->sort()->values()->all() === collect([$followUpPending->id, $completed->id])->sort()->values()->all());
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'search' => $signedForm->reference()]))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$followUpPending->id]);

        foreach (['transmittal_status', 'unit_status'] as $parameter) {
            $lto = $this->get(route('lto.index', [$parameter => 'pending_transit']))->assertOk()
                ->assertViewHas('rows', fn ($rows) => $rows->getCollection()->pluck('record.id')->sort()->values()->all() === $pendingIds);
            $xpath = $this->xpath($lto);
            $this->assertSame('pending_transit', $xpath->evaluate('string(//form[@data-processing-filters]/input[@type="hidden" and @name="transmittal_status"]/@value)'));
            $this->assertSame(0, $xpath->query('//form[@data-processing-filters]//*[@name="unit_status"]')->length);
        }

        $this->getJson(route('lto.search', ['search' => 'CS-', 'transmittal_status' => 'pending_transit']))
            ->assertOk()->assertJsonCount(4, 'vehicles')->assertJsonFragment(['title' => 'CS-FORM-003']);
    }

    public function test_preview_first_flow_allows_group_preview_then_submit_and_upload_on_show(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff);

        $first = $this->readyRecord($staff, ['customer' => 'FIRST CUSTOMER', 'cs_no' => 'CS-GRP-01']);
        $second = $this->readyRecord($staff, ['customer' => 'SECOND CUSTOMER', 'cs_no' => 'CS-GRP-02']);

        $previewPage = $this->get(route('customer-transmittals.create', [
            'record_ids' => [$first->id, $second->id],
        ]))->assertOk();

        $previewPage->assertSee('data-rfp-mode="preview"', false)
            ->assertSee('Transmittal to Dealer')
            ->assertSee('CS-GRP-01')
            ->assertSee('CS-GRP-02')
            ->assertSee('Edit details')
            ->assertSee('Submit Transmittal');
        $this->assertDatabaseEmpty('customer_transmittals');

        $submitResponse = $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$first->id, $second->id],
            'type' => 'cash',
            'prepared_by_name' => 'Maria Santos',
            'received_by' => 'Juan Dela Cruz',
        ])->assertSessionHasNoErrors();

        $form = CustomerTransmittal::sole();
        $submitResponse->assertRedirect(route('customer-transmittals.show', $form))
            ->assertHeader('X-GLS-Back-To-Table', route('customer-transmittals.index'));

        $showResponse = $this->get(route('customer-transmittals.show', $form))->assertOk()
            ->assertSee($form->reference())
            ->assertSee('Maria Santos')
            ->assertSee('Juan Dela Cruz')
            ->assertSee('View Transmittal Form')
            ->assertSee('Dealer Transmittal Signed Form')
            ->assertSee('0 / 2 vehicles complete')
            ->assertSee('Processing Lifecycle')
            ->assertSee('Vehicles in Group of Transmittal')
            ->assertSee('Export PDF')
            ->assertSee('Print Form')
            ->assertSee('modal-card rfp-document-modal-card', false)
            ->assertSee('rfp-registration-files', false)
            ->assertSee('Upload Signed Transmittal', false)
            ->assertDontSee('All Transmittals')
            ->assertDontSee('Prepare Another')
            ->assertDontSee('Print Transmittal Form')
            ->assertDontSee('Refresh Vehicle Details');

        $showXpath = $this->xpath($showResponse);
        $this->assertSame(1, $showXpath->query('//button[@data-transmittal-document-open and normalize-space(.)="View Transmittal Form"]')->length);
        $this->assertSame(1, $showXpath->query('//div[@id="transmittal-document-modal"]//div[contains(@class,"modal-card") and contains(@class,"rfp-document-modal-card")]//article[contains(@class,"transmittal-paper")]')->length);
        $this->assertSame(1, $showXpath->query('//div[@id="transmittal-document-modal"]//a[@href="'.route('customer-transmittals.export', $form).'" and normalize-space(.)="Export PDF"]')->length);
        $this->assertSame(1, $showXpath->query('//div[@id="transmittal-document-modal"]//a[@href="'.route('customer-transmittals.print', $form).'" and normalize-space(.)="Print Form"]')->length);
        $this->assertSame(1, $showXpath->query('//section[@data-transmittal-included-vehicles]//table')->length);
        $this->assertSame(1, $showXpath->query('//div[contains(@class,"rfp-registration-files")]//form[@id="signedTransmittalForm"]')->length);

        $pdfResponse = $this->get(route('customer-transmittals.export', $form))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());

        $this->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned transmittal"),
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('customer-transmittals.show', $form))
            ->assertHeader('X-GLS-Back-To-Table', route('customer-transmittals.index'));

        $this->get(route('customer-transmittals.show', $form))->assertOk()
            ->assertSee('0 / 2 vehicles complete')
            ->assertSee('rfp-registration-download rfp-doc-preview-trigger', false)
            ->assertSee('data-doc-title="Signed Transmittal Form Scan"', false)
            ->assertSee('id="rfp-document-viewer-modal"', false)
            ->assertSee(route('customer-transmittals.preview', $form));

        $this->assertTrue($form->fresh()->isTransmitted());
        $this->assertSame('Pending Transmittal (Dealer)', $first->fresh()->customerTransmittalStatus($staff));
        $this->assertSame('Pending Transmittal (Dealer)', $second->fresh()->customerTransmittalStatus($staff));

        foreach ([$first, $second] as $rec) {
            $rec->update([
                'dealer_received_or_at' => now(),
                'dealer_received_cr_at' => now(),
                'dealer_received_plate_at' => now(),
                'dealer_receipt_saved_at' => now(),
                'dealer_receipt_completed_at' => now(),
            ]);
        }

        $this->get(route('customer-transmittals.show', $form))->assertOk()
            ->assertSee('2 / 2 vehicles complete');
        $this->assertSame('Transmitted', $first->fresh()->customerTransmittalStatus());
        $this->assertSame('Transmitted', $second->fresh()->customerTransmittalStatus());
    }

    public function test_status_results_match_the_dashboard_for_dealer_and_cnc_viewers(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $pending = $this->readyRecord($staff, ['has_original_cr' => true]);
        $completed = $this->readyRecord($staff, [
            'has_original_cr' => true,
            'bank_transmittal_completed_at' => now(),
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $this->readyRecord($staff, ['branch' => 'HONDA CEBU', 'region' => 'CEBU', 'has_original_cr' => true]);
        $this->readyRecord($staff, ['short_payment_amount' => 500, 'short_payment_status' => 'For Approval']);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $form = $workflow->create($staff, [$completed->id]);
        $workflow->upload($form, $staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 Signed transmittal'));

        foreach ([$dealer, $cnc] as $user) {
            $pendingIds = [$pending->id];
            $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertViewHas('pendingTransitCount', count($pendingIds))->assertViewHas('transmittedCount', 1);
            $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))->assertOk()
                ->assertViewHas('units', fn ($units) => $units->total() === count($pendingIds)
                    && $units->getCollection()->pluck('id')->sort()->values()->all() === $pendingIds)
                ->assertDontSee('data-transmittal-unit-box', false);
            $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()
                ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$completed->id]);
        }
    }

    public function test_create_rejects_empty_or_mixed_selection_and_blocks_non_managers(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cash = $this->readyRecord($staff, ['transmittal_type' => 'Cash']);
        $financing = $this->readyRecord($staff, ['transmittal_type' => 'Financing']);

        $this->actingAs($dealer)
            ->get(route('customer-transmittals.create', ['record_ids' => [$cash->id]]))
            ->assertForbidden();

        $this->actingAs($dealer)
            ->get(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
            ->assertOk()
            ->assertViewHas('transmittalStatus', 'pending_transit')
            ->assertDontSee('data-transmittal-unit-box', false);

        $this->actingAs($staff)
            ->get(route('customer-transmittals.create'))
            ->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
            ->assertSessionHas('error');

        $this->actingAs($staff)
            ->get(route('customer-transmittals.create', ['record_ids' => [$cash->id, $financing->id]]))
            ->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
            ->assertSessionHas('error');
    }

    public function test_pending_transmittal_classifies_every_contextual_pending_reason_and_syncs_with_dashboard(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $this->actingAs($staff);

        $workflow = app(CustomerTransmittalWorkflow::class);
        $scan = fn () => UploadedFile::fake()->createWithContent('signed.pdf', "%PDF-1.4\nSigned transmittal");

        // 1. Unprepared initial transmittal (selectable)
        $unprepared = $this->readyRecord($staff, ['cs_no' => 'CTX-UNPREP-01']);

        // 2. Initial form created, awaiting signed scan
        $unsignedInitial = $this->readyRecord($staff, ['cs_no' => 'CTX-UNSIGN-02']);
        $workflow->create($staff, [$unsignedInitial->id]);

        // 3. Signed partial OR/CR form, physical plate not yet confirmed
        $awaitingPlateConfirm = $this->readyRecord($staff, ['cs_no' => 'CTX-NOPLATE-03', 'has_physical_plate' => false]);
        $partialNoPlateForm = $workflow->create($staff, [$awaitingPlateConfirm->id]);
        $workflow->upload($partialNoPlateForm, $staff, $scan());

        // 4. Signed partial OR/CR form, physical plate confirmed, dealer has not saved Step 1 receipt
        $awaitingDealerReceipt = $this->readyRecord($staff, ['cs_no' => 'CTX-DEALERREC-04', 'has_physical_plate' => false]);
        $partialReceiptForm = $workflow->create($staff, [$awaitingDealerReceipt->id]);
        $workflow->upload($partialReceiptForm, $staff, $scan());
        $awaitingDealerReceipt->update(['has_physical_plate' => true]);

        // 5. Signed partial OR/CR form, physical plate confirmed + dealer receipt saved (selectable for Step 2)
        $plateReady = $this->readyRecord($staff, ['cs_no' => 'CTX-PLATEREADY-05', 'has_physical_plate' => false]);
        $partialReadyForm = $workflow->create($staff, [$plateReady->id]);
        $workflow->upload($partialReadyForm, $staff, $scan());
        $plateReady->update(['has_physical_plate' => true, 'dealer_receipt_saved_at' => now()]);

        // 6. Step 2 Physical Plate form prepared, awaiting signed scan
        $unsignedPlate = $this->readyRecord($staff, ['cs_no' => 'CTX-PLATEUNSIGN-06', 'has_physical_plate' => false]);
        $partialForPlateForm = $workflow->create($staff, [$unsignedPlate->id]);
        $workflow->upload($partialForPlateForm, $staff, $scan());
        $unsignedPlate->update(['has_physical_plate' => true, 'dealer_receipt_saved_at' => now()]);
        $workflow->create($staff, [$unsignedPlate->id]);

        // 7. Non-imported vehicle with signed OR/CR + Plate transmittal, awaiting Original CR confirmation
        $awaitingOriginalCr = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY RS',
            'customer' => 'ORIGINAL CR PENDING', 'cs_no' => 'CTX-ORIGCR-07', 'engine_no' => 'ENG-CR-7',
            'chassis_no' => 'CHS-CR-7', 'color' => 'WHITE', 'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => true, 'has_original_cr' => false, 'transmittal_type' => 'Cash', 'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CTX-07', 'request_series_code' => 'Hon NCR 11 707 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'total_amount' => 1000, 'status' => 'Registered',
            'requested_by' => $staff->id, 'requested_date' => now()->toDateString(),
        ]);
        $rfpItem = $rfp->items()->create(['lto_record_id' => $awaitingOriginalCr->id, 'amount' => 1000, 'has_physical_plate' => true]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $docType) {
            $path = 'rfp/'.$rfp->id.'/'.$docType.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$docType);
            $rfpItem->registrationDocuments()->create([
                'document_type' => $docType, 'disk' => $this->disk, 'path' => $path,
                'original_name' => $docType.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
            ]);
        }
        $origCrForm = $workflow->create($staff, [$awaitingOriginalCr->id]);
        $workflow->upload($origCrForm, $staff, $scan());

        // 8. Signed Dealer transmittal awaiting Dealer customer receiving
        $awaitingDealerCompletion = $this->readyRecord($staff, ['cs_no' => 'CTX-DEALERCOMPLETE-08']);
        $dealerPendingForm = $workflow->create($staff, [$awaitingDealerCompletion->id]);
        $workflow->upload($dealerPendingForm, $staff, $scan());

        // 9. Completed Transmittal (signed + Dealer customer receiving complete)
        $completed = $this->readyRecord($staff, [
            'cs_no' => 'CTX-DONE-09',
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $completedForm = $workflow->create($staff, [$completed->id]);
        $workflow->upload($completedForm, $staff, $scan());

        $expectedPendingIds = [
            $unprepared->id, $unsignedInitial->id, $awaitingPlateConfirm->id,
            $awaitingDealerReceipt->id, $plateReady->id, $unsignedPlate->id,
            $awaitingOriginalCr->id, $awaitingDealerCompletion->id,
        ];
        sort($expectedPendingIds);

        // Staff Dashboard and Customer Transmittals stay 100% synced
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', count($expectedPendingIds))
            ->assertViewHas('transmittedCount', 1);

        $pendingResponse = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->pluck('id')->sort()->values()->all() === $expectedPendingIds);

        $xpath = $this->xpath($pendingResponse);
        $this->assertSame('pending_transit', $xpath->evaluate('string(//form[@data-transmittal-filter-form]/input[@type="hidden" and @name="transmittal_status"]/@value)'));

        $expectedStaffNotes = [
            $unprepared->id => ['Completed Registration', 'Awaiting initial transmittal'],
            $unsignedInitial->id => ['Pending Transmittal (LTO)', 'Awaiting signed scan'],
            $awaitingPlateConfirm->id => ['Pending Transmittal (Dealer)', 'Awaiting Physical Plate confirmation'],
            $awaitingDealerReceipt->id => ['Pending Transmittal (Dealer)', 'Awaiting Dealer Step 1 receipt'],
            $plateReady->id => ['Pending Transmittal (LTO)', 'Transmittal to Dealer'],
            $unsignedPlate->id => ['Pending Transmittal (LTO)', 'Physical Plate · Awaiting signed scan'],
            $awaitingOriginalCr->id => ['Pending Transmittal (Dealer)', 'Awaiting Original CR confirmation'],
            $awaitingDealerCompletion->id => ['Pending Transmittal (Dealer)', 'Awaiting Dealer customer receiving'],
        ];
        foreach ($expectedStaffNotes as $recordId => [$expectedBadge, $note]) {
            $rowStatusText = trim($xpath->evaluate('string(//tr[@data-record-id="'.$recordId.'"]/td[@data-vehicle-field="yana_status"])'));
            $this->assertStringContainsString($expectedBadge, $rowStatusText, "Missing badge for record {$recordId}");
            $this->assertStringContainsString($note, $rowStatusText, "Unexpected contextual note for record {$recordId}");
        }

        // Only unprepared initial and Step 2 plate-ready vehicles have selection checkboxes
        $selectableIds = array_map(
            fn ($input) => (int) $input->getAttribute('value'),
            iterator_to_array($xpath->query('//input[@data-transmittal-unit-box]'))
        );
        sort($selectableIds);
        $this->assertSame(collect([$unprepared->id, $plateReady->id])->sort()->values()->all(), $selectableIds);

        // Completed Transmittal view contains only $completed with transmitted date
        $completedResponse = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))
            ->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$completed->id]);
        $completedXpath = $this->xpath($completedResponse);
        $completedStatusText = trim($completedXpath->evaluate('string(//tr[@data-record-id="'.$completed->id.'"]/td[@data-vehicle-field="yana_status"])'));
        $this->assertStringContainsString('Completed Transmittal', $completedStatusText);
        $this->assertStringContainsString($completedForm->fresh()->transmitted_at->timezone('Asia/Manila')->format('M d, Y'), $completedStatusText);

        // Dealer Dashboard and Customer Transmittals also stay 100% synced and show non-manager contextual notes
        $this->actingAs($dealer)->get(route('dashboard'))->assertOk()
            ->assertViewHas('pendingTransitCount', count($expectedPendingIds))
            ->assertViewHas('transmittedCount', 1);
        $dealerPending = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))
            ->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->pluck('id')->sort()->values()->all() === $expectedPendingIds);
        $dealerXpath = $this->xpath($dealerPending);
        $this->assertStringContainsString(
            'Awaiting Physical Plate transmittal',
            trim($dealerXpath->evaluate('string(//tr[@data-record-id="'.$plateReady->id.'"]/td[@data-vehicle-field="yana_status"])'))
        );
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))
            ->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$completed->id]);
    }

    public function test_index_renders_documents_column_with_lto_functions_and_removes_original_cr_badge(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record = $this->readyRecord($staff, [
            'cs_no' => 'CT-DOC-COL-01',
            'has_original_cr' => true,
            'has_physical_plate' => false,
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
        ]);

        // LTO Staff sees Transmitted Documents column beside CS No., interactive toggles, preview links, checkbox flags, and no Original CR badge
        $staffResp = $this->actingAs($staff)->get(route('customer-transmittals.index'))->assertOk()
            ->assertDontSee('data-original-cr-badge', false);
        $staffXpath = $this->xpath($staffResp);
        $this->assertSame(1, $staffXpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and @data-export-ignore and normalize-space(.)="Transmitted Documents"]')->length);
        $this->assertSame(1, $staffXpath->query('//*[@data-document-viewer="lto"]')->length);

        $checkbox = $staffXpath->query('//input[@data-transmittal-unit-box and @value="'.$record->id.'"]')->item(0);
        $this->assertNotNull($checkbox);
        $this->assertSame('true', $checkbox->getAttribute('data-has-original-cr'));
        $this->assertSame('false', $checkbox->getAttribute('data-has-physical-plate'));

        $docs = '//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-field="cs_no"]/following-sibling::td[1][@data-vehicle-documents and @data-export-ignore]';
        $this->assertSame('OR CR Copy CR Original Physical Plate', $staffXpath->evaluate('normalize-space('.$docs.')'));
        $this->assertSame(2, $staffXpath->query($docs.'//a[contains(@class,"lto-doc-preview-trigger") and @data-document-available="true"]')->length);
        $this->assertSame(1, $staffXpath->query($docs.'//button[@data-original-cr-edit and @data-document-available="true"]//input[@data-original-cr and @checked]')->length);
        $this->assertSame(1, $staffXpath->query($docs.'//button[@data-physical-plate-edit and @data-document-available="false"]//input[@data-physical-plate and not(@checked)]')->length);

        // Forms view also renders Transmitted Documents column beside CS No. without Original CR badge for LTO Staff
        $workflow = app(CustomerTransmittalWorkflow::class);
        $dealerForm = $workflow->create($staff, [$record->id], 'cash');
        $formsResp = $this->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()
            ->assertDontSee('data-original-cr-badge', false);
        $formsXpath = $this->xpath($formsResp);
        $this->assertSame(1, $formsXpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and normalize-space(.)="Transmitted Documents"]')->length);
        $this->assertSame(1, $formsXpath->query('//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-field="cs_no"]/following-sibling::td[1][@data-vehicle-documents]//button[@data-original-cr-edit and @data-document-available="true"]')->length);

        // Dealer sees "Transmitted Documents" column header and nothing listed until a signed transmittal is uploaded; CNC does not see Cash/Dealer transmittals
        $dealerBeforeResp = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk()
            ->assertDontSee('data-original-cr-badge', false);
        $dealerBeforeXpath = $this->xpath($dealerBeforeResp);
        $this->assertSame(1, $dealerBeforeXpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and normalize-space(.)="Transmitted Documents"]')->length);
        $viewerDocs = '//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame(1, $dealerBeforeXpath->query($viewerDocs.'//*[@data-no-transmitted-documents]')->length);
        $this->assertSame(0, $dealerBeforeXpath->query($viewerDocs.'//*[contains(@class,"unified-document-link")]')->length);

        $cncCashBefore = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk()
            ->assertDontSee('CT-DOC-COL-01')
            ->assertDontSee('data-original-cr-badge', false);
        $this->assertSame(1, $this->xpath($cncCashBefore)->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and normalize-space(.)="Transmitted Documents"]')->length);

        // After LTO uploads the signed partial Dealer transmittal (without Physical Plate), Dealer sees ONLY transmitted docs (OR, CR Copy, CR Original) — NOT Physical Plate
        $workflow->upload($dealerForm, $staff, UploadedFile::fake()->createWithContent('dealer-step1.pdf', '%PDF-1.4 dealer step1'));
        $dealerAfterStep1 = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk();
        $dealerStep1Xpath = $this->xpath($dealerAfterStep1);
        $dealerDocs = '//tr[@data-record-id="'.$record->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame('OR CR Copy CR Original', $dealerStep1Xpath->evaluate('normalize-space('.$dealerDocs.')'));
        $this->assertSame(2, $dealerStep1Xpath->query($dealerDocs.'//a[contains(@class,"lto-doc-preview-trigger") and @data-document-available="true"]')->length);
        $this->assertSame(1, $dealerStep1Xpath->query($dealerDocs.'//button[@data-document-notice and @data-document-available="true" and not(@data-original-cr-edit)]//input[@data-original-cr and @checked]')->length);
        $this->assertSame(0, $dealerStep1Xpath->query($dealerDocs.'//input[@data-physical-plate]')->length);

        // Dealer Forms view also uses "Transmitted Documents" header and shows only transmitted documents
        $dealerForms = $this->actingAs($dealer)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk();
        $dealerFormsXpath = $this->xpath($dealerForms);
        $this->assertSame(1, $dealerFormsXpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and normalize-space(.)="Transmitted Documents"]')->length);
        $this->assertSame('OR CR Copy CR Original', $dealerFormsXpath->evaluate('normalize-space('.$dealerDocs.')'));

        // CNC does not see a Cash/Dealer-transmitted vehicle at all and NO confirm button
        $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk()
            ->assertDontSee('CT-DOC-COL-01')
            ->assertDontSee('data-confirm-bank-transmittal', false);

        // After Step 2 Physical Plate transmittal is signed for Dealer, Physical Plate also appears in Dealer's Transmitted Documents (still Pending Transmittal until dealer completes receiving, then Completed Transmittal)
        $record->update(['has_physical_plate' => true, 'dealer_receipt_saved_at' => now()]);
        $plateForm = $workflow->create($staff, [$record->id]);
        $workflow->upload($plateForm, $staff, UploadedFile::fake()->createWithContent('dealer-step2.pdf', '%PDF-1.4 dealer step2'));
        $dealerPendingStep2 = $this->actingAs($dealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']))->assertOk();
        $this->assertSame('OR CR Copy CR Original Physical Plate', $this->xpath($dealerPendingStep2)->evaluate('normalize-space('.$dealerDocs.')'));

        $record->update([
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
            'dealer_receipt_completed_at' => now(),
        ]);
        $dealerCompleted = $this->actingAs($dealer)->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk();
        $this->assertSame('OR CR Copy CR Original Physical Plate', $this->xpath($dealerCompleted)->evaluate('normalize-space('.$dealerDocs.')'));

        // For CNC with a signed Financing transmittal, ONLY "CR Original" appears in Transmitted Documents and Confirm icon appears beside View icon
        $cncRecord = $this->readyRecord($staff, [
            'cs_no' => 'CT-DOC-CNC-02',
            'has_original_cr' => true,
            'has_physical_plate' => true,
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 250000,
            'financing_company' => 'BDO',
        ]);
        $cncForm = $workflow->create($staff, [$cncRecord->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 cnc signed'));

        $cncResp = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk();
        $cncXpath = $this->xpath($cncResp);
        $cncDocs = '//tr[@data-record-id="'.$cncRecord->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame('CR Original', $cncXpath->evaluate('normalize-space('.$cncDocs.')'));
        $this->assertSame(1, $cncXpath->query('//tr[@data-record-id="'.$cncRecord->id.'"]//div[contains(@class,"unified-row-actions")]/a[contains(@class,"unified-icon-action")]/following-sibling::span[@data-bank-transmittal-control]/button[contains(@class,"unified-icon-action") and @data-confirm-bank-transmittal and not(@hidden)]')->length);

        // CNC Forms view also uses "Transmitted Documents" header and shows ONLY "CR Original"
        $cncFormsResp = $this->actingAs($cnc)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk();
        $cncFormsXpath = $this->xpath($cncFormsResp);
        $this->assertSame(1, $cncFormsXpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and normalize-space(.)="Transmitted Documents"]')->length);
        $this->assertSame('CR Original', $cncFormsXpath->evaluate('normalize-space('.$cncDocs.')'));

        // LTO Staff viewing Forms also sees ONLY "CR Original" in the "Documents" column for a CNC (financing) transmittal
        $staffCncForms = $this->actingAs($staff)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk();
        $staffCncFormsXpath = $this->xpath($staffCncForms);
        $this->assertSame('CR Original', $staffCncFormsXpath->evaluate('normalize-space('.$cncDocs.')'));
        $this->assertSame(0, $staffCncFormsXpath->query($cncDocs.'//input[@data-physical-plate]')->length);
    }

    public function test_lto_and_transmittal_tables_classify_dealer_and_cnc_transmittals_with_dlt_and_cnt_coding(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $workflow = app(CustomerTransmittalWorkflow::class);

        $dealerRecord = $this->readyRecord($staff, [
            'cs_no' => 'CLS-DEALER-01',
            'customer' => 'DEALER CLASSIFICATION UNIT',
            'has_original_cr' => true,
            'has_physical_plate' => true,
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
        ]);
        $cncRecord = $this->readyRecord($staff, [
            'cs_no' => 'CLS-CNC-02',
            'customer' => 'CNC CLASSIFICATION UNIT',
            'has_original_cr' => true,
            'has_physical_plate' => true,
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 150000,
            'financing_company' => 'BPI',
        ]);
        $cncPartial = $this->readyRecord($staff, [
            'cs_no' => 'CLS-CNC-PLATE-03',
            'customer' => 'CNC PLATE CLASSIFICATION UNIT',
            'has_original_cr' => true,
            'has_physical_plate' => false,
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 150000,
            'financing_company' => 'BDO',
        ]);

        $dealerForm = $workflow->create($staff, [$dealerRecord->id], CustomerTransmittal::TYPE_CASH);
        $cncForm = $workflow->create($staff, [$cncRecord->id], CustomerTransmittal::TYPE_FINANCING);
        $cncStep1 = $workflow->create($staff, [$cncPartial->id], CustomerTransmittal::TYPE_FINANCING);
        $workflow->upload($cncStep1, $staff, UploadedFile::fake()->createWithContent('cnc-step1.pdf', '%PDF-1.4 cnc step1'));
        $cncPartial->update(['has_physical_plate' => true, 'bank_transmittal_completed_at' => now()]);
        $cncPlateForm = $workflow->create($staff, [$cncPartial->id], CustomerTransmittal::TYPE_PHYSICAL_PLATE);

        $this->assertSame('DLT-'.str_pad((string) $dealerForm->id, 6, '0', STR_PAD_LEFT), $dealerForm->reference());
        $this->assertSame('CNT-'.str_pad((string) $cncForm->id, 6, '0', STR_PAD_LEFT), $cncForm->reference());
        $this->assertSame('CNT-'.str_pad((string) $cncPlateForm->id, 6, '0', STR_PAD_LEFT), $cncPlateForm->reference());

        $this->actingAs($staff);

        // 1. LTO table does not render transmittal chips (transmittal badges belong only in Customer Transmittals)
        $ltoXpath = $this->xpath($this->get(route('lto.index'))->assertOk());
        $this->assertSame(0, $ltoXpath->query('//*[@data-transmittal-classification]')->length);
        $this->assertSame(0, $ltoXpath->query('//a[@data-view-transmittal]')->length);

        // 2. Customer Transmittals table (both units and forms views) renders distinct Dealer (DLT), CNC (CNT), and CNC PLATE chips & pills
        foreach ([route('customer-transmittals.index'), route('customer-transmittals.index', ['view' => 'forms'])] as $url) {
            $ctXpath = $this->xpath($this->get($url)->assertOk());

            $dealerCtChip = '//tr[@data-record-id="'.$dealerRecord->id.'"]//div[contains(concat(" ",normalize-space(@class)," ")," unified-linked-requests-wrapper ")]//div[@data-transmittal-classification="dealer" and contains(@class,"unified-chip--dealer-transmittal")]/a[@href="'.route('customer-transmittals.show', $dealerForm).'"]';
            $this->assertSame(1, $ctXpath->query($dealerCtChip)->length, $url);
            $this->assertSame('DEALER', trim($ctXpath->evaluate('string('.$dealerCtChip.'//span[contains(@class,"unified-chip-type-pill")])')), $url);
            $this->assertSame($dealerForm->reference(), trim($ctXpath->evaluate('string('.$dealerCtChip.'//span[contains(@class,"unified-chip-code")])')), $url);

            $cncCtChip = '//tr[@data-record-id="'.$cncRecord->id.'"]//div[contains(concat(" ",normalize-space(@class)," ")," unified-linked-requests-wrapper ")]//div[@data-transmittal-classification="cnc" and contains(@class,"unified-chip--cnc-transmittal")]/a[@href="'.route('customer-transmittals.show', $cncForm).'"]';
            $this->assertSame(1, $ctXpath->query($cncCtChip)->length, $url);
            $this->assertSame('CNC', trim($ctXpath->evaluate('string('.$cncCtChip.'//span[contains(@class,"unified-chip-type-pill")])')), $url);
            $this->assertSame($cncForm->reference(), trim($ctXpath->evaluate('string('.$cncCtChip.'//span[contains(@class,"unified-chip-code")])')), $url);

            $cncPlateCtChip = '//tr[@data-record-id="'.$cncPartial->id.'"]//div[contains(concat(" ",normalize-space(@class)," ")," unified-linked-requests-wrapper ")]//div[@data-transmittal-classification="cnc" and contains(@class,"unified-chip--cnc-transmittal")]/a[@href="'.route('customer-transmittals.show', $cncPlateForm).'"]';
            $this->assertSame(1, $ctXpath->query($cncPlateCtChip)->length, $url);
            $this->assertSame('CNC PLATE', trim($ctXpath->evaluate('string('.$cncPlateCtChip.'//span[contains(@class,"unified-chip-type-pill")])')), $url);
            $this->assertSame($cncPlateForm->reference(), trim($ctXpath->evaluate('string('.$cncPlateCtChip.'//span[contains(@class,"unified-chip-code")])')), $url);
        }

        // 3. Searching by DLT- and CNT- prefixes matches only the matching classification
        $this->get(route('customer-transmittals.index', ['search' => $dealerForm->reference()]))->assertOk()
            ->assertSee('CLS-DEALER-01')->assertDontSee('CLS-CNC-02');
        $this->get(route('customer-transmittals.index', ['search' => $cncForm->reference()]))->assertOk()
            ->assertSee('CLS-CNC-02')->assertDontSee('CLS-DEALER-01');
        $this->get(route('customer-transmittals.index', ['search' => 'CNT-'.str_pad((string) $dealerForm->id, 6, '0', STR_PAD_LEFT)]))->assertOk()
            ->assertDontSee('CLS-DEALER-01');
        $this->get(route('customer-transmittals.index', ['view' => 'forms', 'search' => $cncForm->reference()]))->assertOk()
            ->assertSee($cncForm->reference())->assertDontSee($dealerForm->reference());
        $this->get(route('customer-transmittals.index', ['view' => 'forms', 'search' => 'DLT-'.str_pad((string) $cncForm->id, 6, '0', STR_PAD_LEFT)]))->assertOk()
            ->assertDontSee($cncForm->reference());

        // 4. Show page heading reflects Dealer Transmittal vs CNC Transmittal for LTO staff
        $this->get(route('customer-transmittals.show', $dealerForm))->assertOk()
            ->assertSee('Dealer Transmittal - '.$dealerForm->reference());
        $this->get(route('customer-transmittals.show', $cncForm))->assertOk()
            ->assertSee('CNC Transmittal - '.$cncForm->reference());
    }

    public function test_dashboard_cards_redirect_transmittals_and_transfers_to_their_appropriate_tabs(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        foreach ([$staff, $dealer, $cnc] as $user) {
            $xpath = $this->xpath($this->actingAs($user)->get(route('dashboard'))->assertOk());

            $transmittalCard = '//section[@aria-labelledby="dashboardCustomerTransmittalTitle"]';
            $this->assertSame(
                route('customer-transmittals.index'),
                $xpath->evaluate('string('.$transmittalCard.'/a[@class="dashboard-status-card-primary-link"]/@href)')
            );
            $this->assertSame(
                route('customer-transmittals.index', ['transmittal_status' => 'pending_transit']),
                $xpath->evaluate('string('.$transmittalCard.'//a[.//span[normalize-space(.)="Pending Transmittal"]]/@href)')
            );
            $this->assertSame(
                route('customer-transmittals.index', ['transmittal_status' => 'transmitted']),
                $xpath->evaluate('string('.$transmittalCard.'//a[.//span[normalize-space(.)="Completed Transmittal"]]/@href)')
            );
        }

        $staffXpath = $this->xpath($this->actingAs($staff)->get(route('dashboard'))->assertOk());
        $transferCard = '//section[@aria-labelledby="dashboardTransfersTitle"]';
        $this->assertSame(
            route('transfers.index'),
            $staffXpath->evaluate('string('.$transferCard.'/a[@class="dashboard-status-card-primary-link"]/@href)')
        );
        $this->assertSame(
            route('transfers.index', ['tab' => 'history', 'status' => 'awaiting-approval']),
            $staffXpath->evaluate('string('.$transferCard.'//a[.//span[normalize-space(.)="Outgoing Transfer"]]/@href)')
        );
        $this->assertSame(
            route('transfers.index', ['tab' => 'incoming']),
            $staffXpath->evaluate('string('.$transferCard.'//a[.//span[normalize-space(.)="Incoming Transfer"]]/@href)')
        );
        $this->assertSame(
            route('transfers.index', ['status' => 'rejected']),
            $staffXpath->evaluate('string('.$transferCard.'//a[.//span[normalize-space(.)="Rejected Transfer"]]/@href)')
        );
    }

    public function test_cnc_sees_only_cnc_transmittals_and_dealers_see_only_dealer_transmittals(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);
        $workflow = app(CustomerTransmittalWorkflow::class);

        $dealerUnlinked = $this->readyRecord($staff, [
            'cs_no' => 'SCOPE-DEALER-UNLINKED',
            'transmittal_type' => 'Cash',
            'has_original_cr' => true,
            'outstanding_balance' => 0,
        ]);
        $dealerLinked = $this->readyRecord($staff, [
            'cs_no' => 'SCOPE-DEALER-LINKED',
            'transmittal_type' => 'Cash',
            'has_original_cr' => true,
            'outstanding_balance' => 0,
        ]);
        $cncUnlinked = $this->readyRecord($staff, [
            'cs_no' => 'SCOPE-CNC-UNLINKED',
            'transmittal_type' => 'Financing',
            'has_original_cr' => true,
            'outstanding_balance' => 120000,
            'financing_company' => 'BDO',
        ]);
        $cncLinked = $this->readyRecord($staff, [
            'cs_no' => 'SCOPE-CNC-LINKED',
            'transmittal_type' => 'Financing',
            'has_original_cr' => true,
            'outstanding_balance' => 150000,
            'financing_company' => 'BPI',
        ]);

        $dealerForm = $workflow->create($staff, [$dealerLinked->id], CustomerTransmittal::TYPE_CASH);
        $cncForm = $workflow->create($staff, [$cncLinked->id], CustomerTransmittal::TYPE_FINANCING);

        // CNC only sees CNC transmittals (units and forms), never Dealer transmittals
        $cncUnits = $this->actingAs($cnc)->get(route('customer-transmittals.index'))->assertOk()
            ->assertSee('SCOPE-CNC-UNLINKED')
            ->assertSee('SCOPE-CNC-LINKED')
            ->assertSee($cncForm->reference())
            ->assertDontSee('SCOPE-DEALER-UNLINKED')
            ->assertDontSee('SCOPE-DEALER-LINKED')
            ->assertDontSee($dealerForm->reference());
        $this->assertSame(0, $this->xpath($cncUnits)->query('//*[@data-transmittal-classification="dealer"]')->length);
        $this->assertSame(1, $this->xpath($cncUnits)->query('//*[@data-transmittal-classification="cnc"]')->length);

        $this->actingAs($cnc)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()
            ->assertSee('SCOPE-CNC-LINKED')
            ->assertSee($cncForm->reference())
            ->assertDontSee('SCOPE-DEALER-LINKED')
            ->assertDontSee($dealerForm->reference());

        // Dealer only sees Dealer transmittals (units and forms), never CNC transmittals
        $dealerUnits = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk()
            ->assertSee('SCOPE-DEALER-UNLINKED')
            ->assertSee('SCOPE-DEALER-LINKED')
            ->assertDontSee('SCOPE-CNC-UNLINKED')
            ->assertDontSee('SCOPE-CNC-LINKED')
            ->assertDontSee($cncForm->reference());
        $this->assertSame(0, $this->xpath($dealerUnits)->query('//*[@data-transmittal-classification="cnc"]')->length);

        $this->actingAs($dealer)->get(route('customer-transmittals.index', ['view' => 'forms']))->assertOk()
            ->assertSee('SCOPE-DEALER-LINKED')
            ->assertSee($dealerForm->reference())
            ->assertDontSee('SCOPE-CNC-LINKED')
            ->assertDontSee($cncForm->reference());

        // LTO Staff still sees both
        $this->actingAs($staff)->get(route('customer-transmittals.index'))->assertOk()
            ->assertSee('SCOPE-DEALER-UNLINKED')
            ->assertSee('SCOPE-DEALER-LINKED')
            ->assertSee('SCOPE-CNC-UNLINKED')
            ->assertSee('SCOPE-CNC-LINKED');
    }

    public function test_lto_transmittal_section_renders_save_all_banner_and_upload_supports_json(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = $this->readyRecord($staff, ['transmittal_type' => 'Cash', 'cs_no' => 'CS-SAVE-ALL-1']);
        $form = app(CustomerTransmittalWorkflow::class)->create($staff, [$record->id]);

        $response = $this->actingAs($staff)->get(route('lto.show', [
            'record' => $record,
            'section' => 'transmittal',
            'transmittal_id' => $form->id,
            'from' => 'transmittals',
        ]))->assertOk();

        $xpath = $this->xpath($response);
        $this->assertSame(1, $xpath->query('//div[@id="transmittal-pending-uploads-bar" and @data-transmittal-pending-bar]')->length);
        $this->assertSame(1, $xpath->query('//button[@id="transmittal-banner-save-all-btn" and @data-transmittal-save-all-btn]')->length);
        $this->assertSame(1, $xpath->query('//button[@id="transmittal-clear-all-drafts-btn" and @data-transmittal-clear-all-btn]')->length);

        $file = UploadedFile::fake()->create('signed-transmittal.pdf', 100, 'application/pdf');
        $uploadResponse = $this->actingAs($staff)
            ->postJson(route('customer-transmittals.upload', $form), [
                'document' => $file,
                'return_record_id' => $record->id,
                'from' => 'transmittals',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure(['success', 'message', 'redirect_url']);

        $this->assertStringContainsString('/lto/'.$record->id, (string) $uploadResponse->json('redirect_url'));
        $this->assertTrue($form->fresh()->isTransmitted());
    }

    private function readyRecord(User $user, array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY RS',
            'customer' => 'TRANSMITTAL UI CUSTOMER', 'cs_no' => 'CT-UI-'.Str::uuid(), 'engine_no' => 'ENG-UI-1',
            'chassis_no' => 'CHS-UI-1', 'color' => 'WHITE', 'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => true, 'transmittal_type' => 'Cash', 'created_by' => $user->id,
            'imported_closed_at' => now(), 'imported_closed_by' => $user->id,
        ], $overrides));

        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $path = 'imported-registration/'.$record->id.'/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 registered');
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $this->disk, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
            ]);
        }

        return $record;
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
