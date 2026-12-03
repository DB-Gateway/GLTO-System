<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerTransmittalTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'customer_transmittal_tests']);
        Storage::fake('customer_transmittal_tests');
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_group_creation_automatically_selects_cash_header_and_preserves_vehicle_snapshots(): void
    {
        $first = $this->readyRecord();
        $second = $this->readyRecord(['transmittal_type' => 'cash']);
        $this->post(route('customer-transmittals.store'), [
            'record_ids' => [$first->id, $second->id], 'received_by' => 'Dealer Representative',
        ])->assertSessionHasNoErrors()->assertRedirect(route('customer-transmittals.show', 1));

        $form = CustomerTransmittal::sole();
        $this->assertSame('cash', $form->type);
        $this->assertSame('Pending', $form->status);
        $this->assertSame('Transmittal OR/CR & Plate - Dealer', $form->header());
        $this->assertSame('DLT-000001', $form->reference());
        $this->assertSame($this->staff->name, $form->prepared_by_name);
        $this->assertSame('Dealer Representative', $form->received_by);
        $this->assertSame(2, $form->records_count);
        $this->assertSame([$form->id, $form->id], [$first->fresh()->customer_transmittal_id, $second->fresh()->customer_transmittal_id]);
        $this->assertTrue($form->vehicles[0]['official_receipt']);
        $this->assertTrue($form->vehicles[0]['certificate_of_registration']);
        $this->assertTrue($form->vehicles[0]['has_physical_plate']);
        $this->assertSame($first->engine_no, $form->vehicles[0]['engine_no']);
        $first->update(['customer' => 'CHANGED AFTER FORM CREATION']);
        $this->assertNotSame($first->fresh()->customer, $form->fresh()->vehicles[0]['customer']);
        $this->assertFalse($form->isTransmitted());
    }

    public function test_cnc_requires_outstanding_balance_and_headers_match_registered_and_partial_states(): void
    {
        // 1. Complete (OR, CR Copy, CR Original, Physical Plate) + no outstanding balance -> Dealer ONLY
        $completeNoBalance = $this->readyRecord([
            'outstanding_balance' => 0,
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ]);
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$completeNoBalance->id], 'type' => 'financing'])
            ->assertSessionHasErrors('type');
        $this->assertDatabaseEmpty('customer_transmittals');
        $this->get(route('customer-transmittals.create', ['record_ids' => [$completeNoBalance->id]]))->assertOk()
            ->assertViewHas('canChooseDealer', true)
            ->assertViewHas('canChooseCnc', false)
            ->assertViewHas('type', 'cash');

        // 2. Complete (OR, CR Copy, CR Original, Physical Plate) + outstanding balance -> BOTH Dealer and CNC allowed (LTO chooses priority)
        $completeWithBal = $this->readyRecord([
            'transmittal_type' => 'Financing',
            'financing_company' => 'Example Bank',
            'outstanding_balance' => 50000,
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ]);
        $this->get(route('customer-transmittals.create', ['record_ids' => [$completeWithBal->id]]))->assertOk()
            ->assertViewHas('canChooseDealer', true)
            ->assertViewHas('canChooseCnc', true)
            ->assertViewHas('type', 'financing');

        // Combining zero-balance and outstanding-balance vehicles without explicit type is rejected
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$completeNoBalance->id, $completeWithBal->id]])
            ->assertSessionHasErrors('record_ids');

        $this->post(route('customer-transmittals.store'), ['record_ids' => [$completeWithBal->id], 'type' => 'financing'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Transmittal OR/CR & Plate - CNC', CustomerTransmittal::first()->header());
        $this->assertSame('CNT-000001', CustomerTransmittal::first()->reference());
        $this->assertSame('Example Bank', CustomerTransmittal::first()->vehicles[0]['financing_company']);

        // 3. Partially registered (without Physical Plate) + zero balance -> Dealer ONLY (no CNC option when balance is 0)
        $partialNoPlateZeroBal = $this->readyRecord([
            'has_original_cr' => true, 'has_physical_plate' => false,
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
        ]);
        $this->postJson(route('customer-transmittals.store'), ['record_ids' => [$partialNoPlateZeroBal->id], 'type' => 'financing'])
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->get(route('customer-transmittals.create', ['record_ids' => [$partialNoPlateZeroBal->id], 'type' => 'cash']))->assertOk()
            ->assertViewHas('canChooseDealer', true)->assertViewHas('canChooseCnc', false)->assertViewHas('type', 'cash');

        // 3b. Partially registered (without Physical Plate) + outstanding balance + confirmed Original CR -> both Dealer and CNC allowed
        $partialNoPlateWithBal = $this->readyRecord([
            'has_original_cr' => true, 'has_physical_plate' => false,
            'transmittal_type' => 'Financing', 'outstanding_balance' => 25000,
        ]);
        $this->get(route('customer-transmittals.create', ['record_ids' => [$partialNoPlateWithBal->id], 'type' => 'financing']))->assertOk()
            ->assertViewHas('canChooseDealer', true)->assertViewHas('canChooseCnc', true)->assertViewHas('type', 'financing');
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$partialNoPlateWithBal->id], 'type' => 'financing'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Transmittal OR/CR - CNC', CustomerTransmittal::latest('id')->first()->header());

        // 4. Partially registered (without CR Original Copy) -> Dealer allowed, CNC blocked until CR Original is confirmed
        $partialNoOrigCrWithBal = $this->readyRecord([
            'has_original_cr' => false, 'has_physical_plate' => true,
            'transmittal_type' => 'Financing', 'outstanding_balance' => 50000,
        ]);
        $this->get(route('customer-transmittals.create', ['record_ids' => [$partialNoOrigCrWithBal->id], 'type' => 'cash']))->assertOk()
            ->assertViewHas('canChooseDealer', true)->assertViewHas('canChooseCnc', false)->assertViewHas('type', 'cash');
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$partialNoOrigCrWithBal->id], 'type' => 'financing'])
            ->assertSessionHasErrors('type');
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$partialNoOrigCrWithBal->id], 'type' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Transmittal OR/CR & Plate - Dealer', CustomerTransmittal::latest('id')->first()->header());

        // 5. Partially registered (without CR Original Copy & Physical Plate) -> Dealer allowed, CNC blocked with clear error
        $partialNeitherZeroBal = $this->readyRecord([
            'has_original_cr' => false, 'has_physical_plate' => false,
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
        ]);
        $this->get(route('customer-transmittals.create', ['record_ids' => [$partialNeitherZeroBal->id], 'type' => 'financing']))
            ->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'CR Original'));
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$partialNeitherZeroBal->id], 'type' => 'cash'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Transmittal OR/CR - Dealer', CustomerTransmittal::latest('id')->first()->header());
    }

    public function test_mixed_types_duplicates_and_reserved_vehicles_cannot_create_another_form(): void
    {
        $cash = $this->readyRecord();
        $financing = $this->readyRecord(['transmittal_type' => 'Financing']);
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$cash->id, $financing->id]])
            ->assertSessionHasErrors('record_ids');
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$cash->id, $cash->id]])
            ->assertSessionHasErrors('record_ids.0');
        $this->assertDatabaseEmpty('customer_transmittals');
        $this->createForm($cash);
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$cash->id]])
            ->assertSessionHasErrors('record_ids');
        $this->assertDatabaseCount('customer_transmittals', 1);
    }

    public function test_physical_plate_is_optional_but_missing_documents_and_unpaid_short_payments_are_blocked(): void
    {
        $noPlate = $this->readyRecord(['has_physical_plate' => false]);
        $noOr = $this->readyRecord();
        $noOr->importedRegistrationDocuments()->where('document_type', 'official_receipt')->delete();
        $noFile = $this->readyRecord();
        Storage::disk('customer_transmittal_tests')->delete($noFile->importedRegistrationDocuments()->first()->path);
        $unpaid = $this->readyRecord(['short_payment_amount' => 150, 'short_payment_status' => 'For Approval']);
        foreach ([$noOr, $noFile, $unpaid] as $record) {
            $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
                ->assertSessionHasErrors('record_ids');
        }
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$noPlate->id]])
            ->assertSessionHasNoErrors();
        $this->assertFalse(CustomerTransmittal::sole()->vehicles[0]['has_physical_plate']);
    }

    public function test_a_pending_area_transfer_is_not_eligible_for_transmittal(): void
    {
        $record = $this->readyRecord([
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL,
            'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU',
        ]);
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
            ->assertSessionHasErrors('record_ids');
        $this->assertDatabaseEmpty('customer_transmittals');
    }

    public function test_signed_scan_upload_transmits_every_vehicle_and_is_available_as_a_private_preview(): void
    {
        $first = $this->readyRecord();
        $second = $this->readyRecord();
        $form = $this->createForm($first, $second);
        $vehicles = $form->vehicles;
        unset($vehicles[0]['has_original_cr']);
        $form->update(['vehicles' => $vehicles]);
        $this->assertFalse($first->fresh()->customerTransmittal->isTransmitted());
        $contents = "%PDF-1.4\nSigned transmittal";
        $this->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->createWithContent('signed-transmittal.pdf', $contents),
        ])->assertSessionHasNoErrors()->assertRedirect(route('customer-transmittals.show', $form));

        $form->refresh();
        $this->assertTrue($form->isTransmitted());
        $this->assertSame($this->staff->id, $form->uploaded_by);
        $this->assertStringStartsWith('customer-transmittals/'.$form->id.'/', $form->path);
        Storage::disk('customer_transmittal_tests')->assertExists($form->path);
        $this->assertSame('Transmitted', $first->fresh()->customerTransmittal->status);
        $this->assertSame('Transmitted', $second->fresh()->customerTransmittal->status);
        $response = $this->get(route('customer-transmittals.preview', $form))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($contents, $response->streamedContent());
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertConflict();
        $this->assertSame(1, count(Storage::disk('customer_transmittal_tests')->allFiles('customer-transmittals')));
    }

    public function test_invalid_upload_and_changed_registration_do_not_mark_the_form_transmitted(): void
    {
        $record = $this->readyRecord();
        $form = $this->createForm($record);
        $this->post(route('customer-transmittals.upload', $form), [
            'document' => UploadedFile::fake()->createWithContent('script.php', '<?php echo 1;'),
        ])->assertSessionHasErrors('document');
        $record->update(['has_physical_plate' => false]);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertSessionHasErrors('document');
        $this->assertSame('Pending', $form->fresh()->status);
        $this->assertNull($form->fresh()->path);
        $this->assertSame([], Storage::disk('customer_transmittal_tests')->allFiles('customer-transmittals'));
    }

    public function test_other_staff_dealers_and_out_of_scope_records_cannot_process_a_form(): void
    {
        $record = $this->readyRecord();
        $form = $this->createForm($record);
        $other = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($other)->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
            ->assertSessionHasErrors('record_ids');
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertNotFound();
        $this->get(route('customer-transmittals.show', $form))->assertNotFound();
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($dealer)->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])->assertForbidden();
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertForbidden();
        $this->get(route('customer-transmittals.print', $form))->assertForbidden();
        $this->assertFalse($form->fresh()->isTransmitted());
    }

    public function test_non_imported_registered_request_can_enter_transmittal_without_altering_its_financial_status(): void
    {
        $record = $this->readyRecord(['imported_closed_at' => null, 'imported_closed_by' => null, 'status' => 'For Request', 'yana_status' => 'For Request']);
        $record->importedRegistrationDocuments()->delete();
        $request = PaymentRequest::create([
            'rfp_number' => 'CT-RFP-'.Str::uuid(), 'request_series_code' => 'NCR-TEST-'.Str::random(8), 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'request_date' => now(), 'requested_by' => $this->staff->id, 'status' => 'Registered', 'region' => 'NCR',
        ]);
        $item = $request->items()->create(['lto_record_id' => $record->id, 'amount' => 0, 'has_physical_plate' => true]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $path = 'registration/'.$item->id.'/'.$type.'.pdf';
            Storage::disk('customer_transmittal_tests')->put($path, '%PDF-1.4 registered');
            $item->registrationDocuments()->create([
                'document_type' => $type, 'disk' => 'customer_transmittal_tests', 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
            ]);
        }
        $form = $this->createForm($record);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Registered', $request->fresh()->status);
        $this->assertTrue($form->fresh()->isTransmitted());
    }

    public function test_failed_scan_database_save_cleans_new_file_and_keeps_the_form_pending(): void
    {
        $record = $this->readyRecord();
        $form = $this->createForm($record);
        DB::unprepared("CREATE TRIGGER reject_customer_transmittal_update BEFORE UPDATE ON customer_transmittals BEGIN SELECT RAISE(ABORT, 'Simulated save failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()]);
            $this->fail('The simulated save must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Simulated save failure', $exception->getMessage());
        }
        $this->assertSame('Pending', $form->fresh()->status);
        $this->assertNull($form->fresh()->path);
        $this->assertSame([], Storage::disk('customer_transmittal_tests')->allFiles('customer-transmittals'));
    }

    public function test_pending_form_can_be_refreshed_after_vehicle_corrections_and_old_printed_data_cannot_be_uploaded(): void
    {
        $record = $this->readyRecord();
        $form = $this->createForm($record);
        $record->update(['engine_no' => 'CORRECTED-ENGINE']);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertSessionHasErrors('document');
        $this->assertSame('Pending', $form->fresh()->status);
        $this->assertSame('ENGINE-123', $form->fresh()->vehicles[0]['engine_no']);

        $this->post(route('customer-transmittals.refresh', $form))->assertSessionHasNoErrors()->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame('CORRECTED-ENGINE', $form->fresh()->vehicles[0]['engine_no']);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('customer-transmittals.refresh', $form))->assertConflict();
        $this->assertTrue($form->fresh()->isTransmitted());
    }

    public function test_form_list_show_and_print_render_the_vehicle_checklist_and_signature_lines(): void
    {
        $record = $this->readyRecord();
        $form = $this->createForm($record);
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'forms']))->assertOk()->assertSee($form->reference());
        $this->get(route('customer-transmittals.show', $form))->assertOk()
            ->assertSee('Transmittal OR/CR & Plate - Dealer')->assertSee($record->customer)
            ->assertSee($record->engine_no)->assertSee('OR Available')->assertSee('CR Original Copy')
            ->assertSee('CR Photocopy')->assertSee('Physical Plate')->assertSee('Prepared By:')->assertSee('Received By:')
            ->assertSee('Yes')->assertSee('Upload Signed Transmittal', false);
        $this->get(route('customer-transmittals.print', $form))->assertOk()
            ->assertSee('customer-transmittal-print.js');
    }

    public function test_transmittal_cr_photocopy_and_original_copy_availability_and_transmittal_type_matching_balance(): void
    {
        // 1. Financing record with balance selected with Dealer destination (type=cash)
        $finWithBalance = $this->readyRecord([
            'cs_no' => 'FIN-BAL-001',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 50000,
        ]);
        $response = $this->get(route('customer-transmittals.create', ['record_ids' => [$finWithBalance->id], 'type' => 'cash']));
        $response->assertOk();
        $response->assertSee('CR Photocopy');
        $response->assertSee('CR Original Copy');
        // Transmittal header is Dealer, but vehicle transmittal type is Financing because it has balance
        $response->assertSee('Transmittal OR/CR & Plate - Dealer');
        $vehicles = $response->viewData('previewVehicles');
        $this->assertSame('Financing', $vehicles[0]['transmittal_type']);

        // Store as Dealer form
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$finWithBalance->id], 'type' => 'cash'])
            ->assertSessionHasNoErrors();
        $form = CustomerTransmittal::latest('id')->first();
        $this->assertSame('cash', $form->type);
        $this->assertSame('Financing', $form->vehicles[0]['transmittal_type']);

        // Inspect show page for Financing vehicle: CR Original Copy = No, CR Photocopy = Yes
        $showResponse = $this->get(route('customer-transmittals.show', $form));
        $showResponse->assertOk()
            ->assertSee('CR Photocopy')
            ->assertSee('TRANSMITTAL TYPE')
            ->assertSee('Financing');

        // 2. Cash record with no balance
        $cashNoBalance = $this->readyRecord([
            'cs_no' => 'CASH-NOBAL-002',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => false,
        ]);
        $responseCash = $this->get(route('customer-transmittals.create', ['record_ids' => [$cashNoBalance->id], 'type' => 'cash']));
        $responseCash->assertOk();
        $cashVehicles = $responseCash->viewData('previewVehicles');
        $this->assertSame('Cash', $cashVehicles[0]['transmittal_type']);

        $this->post(route('customer-transmittals.store'), ['record_ids' => [$cashNoBalance->id], 'type' => 'cash'])
            ->assertSessionHasNoErrors();
        $cashForm = CustomerTransmittal::latest('id')->first();
        $this->assertSame('cash', $cashForm->type);
        $this->assertSame('Cash', $cashForm->vehicles[0]['transmittal_type']);
        $this->assertFalse($cashForm->vehicles[0]['has_original_cr']);

        $showCash = $this->get(route('customer-transmittals.show', $cashForm));
        $showCash->assertOk()
            ->assertSee('CR Photocopy')
            ->assertSee('TRANSMITTAL TYPE')
            ->assertSee('Cash');
        $document = new \DOMDocument;
        @$document->loadHTML($showCash->getContent());
        $columns = '//table[@class="transmittal-vehicles"]/tbody/tr[1]/td';
        $xpath = new \DOMXPath($document);
        $this->assertSame('No', $xpath->evaluate('normalize-space('.$columns.'[8])'));
        $this->assertSame('No', $xpath->evaluate('normalize-space('.$columns.'[10])'));

        $this->patchJson(route('lto.original-cr.update', $cashNoBalance), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk();
        $showCash = $this->get(route('customer-transmittals.show', $cashForm))->assertOk();
        @$document->loadHTML($showCash->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('Yes', $xpath->evaluate('normalize-space('.$columns.'[8])'));
        $showCash->assertSeeText('CR Original Copy: Confirmed for CNC bank transmittal only');

        $this->post(route('customer-transmittals.upload', $cashForm), ['document' => $this->scan()])
            ->assertSessionHasNoErrors();

        $this->patchJson(route('lto.physical-plate.update', $cashNoBalance), [
            'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertOk();
        $showCash = $this->get(route('customer-transmittals.show', $cashForm))->assertOk()
            ->assertSeeText('Physical Plate Available: Yes');
        @$document->loadHTML($showCash->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame('No', $xpath->evaluate('normalize-space('.$columns.'[10])'));

        @$document->loadHTML(view('customer-transmittals.pdf', ['transmittal' => $cashForm->fresh()])->render());
        $pdfColumns = '//table[@class="vehicles"]/tbody/tr[1]/td';
        $xpath = new \DOMXPath($document);
        $this->assertSame('Yes', $xpath->evaluate('normalize-space('.$pdfColumns.'[8])'));
        $this->assertSame('No', $xpath->evaluate('normalize-space('.$pdfColumns.'[10])'));
    }

    public function test_create_preview_transmittal_paper_reflects_uploaded_and_confirmed_documents_for_cash_and_cnc(): void
    {
        $completeCash = $this->readyRecord([
            'cs_no' => 'PAPER-CASH-ALL',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => true,
            'has_physical_plate' => true,
        ]);
        $partialNoPlate = $this->readyRecord([
            'cs_no' => 'PAPER-CASH-NOPLATE',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => true,
            'has_physical_plate' => false,
        ]);
        $partialNoOrigCr = $this->readyRecord([
            'cs_no' => 'PAPER-CASH-NOORIG',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_original_cr' => false,
            'has_physical_plate' => true,
        ]);

        $preview = $this->get(route('customer-transmittals.create', [
            'record_ids' => [$completeCash->id, $partialNoPlate->id, $partialNoOrigCr->id],
            'type' => 'cash',
        ]))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($preview->getContent());
        $xpath = new \DOMXPath($document);

        $rowValues = fn (int $recordId) => array_map(
            fn (int $col) => $xpath->evaluate('normalize-space(//div[contains(@class,"transmittal-table-wrap")]//tbody[@data-transmittal-vehicle-id="'.$recordId.'"]/tr[1]/td['.$col.'])'),
            [7, 8, 9, 10] // OR Available, CR Original Copy, CR Photocopy, Physical Plate
        );

        $this->assertSame(['Yes', 'Yes', 'Yes', 'Yes'], $rowValues($completeCash->id));
        $this->assertSame(['Yes', 'Yes', 'Yes', 'No'], $rowValues($partialNoPlate->id));
        $this->assertSame(['Yes', 'No', 'Yes', 'Yes'], $rowValues($partialNoOrigCr->id));

        // Dealer transmittal for a vehicle with Outstanding Balance still displays CR Original column with value "No"
        $dealerWithBalance = $this->readyRecord([
            'cs_no' => 'PAPER-DEALER-BAL',
            'transmittal_type' => 'Financing',
            'outstanding_balance' => 125000,
            'has_original_cr' => true,
            'has_physical_plate' => false,
        ]);
        $dealerBalPreview = $this->get(route('customer-transmittals.create', [
            'record_ids' => [$dealerWithBalance->id],
            'type' => 'cash',
        ]))->assertOk();
        @$document->loadHTML($dealerBalPreview->getContent());
        $dealerBalXpath = new \DOMXPath($document);
        $this->assertSame(
            ['Yes', 'No', 'Yes', 'No'],
            array_map(
                fn (int $col) => $dealerBalXpath->evaluate('normalize-space(//div[contains(@class,"transmittal-table-wrap")]//tbody[@data-transmittal-vehicle-id="'.$dealerWithBalance->id.'"]/tr[1]/td['.$col.'])'),
                [7, 8, 9, 10]
            )
        );

        // CNC transmittal displays all 4 document columns with OR, CR Photocopy, and Physical Plate set to "No"
        $cncPreview = $this->get(route('customer-transmittals.create', [
            'record_ids' => [$dealerWithBalance->id],
            'type' => 'financing',
        ]))->assertOk();
        @$document->loadHTML($cncPreview->getContent());
        $cncXpath = new \DOMXPath($document);
        $this->assertSame(
            ['No', 'Yes', 'No', 'No'],
            array_map(
                fn (int $col) => $cncXpath->evaluate('normalize-space(//div[contains(@class,"transmittal-table-wrap")]//tbody[@data-transmittal-vehicle-id="'.$dealerWithBalance->id.'"]/tr[1]/td['.$col.'])'),
                [7, 8, 9, 10]
            )
        );
    }

    public function test_uploaded_scan_can_be_undone_and_replaced_without_releasing_the_vehicle_group(): void
    {
        $first = $this->readyRecord();
        $second = $this->readyRecord();
        $form = $this->createForm($first, $second);
        $this->get(route('customer-transmittals.show', $form))->assertOk()->assertViewHas('canUndo', false);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertSessionHasNoErrors();
        $path = $form->fresh()->path;
        $this->get(route('customer-transmittals.show', $form))->assertOk()->assertViewHas('canUndo', true)
            ->assertSee(route('customer-transmittals.undo', $form));

        $this->post(route('customer-transmittals.undo', $form))->assertSessionHasNoErrors()
            ->assertRedirect(route('customer-transmittals.show', $form).'#signedTransmittal');
        $form->refresh();
        $this->assertSame('Pending', $form->status);
        foreach (['disk', 'path', 'original_name', 'mime_type', 'size', 'uploaded_by', 'transmitted_at'] as $field) {
            $this->assertNull($form->{$field});
        }
        Storage::disk('customer_transmittal_tests')->assertMissing($path);
        foreach ([$first, $second] as $record) {
            $this->assertSame($form->id, $record->fresh()->customer_transmittal_id);
            $this->assertSame('Pending Transmittal (LTO)', app(LtoRequestWorkflow::class)->vehicleDisplayStatus($record->fresh(), $this->staff));
        }
        $this->get(route('customer-transmittals.preview', $form))->assertNotFound();
        $this->get(route('customer-transmittals.show', $form))->assertOk()->assertViewHas('canUndo', false)
            ->assertSee('Upload Signed Transmittal', false);
        $this->post(route('customer-transmittals.undo', $form))->assertConflict();
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertSessionHasNoErrors();
        $this->assertTrue($form->fresh()->isTransmitted());
    }

    public function test_undo_is_restricted_to_visible_forms_and_blocked_after_dealer_receiving_starts(): void
    {
        $record = $this->readyRecord();
        $form = $this->createForm($record);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertSessionHasNoErrors();
        $path = $form->fresh()->path;
        $other = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($other)->post(route('customer-transmittals.undo', $form))->assertNotFound();
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($dealer)->post(route('customer-transmittals.undo', $form))->assertForbidden();
        $this->actingAs($this->staff);
        $record->update(['dealer_received_or_at' => now()]);
        $this->post(route('customer-transmittals.undo', $form))->assertSessionHasErrors('document');
        $record->update(['dealer_received_or_at' => null]);
        $record->dealerReceiptDocuments()->create([
            'document_type' => \App\Models\DealerReceiptDocument::SIGNED_RECEIPT,
            'disk' => 'customer_transmittal_tests', 'path' => 'dealer-signed.pdf',
            'original_name' => 'dealer-signed.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
        ]);
        $this->post(route('customer-transmittals.undo', $form))->assertSessionHasErrors('document');
        $this->assertTrue($form->fresh()->isTransmitted());
        Storage::disk('customer_transmittal_tests')->assertExists($path);
    }

    public function test_pending_transit_form_blocks_preparing_another_transmittal_until_uploaded(): void
    {
        $record = $this->readyRecord(['has_physical_plate' => false]);
        $form = $this->createForm($record);
        $this->assertSame('Pending', $form->status);

        // Attempting to prepare another transmittal for this record is rejected
        $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
            ->assertSessionHasErrors('record_ids');

        // Cannot preview either
        $this->get(route('customer-transmittals.create', ['record_ids' => [$record->id]]))
            ->assertRedirect(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']));

        // Once the signed scan is uploaded, it becomes Transmitted
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertRedirect(route('customer-transmittals.show', $form));
        $this->assertTrue($form->fresh()->isTransmitted());

        // Now if the physical plate is confirmed available and dealer saves Step 1 receipt, it can prepare Step 2 (Physical Plate)
        $record->refresh();
        $record->update(['has_physical_plate' => true, 'dealer_receipt_saved_at' => now()]);
        $this->assertTrue($record->fresh()->isReadyForPhysicalPlateTransmittal());

        $this->get(route('customer-transmittals.create', ['record_ids' => [$record->id]]))
            ->assertOk()
            ->assertSee('TRANSMITTAL OR/CR & Plate - Dealer');
    }

    public function test_partial_transmittal_forces_two_step_containers_with_lock(): void
    {
        // Vehicle without confirmed physical plate enters partial transmittal
        $record = $this->readyRecord([
            'outstanding_balance' => 50000.00,
            'transmittal_type' => 'Financing',
            'has_original_cr' => true,
            'has_physical_plate' => false,
        ]);

        $this->get(route('customer-transmittals.create', ['record_ids' => [$record->id]]))
            ->assertOk()
            ->assertSee('Two-Step Transmittal (OR/CR Only)')
            ->assertSee('Partial');

        $this->post(route('customer-transmittals.store'), ['record_ids' => [$record->id]])
            ->assertRedirect(route('customer-transmittals.show', 1));

        $form = CustomerTransmittal::sole();
        $this->assertTrue($form->isPartial());
        $this->assertFalse((bool) $record->fresh()->customer_transmittal_includes_plate);

        // The show page should display two-step side-by-side containers and lock overlay on step 2
        $response = $this->get(route('customer-transmittals.show', $form))->assertOk();
        $response->assertSee('rfp-registration-files--two-step', false);
        $response->assertSee('STEP 1 · OR / CR');
        $response->assertSee('STEP 2 · PHYSICAL PLATE');
        $response->assertSee('transmittal-step-lock-overlay', false);
        $response->assertSee('Locked — Step 1 must be completed first');

        // Upload Step 1 scan to mark it transmitted and recipient confirms Step 1 to unlock Step 2
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertRedirect(route('customer-transmittals.show', $form));
        $this->assertTrue($form->fresh()->isTransmitted());
        $record->update(['has_original_cr' => true, 'bank_transmittal_completed_at' => now()]);

        // Now step 2 is unlocked
        $unlockedResponse = $this->get(route('customer-transmittals.show', $form))->assertOk();
        $unlockedResponse->assertDontSee('Locked — Step 1 must be completed first');
    }

    #[DataProvider('partialTransmittalBalances')]
    public function test_or_cr_transmittal_remains_pending_until_the_signed_plate_follow_up(float $balance, string $type): void
    {
        $record = $this->readyRecord([
            'outstanding_balance' => $balance, 'transmittal_type' => $type, 'has_physical_plate' => false,
        ]);
        $workflow = app(LtoRequestWorkflow::class);
        $form = $this->createForm($record);
        $this->assertSame('Pending Transmittal (LTO)', $record->fresh()->customerTransmittalStatus($this->staff));
        $this->assertSame('Pending Transmittal (LTO)', $workflow->vehicleDisplayStatus($record->fresh(), $this->staff));
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($message) => str_contains(strtolower($message), 'pending transmittal'));

        if ($form->isFinancing()) {
            $record->update(['has_original_cr' => true, 'bank_transmittal_completed_at' => now()]);
        } else {
            $record->update(['dealer_receipt_saved_at' => now()]);
        }

        $expectedPendingStatus = 'Pending Transmittal (LTO)';
        foreach (['unavailable', 'confirmed', 'prepared'] as $stage) {
            if ($stage === 'confirmed') {
                $record->update(['has_physical_plate' => true]);
                $this->assertTrue(app(CustomerTransmittalWorkflow::class)->eligible($record->fresh(), $this->staff));
            } elseif ($stage === 'prepared') {
                $plateForm = $this->createForm($record);
                $this->assertSame(CustomerTransmittal::TYPE_PHYSICAL_PLATE, $plateForm->type);
            }

            $this->assertSame($expectedPendingStatus, $record->fresh()->customerTransmittalStatus($this->staff), $stage);
            $this->assertSame($expectedPendingStatus, $workflow->vehicleDisplayStatus($record->fresh(), $this->staff), $stage);
            $this->assertSame($expectedPendingStatus, \App\Support\VehicleFields::exportRegistrationStatus($record->fresh()), $stage);
            $this->assertSame($expectedPendingStatus, $form->fresh()->displayStatus($this->staff), $stage);
            $this->assertTrue($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists(), $stage);
            $this->assertFalse($workflow->physicalPlateTransmittedUnits(LtoRecord::query())->whereKey($record->id)->exists(), $stage);
        }

        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 1)->assertViewHas('transmittedCount', 0);
        $table = $this->get(route('lto.index', ['unit_status' => 'incomplete_transmittal']))->assertOk()->assertSee($expectedPendingStatus);
        $this->assertSame([$record->id], $table->viewData('rows')->getCollection()->pluck('record.id')->all());
        $this->get(route('customer-transmittals.show', $form))->assertOk()->assertSee($expectedPendingStatus)->assertSee('0 / 1 vehicle complete');
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'incomplete']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$record->id]);
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->isEmpty());
        $step = collect(app(\App\Services\RequestTimelineService::class)->getVehicleTimelineSteps($record->fresh(), $this->staff))
            ->firstWhere('title', 'Dealer Transmittal');
        $this->assertSame($expectedPendingStatus, $step['role_label']);
        $this->assertNotSame('completed', $step['status']);

        $this->post(route('customer-transmittals.upload', $plateForm), ['document' => $this->scan()])->assertSessionHasNoErrors();
        if (! $form->isFinancing()) {
            // Still Pending Transmittal (Dealer) until Dealer completes physical plate receiving
            $this->assertSame('Pending Transmittal (Dealer)', $record->fresh()->customerTransmittalStatus($this->staff));
            $this->assertSame('Pending Transmittal (Dealer)', $form->fresh()->displayStatus($this->staff));
            $this->assertSame('Pending Transmittal (Dealer)', $plateForm->fresh()->displayStatus($this->staff));
            $this->assertTrue($workflow->physicalPlateTransmittedUnits(LtoRecord::query())->whereKey($record->id)->exists());
            $this->assertTrue($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());

            $record->update([
                'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(),
                'dealer_received_plate_at' => now(), 'dealer_receipt_completed_at' => now(),
            ]);
        }

        $this->assertSame('Transmitted', $record->fresh()->customerTransmittalStatus($this->staff));
        $this->assertSame('Transmitted', $form->fresh()->displayStatus($this->staff));
        $this->assertSame('Transmitted', $plateForm->fresh()->displayStatus($this->staff));
        $this->assertFalse($workflow->pendingTransitUnits(LtoRecord::query())->whereKey($record->id)->exists());
        $this->get(route('dashboard'))->assertOk()->assertViewHas('pendingTransitCount', 0)->assertViewHas('transmittedCount', 1);
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()
            ->assertViewHas('units', fn ($units) => $units->getCollection()->modelKeys() === [$record->id]);
        $this->get(route('customer-transmittals.show', $form))->assertOk()->assertSee('1 / 1 vehicle complete');

        if (! $form->isFinancing()) {
            // Undo is blocked after dealer receiving starts, so reset dealer plate receipt before undoing plate scan
            $record->update(['dealer_received_plate_at' => null, 'dealer_receipt_completed_at' => null]);
        }
        $this->post(route('customer-transmittals.undo', $plateForm))->assertSessionHasNoErrors();
        $this->assertSame('Pending Transmittal (LTO)', $record->fresh()->customerTransmittalStatus($this->staff));
        $this->assertSame('Pending Transmittal (LTO)', $form->fresh()->displayStatus($this->staff));
    }

    public static function partialTransmittalBalances(): array
    {
        return [[0.00, 'Cash'], [12000.00, 'Financing']];
    }

    public function test_mixed_form_waits_for_every_vehicles_plate_transmittal(): void
    {
        $complete = $this->readyRecord();
        $first = $this->readyRecord(['has_physical_plate' => false]);
        $second = $this->readyRecord(['has_physical_plate' => false]);
        $form = $this->createForm($complete, $first, $second);
        $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertSessionHasNoErrors();
        $this->assertSame('Pending Transmittal (Dealer)', $complete->fresh()->customerTransmittalStatus($this->staff));
        $dealerDone = [
            'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
            'dealer_receipt_saved_at' => now(), 'dealer_receipt_completed_at' => now(),
        ];
        $complete->update($dealerDone);
        $this->assertSame('Transmitted', $complete->fresh()->customerTransmittalStatus($this->staff));
        $this->assertSame('Pending Transmittal (Dealer)', $form->fresh()->displayStatus($this->staff));

        foreach ([$first, $second] as $index => $record) {
            $record->update(['has_physical_plate' => true, 'dealer_receipt_saved_at' => now()]);
            $plateForm = $this->createForm($record);
            $source = $this->get(route('customer-transmittals.show', $form))->assertOk();
            $this->assertStringContainsString('action="'.route('customer-transmittals.upload', $plateForm).'"', $source->getContent());
            $this->post(route('customer-transmittals.upload', $plateForm), ['document' => $this->scan()])->assertSessionHasNoErrors();
            $this->assertSame('Pending Transmittal (Dealer)', $form->fresh()->displayStatus($this->staff));
            $record->update($dealerDone);
            $this->assertSame($index === 0 ? 'Pending Transmittal (Dealer)' : 'Transmitted', $form->fresh()->displayStatus($this->staff));
            $this->assertSame($index === 1, app(CustomerTransmittalWorkflow::class)
                ->completedTransmittals(CustomerTransmittal::query())->whereKey($form->id)->exists());
        }
        $source = $this->get(route('customer-transmittals.show', $form))->assertOk();
        foreach ([$first, $second] as $record) {
            $source->assertSee(route('customer-transmittals.show', $record->fresh()->physicalPlateTransmittal));
        }
    }

    public function test_plate_follow_ups_cannot_mix_the_original_dealer_and_cnc_destinations(): void
    {
        $records = collect(['cash', 'financing'])->map(function ($destination) {
            $record = $this->readyRecord(['has_original_cr' => true, 'has_physical_plate' => false, 'outstanding_balance' => 12000]);
            $form = app(CustomerTransmittalWorkflow::class)->create($this->staff, [$record->id], $destination);
            $this->post(route('customer-transmittals.upload', $form), ['document' => $this->scan()])->assertSessionHasNoErrors();
            $record->update(['has_physical_plate' => true]);

            return $record;
        });
        $this->post(route('customer-transmittals.store'), ['record_ids' => $records->pluck('id')->all(), 'type' => CustomerTransmittal::TYPE_PHYSICAL_PLATE])
            ->assertSessionHasErrors('record_ids');
        foreach ($records as $record) {
            $this->assertNull($record->fresh()->physical_plate_transmittal_id);
        }
    }

    private function readyRecord(array $overrides = []): LtoRecord
    {
        $record = LtoRecord::create(array_replace([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY RS',
            'customer' => 'TRANSMITTAL CUSTOMER', 'cs_no' => 'CT-'.Str::uuid(), 'engine_no' => 'ENGINE-123',
            'chassis_no' => 'CHASSIS-123', 'color' => 'WHITE', 'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => true, 'transmittal_type' => 'Cash', 'created_by' => $this->staff->id,
            'imported_closed_at' => now(), 'imported_closed_by' => $this->staff->id,
        ], $overrides));
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $path = 'imported-registration/'.$record->id.'/'.$type.'.pdf';
            Storage::disk('customer_transmittal_tests')->put($path, '%PDF-1.4 registered');
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'customer_transmittal_tests', 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 20,
            ]);
        }

        return $record;
    }

    private function createForm(LtoRecord ...$records): CustomerTransmittal
    {
        return app(CustomerTransmittalWorkflow::class)->create($this->staff, array_map(fn ($record) => $record->id, $records));
    }

    private function scan(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('signed-transmittal.pdf', "%PDF-1.4\nSigned transmittal");
    }
}
