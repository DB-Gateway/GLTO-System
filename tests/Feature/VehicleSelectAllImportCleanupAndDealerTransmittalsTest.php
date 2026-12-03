<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class VehicleSelectAllImportCleanupAndDealerTransmittalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_vehicle_records_rfp_dropdown_filters_rows_and_labels_the_request_button(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);

        $regVehicle = LtoRecord::create([
            'cs_no' => 'RFPSEL-REG-01',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'Reg Customer',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $spVehicle = LtoRecord::create([
            'cs_no' => 'RFPSEL-SP-01',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'Short Payment Customer',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'created_by' => $staff->id,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-SP-ELIG-01',
            'request_series_code' => 'HON NCR 11 555 26',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'status' => 'Finished',
            'requested_by' => $staff->id,
            'total_amount' => 5000,
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $spVehicle->id,
            'item_description' => 'Registration fee',
            'amount' => 5000,
        ]);
        foreach (array_keys(VehicleRegistrationDocument::TYPES) as $docType) {
            $item->registrationDocuments()->create([
                'document_type' => $docType,
                'disk' => 'registration_documents',
                'path' => $docType.'.pdf',
                'original_name' => $docType.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 100,
                'uploaded_by' => $staff->id,
            ]);
        }

        $allResponse = $this->actingAs($staff)->get(route('lto.index'))->assertOk();
        $allXpath = $this->xpath($allResponse->getContent());
        $options = array_map(
            fn ($opt) => trim($opt->textContent),
            iterator_to_array($allXpath->query('//select[@id="vehicleRfpGroupType"]/option'))
        );
        $this->assertSame(['All', 'RFP Registration', 'RFP Short Payment'], $options);
        $this->assertSame('true', $allXpath->query('//select[@id="vehicleRfpGroupType"]')->item(0)?->getAttribute('data-auto-filter'));
        $button = '//button[@id="vehicleRfpSelectAllBtn" and @data-vehicle-rfp-proceed and @disabled]';
        $buttonLabel = 'string('.$button.'/span[@data-vehicle-rfp-proceed-label])';
        $this->assertSame('Proceed with RFP', $allXpath->evaluate($buttonLabel));
        $allResponse->assertSee('RFPSEL-REG-01')->assertSee('RFPSEL-SP-01');

        // Filtered by RFP Registration: only registration-eligible vehicle is returned
        $regResponse = $this->actingAs($staff)->get(route('lto.index', ['rfp_type' => 'registration']))->assertOk();
        $regXpath = $this->xpath($regResponse->getContent());
        $this->assertSame('registration', $regXpath->evaluate('string(//select[@id="vehicleRfpGroupType"]/option[@selected]/@value)'));
        $this->assertSame('Prepare RFP Registration', $regXpath->evaluate($buttonLabel));
        $regResponse->assertSee('RFPSEL-REG-01')->assertDontSee('RFPSEL-SP-01');

        // Filtered by RFP Short Payment: only short-payment-eligible vehicle is returned
        $spResponse = $this->actingAs($staff)->get(route('lto.index', ['rfp_type' => 'short_payment']))->assertOk();
        $spXpath = $this->xpath($spResponse->getContent());
        $this->assertSame('short_payment', $spXpath->evaluate('string(//select[@id="vehicleRfpGroupType"]/option[@selected]/@value)'));
        $this->assertSame('Prepare RFP Short Payment', $spXpath->evaluate($buttonLabel));
        $spResponse->assertSee('RFPSEL-SP-01')->assertDontSee('RFPSEL-REG-01');

        $otherRegVehicle = $regVehicle->replicate();
        $otherRegVehicle->cs_no = 'RFPSEL-REG-02';
        $otherRegVehicle->save();
        $selectedResponse = $this->actingAs($staff)->get(route('lto.index', [
            'rfp_type' => 'registration',
            'rfp_selected_record' => $regVehicle->id,
            'sort_by' => 'id',
            'sort_order' => 'desc',
            'per_page' => 1,
        ]))->assertOk();
        $selectedResponse->assertSee('RFPSEL-REG-01')->assertDontSee('RFPSEL-REG-02');
        $selectedXpath = $this->xpath($selectedResponse->getContent());
        $this->assertSame('2', $selectedXpath->evaluate('string(//select[@id="vehicleRfpGroupType"]/@data-current-page)'));
        $this->assertSame(0, $selectedXpath->query('//a[contains(@href, "rfp_selected_record")] | //input[@name="rfp_selected_record"]')->length);
        $this->assertSame(0, $selectedXpath->query('//tr[@data-row-composer]')->length);

        // Dealers cannot create payment requests.
        $dealerXpath = $this->xpath($this->actingAs($dealer)->get(route('lto.index'))->assertOk()->getContent());
        $this->assertSame(0, $dealerXpath->query('//select[@id="vehicleRfpGroupType"]')->length);
        $this->assertSame(0, $dealerXpath->query('//button[@id="vehicleRfpSelectAllBtn"]')->length);
    }

    public function test_import_review_removes_all_badges_and_partial_unmatched_prompt_container_while_keeping_footer_modal_trigger(): void
    {
        ModelFeeReference::updateOrCreate(['brand' => 'HONDA', 'model' => 'BR-V S', 'region' => 'NCR'], [
            'lto_fee' => 8000, 'pnp_fee' => 200, 'misc_fee' => 25, 'use_model_fees' => true,
            'has_row_pnp_misc_override' => true, 'use_sop_model_fees' => true, 'pnp_sop' => 0, 'lto_sop' => 0,
        ]);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        // Existing record to also exercise duplicate modal copy card
        LtoRecord::create([
            'cs_no' => 'IMPCLN03',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'BR-V S',
            'color' => 'BLACK',
            'customer' => 'OLD CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Released Report LTO View');
        $sheet->fromArray([
            VehicleFields::headers(),
            ['H001', 'H001-Vehicle', '2026-11-14', 'UNMATCHED TRIM', 'WHITE', 'IMPCLN01', 'ENGINE001', 'CHASSIS001', 'N/A', 'CUSTOMER 1', 'HONDA MAKATI', 0],
            ['H001', 'H001-Vehicle', '2026-11-14', 'BR-V S', 'WHITE', 'IMPCLN02', 'ENGINE002', 'CHASSIS002', 'N/A', 'CUSTOMER 2', 'HONDA MAKATI', 0],
            ['H001', 'H001-Vehicle', '2026-11-14', 'BR-V S', 'WHITE', 'IMPCLN03', 'ENGINE003', 'CHASSIS003', 'N/A', 'CUSTOMER 3', 'HONDA MAKATI', 0],
            ['H001', 'H001-Vehicle', '2026-11-14', 'BR-V S', 'WHITE', 'IMPCLN04', 'ENGINE004', 'CHASSIS004', 'N/A', 'CUSTOMER 4', 'HONDA MAKATI', 0],
            ['H001', 'H001-Vehicle', '2026-11-14', 'BR-V S', 'WHITE', 'IMPCLN05', 'ENGINE005', 'CHASSIS005', 'N/A', 'CUSTOMER 5', 'HONDA MAKATI', 0],
        ], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'yana-clean-');
        try {
            (new Xlsx($book))->save($path);
            $file = UploadedFile::fake()->createWithContent('YANA.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }

        $response = $this->actingAs($staff)->post(route('lto.import'), ['file' => $file])->assertOk()->assertViewIs('lto.import-review');
        $html = $response->getContent();
        $xpath = $this->xpath($html);

        // No badges anywhere in import review
        $this->assertSame(0, $xpath->query('//*[contains(@class,"yana-import-model-badge")]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"import-duplicate-status-badge")]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"import-duplicate-series-badge")]')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"import-duplicate-diff-tag")]')->length);
        $response->assertDontSee('Matched in Fees (LTO FEES)');

        // Partial prompt container is removed completely
        $this->assertSame(0, $xpath->query('//*[contains(@class,"yana-import-prompt--partial")]')->length);

        // Footer View Unmatched Vehicle button and unmatched modal remain functional
        $this->assertSame(1, $xpath->query('//div[contains(@class,"yana-import-footer")]//button[@data-open-unmatched-modal and @aria-controls="unmatchedVariantsModal"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="unmatchedVariantsModal"]//tr[@data-unmatched-row-key]')->length);
    }

    public function test_dealer_user_transmittals_removes_all_filters_while_keeping_search(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);

        $recordA = LtoRecord::create([
            'cs_no' => 'DLRTX-ALPHA',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'Alpha Customer',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'created_by' => $staff->id,
        ]);
        $recordB = LtoRecord::create([
            'cs_no' => 'DLRTX-BETA',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'BR-V',
            'customer' => 'Beta Customer',
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'transmittal_type' => 'Cash',
            'outstanding_balance' => 0,
            'has_physical_plate' => true,
            'has_original_cr' => true,
            'created_by' => $staff->id,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-DLRTX-01',
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'request_series_code' => 'HON NCR 11 888 26',
            'status' => 'Registered',
            'requested_by' => $staff->id,
            'closed_at' => now(),
        ]);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        foreach ([$recordA, $recordB] as $record) {
            $item = $rfp->items()->create([
                'lto_record_id' => $record->id,
                'amount' => 1500,
                'has_physical_plate' => true,
                'has_original_cr' => true,
                'registration_verified_at' => now(),
                'registration_verified_by' => $staff->id,
            ]);
            foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $docType => $docName) {
                $docPath = "registration-documents/{$rfp->id}/{$item->id}/{$docName}";
                Storage::disk($disk)->put($docPath, '%PDF-1.4 test');
                $item->registrationDocuments()->create([
                    'document_type' => $docType,
                    'disk' => $disk,
                    'path' => $docPath,
                    'original_name' => $docName,
                    'mime_type' => 'application/pdf',
                    'size' => 12,
                    'uploaded_by' => $staff->id,
                ]);
            }
        }

        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $form = $txWorkflow->create($staff, [$recordA->id, $recordB->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer',
            'original_cr' => true,
            'physical_plate' => true,
        ]);
        $txWorkflow->upload($form, $staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed'));

        foreach ([route('customer-transmittals.index'), route('customer-transmittals.index', ['view' => 'forms'])] as $url) {
            $dealerResp = $this->actingAs($dealer)->get($url)->assertOk();
            $dealerXpath = $this->xpath($dealerResp->getContent());

            // Search input remains
            $this->assertSame(1, $dealerXpath->query('//form[@data-transmittal-filter-form]//input[@id="transmittalSearch" and @name="search"]')->length);
            // All filter selects are removed for dealer user
            $this->assertSame(0, $dealerXpath->query('//form[@data-transmittal-filter-form]//select')->length);
            $this->assertSame(0, $dealerXpath->query('//select[@id="transmittalStatusFilter" or @id="transmittalHeaderFilter" or @id="transmittalBrandFilter" or @id="transmittalBranchFilter" or @id="transmittalBankFilter" or @id="transmittalAreaFilter"]')->length);
        }

        // Dealer search still filters matching records properly
        $searchResp = $this->actingAs($dealer)->get(route('customer-transmittals.index', ['search' => 'DLRTX-ALPHA']))->assertOk();
        $searchResp->assertSee('DLRTX-ALPHA')->assertDontSee('DLRTX-BETA');

        // LTO Staff still has brand and branch filters.
        $staffXpath = $this->xpath($this->actingAs($staff)->get(route('customer-transmittals.index'))->assertOk()->getContent());
        $this->assertSame(1, $staffXpath->query('//form[@data-transmittal-filter-form]//select[@name="brand"]')->length);
        $this->assertSame(1, $staffXpath->query('//form[@data-transmittal-filter-form]//select[@name="branch"]')->length);
        $this->assertSame(0, $staffXpath->query('//form[@data-transmittal-filter-form]//*[@name="transmittal_status"]')->length);

        $prepareResponse = $this->get(route('customer-transmittals.index', ['transmittal_status' => 'for_transmittal']))->assertOk();
        $prepareXpath = $this->xpath($prepareResponse->getContent());
        $this->assertSame(0, $prepareXpath->query('//select[@name="transmittal_status"]')->length);
        $this->assertSame('for_transmittal', $prepareXpath->evaluate('string(//form[@data-transmittal-filter-form]/input[@type="hidden" and @name="transmittal_status"]/@value)'));
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($html);

        return new DOMXPath($dom);
    }
}
