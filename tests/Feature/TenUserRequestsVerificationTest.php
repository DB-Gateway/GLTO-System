<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoNotification;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\ProcessingNotifications;
use App\Services\RfpRates;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class TenUserRequestsVerificationTest extends TestCase
{
    use RefreshDatabase;

    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake((string) config('registration-documents.disk', 'registration_documents'));
        RfpRates::ensureModelFeeReferences();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    private function makeWorkbook(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Released Report LTO View');
        $sheet->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'cs-alpha-');
        $xlsxPath = $path.'.xlsx';
        @unlink($path);
        (new Xlsx($book))->save($xlsxPath);
        $book->disconnectWorksheets();
        $this->tempFiles[] = $xlsxPath;

        return new UploadedFile($xlsxPath, 'YANA Released Report.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_req1_transfer_in_hides_canceled_status_filter_and_ignores_canceled_param(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $vehInAccepted = LtoRecord::create([
            'cs_no' => 'TRIN001', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Cust In',
            'branch' => 'CEBU', 'region' => 'CEBU', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);
        $vehOutCanceled = LtoRecord::create([
            'cs_no' => 'TROUT002', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Cust Out',
            'branch' => 'NCR', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
        ]);

        $inAccepted = AreaTransferRequest::create([
            'lto_record_id' => $vehInAccepted->id, 'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $supervisor->id,
        ]);
        $outCanceled = AreaTransferRequest::create([
            'lto_record_id' => $vehOutCanceled->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_CANCELLED, 'requested_by' => $supervisor->id,
        ]);

        // Transfer In: Canceled option hidden, and passing status=canceled is ignored
        $respIn = $this->actingAs($supervisor)->get(route('transfers.index', ['transfer_type' => 'in', 'status' => 'canceled']))->assertOk();
        $xpathIn = $this->xpath($respIn->getContent());
        $optionsIn = array_map(fn ($o) => trim($o->textContent), iterator_to_array($xpathIn->query('//select[@id="historyStatusFilter"]/option')));
        $this->assertNotContains('Canceled', $optionsIn);
        $respIn->assertViewHas('activeStatusFilter', 'all')
            ->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$inAccepted->id]);

        // Transfer Out: Canceled option still visible and filters canceled outgoing transfers
        $respOut = $this->actingAs($supervisor)->get(route('transfers.index', ['transfer_type' => 'out', 'status' => 'canceled']))->assertOk();
        $xpathOut = $this->xpath($respOut->getContent());
        $optionsOut = array_map(fn ($o) => trim($o->textContent), iterator_to_array($xpathOut->query('//select[@id="historyStatusFilter"]/option')));
        $this->assertContains('Canceled', $optionsOut);
        $respOut->assertViewHas('historyTransfers', fn ($rows) => $rows->pluck('id')->all() === [$outCanceled->id]);
    }

    public function test_req2_and_req4_transfer_button_removed_globally_and_only_available_on_area_transfers_with_all_eligible_vehicles(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $availableUntransferred = LtoRecord::create([
            'cs_no' => 'AVAIL101', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Available Untransferred',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $processingVehicle = LtoRecord::create([
            'cs_no' => 'PROC202', 'brand' => 'HONDA', 'model' => 'CIVIC', 'customer' => 'In Processing',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Under Registration', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $rfpVehicle = LtoRecord::create([
            'cs_no' => 'RFP303', 'brand' => 'HONDA', 'model' => 'BRV', 'customer' => 'Has Active RFP',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-REQ4-01', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Processing', 'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create(['payment_request_id' => $rfp->id, 'lto_record_id' => $rfpVehicle->id, 'amount' => 1000]);

        // The toolbar prepares transfers for eligible vehicles.
        $transfersResp = $this->actingAs($staff)->get(route('transfers.index'))->assertOk();
        $transfersResp->assertDontSee('Transfer Vehicle to Another Area')
            ->assertDontSee('id="transferTabModal"', false)
            ->assertSee('AVAIL101')
            ->assertDontSee('PROC202')
            ->assertDontSee('RFP303')
            ->assertViewHas('transferableVehicleIds', fn ($ids) => in_array($availableUntransferred->id, $ids, true)
                && ! in_array($processingVehicle->id, $ids, true)
                && ! in_array($rfpVehicle->id, $ids, true));
        $transfersXpath = $this->xpath($transfersResp->getContent());
        $this->assertSame(1, $transfersXpath->query('//button[@id="vehicleTransferPrepareBtn" and @disabled]')->length);
        $this->assertSame(0, $transfersXpath->query('//button[@data-transfer-unit]')->length);
        $this->assertSame(1, $transfersXpath->query('//input[@data-unit-select and @value="'.$availableUntransferred->id.'" and @data-auto-filter-available]')->length);

        // Status filter 'available' returns only available-to-transfer vehicles
        $availableOnly = $this->actingAs($staff)->get(route('transfers.index', ['status' => 'available']))->assertOk();
        $availableOnly->assertSee('AVAIL101')->assertDontSee('PROC202')->assertDontSee('RFP303');

        // Vehicle Records, Vehicle Show, and RFP Show MUST NOT have transfer initiation buttons or modals
        $ltoIndex = $this->actingAs($staff)->get(route('lto.index'))->assertOk();
        $ltoIndex->assertDontSee('id="vehicleTransferPrepareBtn"', false)->assertDontSee('id="ltoTransferModal"', false);

        $ltoShow = $this->actingAs($staff)->get(route('lto.show', $availableUntransferred))->assertOk();
        $ltoShow->assertDontSee('Transfer Vehicle')->assertDontSee('transferModal_vehicle_');

        $rfpShow = $this->actingAs($staff)->get(route('rfp.show', $rfp))->assertOk();
        $rfpShow->assertDontSee('Transfer Vehicle')->assertDontSee('transferModal_payment_request_');
    }

    public function test_req3_cs_no_must_be_alphanumeric_on_import_and_is_normalized_all_caps_in_vehicle_records(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        $headers = VehicleFields::headers();
        $invalidRows = [
            $headers,
            ['HN01', 'HN01-Vehicle', '2026-11-01', 'CITY', 'White', 'abc-123', 'ENG01', 'CHS01', null, 'Alpha Cust', 'HONDA MAKATI', '0.00'],
            ['HN01', 'HN01-Vehicle', '2026-11-01', 'CITY', 'White', 'abc 456', 'ENG02', 'CHS02', null, 'Beta Cust', 'HONDA MAKATI', '0.00'],
            ['HN01', 'HN01-Vehicle', '2026-11-01', 'CITY', 'White', 'def789', 'ENG03', 'CHS03', null, 'Gamma Cust', 'HONDA MAKATI', '0.00'],
        ];

        $preview = app(VehicleSpreadsheet::class)->preview($this->makeWorkbook($invalidRows), $staff);
        $this->assertSame(1, $preview['cs_invalid_count']);
        $this->assertSame(1, $preview['cs_space_count']);
        $this->assertCount(2, $preview['rejected']);
        $this->assertCount(1, $preview['rows']);
        $this->assertSame('DEF789', $preview['rows'][0]['values']['cs_no']);

        // Model saving also normalizes lowercase CS No. to ALL CAPS
        $created = LtoRecord::create([
            'cs_no' => 'mix123abc', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Caps Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $this->assertSame('MIX123ABC', $created->fresh()->cs_no);

        // Vehicle Records displays CS No. in ALL CAPS
        $this->actingAs($staff)->get(route('lto.index'))->assertOk()->assertSee('MIX123ABC');
    }

    public function test_req5_green_yes_and_undo_buttons_on_bank_transmittal_and_physical_plate_across_tabs(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record = LtoRecord::create([
            'cs_no' => 'GREENYES01', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Green Yes Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 300000, 'financing_company' => 'BDO',
            'has_physical_plate' => true, 'has_original_cr' => true,
            'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
            'bank_transmittal_completed_at' => now(), 'bank_transmittal_completed_by' => $cnc->id,
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-GREEN-01', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'request_series_code' => 'HON NCR 11 901 26',
            'status' => 'Registered', 'requested_by' => $staff->id, 'closed_at' => now(),
        ]);
        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id, 'lto_record_id' => $record->id, 'amount' => 1500,
            'has_physical_plate' => true, 'has_original_cr' => true,
            'registration_verified_at' => now(), 'registration_verified_by' => $staff->id,
        ]);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
            Storage::disk($disk)->put($path, '%PDF-1.4 test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id, 'document_type' => $type, 'disk' => $disk,
                'path' => $path, 'original_name' => $name, 'mime_type' => 'application/pdf', 'size' => 12,
                'uploaded_by' => $staff->id,
            ]);
        }

        // 1. Vehicle Records table: the Physical Plate document button handles confirmation and undo
        $ltoIndexXpath = $this->xpath($this->actingAs($staff)->get(route('lto.index'))->assertOk()->getContent());
        $documents = '//tr[@id="lto-vehicle-row-'.$record->id.'"]/td[@data-vehicle-documents]';
        $this->assertSame(1, $ltoIndexXpath->query($documents.'//button[@data-physical-plate-edit and @aria-checked="true" and not(@disabled)]')->length);
        $this->assertSame(0, $ltoIndexXpath->query($documents.'//button[@data-undo-physical-plate-table]')->length);

        // 2. Vehicle Show: Physical Plate & Original CR buttons have is-confirmed-yes + Undo visible
        $ltoShowXpath = $this->xpath($this->actingAs($staff)->get(route('lto.show', $record))->assertOk()->getContent());
        $this->assertGreaterThanOrEqual(1, $ltoShowXpath->query('//button[@data-confirm-physical-plate and contains(@class,"is-confirmed-yes") and normalize-space(.)="Yes"]')->length);
        $this->assertGreaterThanOrEqual(1, $ltoShowXpath->query('//button[@data-undo-physical-plate and not(@hidden)]')->length);
        $this->assertGreaterThanOrEqual(1, $ltoShowXpath->query('//button[@data-confirm-original-cr and contains(@class,"is-confirmed-yes") and normalize-space(.)="Yes"]')->length);

        // 3. RFP Show for Staff: Physical Plate Yes (green) + Undo visible even when saved/locked
        $rfpStaffXpath = $this->xpath($this->actingAs($staff)->get(route('rfp.show', $rfp))->assertOk()->getContent());
        $this->assertSame(1, $rfpStaffXpath->query('//button[@data-confirm-physical-plate and contains(@class,"is-confirmed-yes") and normalize-space(.)="Yes"]')->length);
        $this->assertSame(1, $rfpStaffXpath->query('//button[@data-undo-physical-plate and not(@hidden)]')->length);

        // 4. RFP Show for CNC: Bank Transmittal Yes (green) + Undo visible
        $rfpCncXpath = $this->xpath($this->actingAs($cnc)->get(route('rfp.show', $rfp))->assertOk()->getContent());
        $this->assertSame(1, $rfpCncXpath->query('//button[@data-confirm-bank-transmittal and contains(@class,"is-confirmed-yes") and normalize-space(.)="Yes"]')->length);
        $this->assertSame(1, $rfpCncXpath->query('//button[@data-undo-bank-transmittal and not(@hidden)]')->length);

        // 5. Transmittals table for CNC: no row action buttons; uses row checkboxes and toolbar batch Undo Bank Transmittal
        $txCncXpath = $this->xpath($this->actingAs($cnc)->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted']))->assertOk()->getContent());
        $this->assertSame(0, $txCncXpath->query('//tr[@id="transmittal-unit-'.$record->id.'"]//*[@data-bank-transmittal-control]')->length);
        $this->assertSame(0, $txCncXpath->query('//tr[@id="transmittal-unit-'.$record->id.'"]//*[contains(@class,"unified-icon-action") or contains(@class,"unified-row-dropdown")]')->length);
        $this->assertSame(1, $txCncXpath->query('//tr[@id="transmittal-unit-'.$record->id.'"]//input[@data-bank-transmittal-unit-box]')->length);
        $this->assertSame(1, $txCncXpath->query('//button[@data-bank-transmittal-batch-url and @data-bank-transmittal-completed="false"]')->length);
    }

    public function test_req6_req7_req8_req9_transmittals_rename_unified_show_dropdown_removal_and_no_table_print(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $record = LtoRecord::create([
            'cs_no' => 'UNIFIED99', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Unified Show Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_physical_plate' => true, 'has_original_cr' => true,
            'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-UNIFIED-99', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'request_series_code' => 'HON NCR 11 999 26',
            'status' => 'Registered', 'requested_by' => $staff->id, 'closed_at' => now(),
        ]);
        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id, 'lto_record_id' => $record->id, 'amount' => 1500,
            'has_physical_plate' => true, 'has_original_cr' => true,
            'registration_verified_at' => now(), 'registration_verified_by' => $staff->id,
        ]);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
            Storage::disk($disk)->put($path, '%PDF-1.4 test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id, 'document_type' => $type, 'disk' => $disk,
                'path' => $path, 'original_name' => $name, 'mime_type' => 'application/pdf', 'size' => 12,
                'uploaded_by' => $staff->id,
            ]);
        }
        $transfer = AreaTransferRequest::create([
            'lto_record_id' => $record->id, 'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $staff->id,
            'assigned_to' => $staff->id, 'responded_at' => now(),
        ]);
        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $transmittal = $txWorkflow->create($staff, [$record->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);
        $txWorkflow->upload($transmittal, $staff, UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed'));

        // Req #6: Sidebar & Topbar say "Transmittals" for LTO, Dealer, and CNC
        foreach ([$staff, $dealer, $cnc] as $viewer) {
            $txResp = $this->actingAs($viewer)->get(route('customer-transmittals.index'))->assertOk();
            $txResp->assertSee('<span>Transmittals</span>', false)
                ->assertDontSee('<span>Customer Transmittals</span>', false)
                ->assertDontSee('<span>Dealer Transmittals</span>', false);
        }

        // Req #8: All roles (LTO, Dealers & CNC) have NO row dropdowns on Transmittals
        $staffTxXpath = $this->xpath($this->actingAs($staff)->get(route('customer-transmittals.index'))->assertOk()->getContent());
        $this->assertSame(0, $staffTxXpath->query('//*[@data-transmittal-dropdown] | //table//tbody//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action")]')->length);

        $dealerTxResp = $this->actingAs($dealer)->get(route('customer-transmittals.index'))->assertOk();
        $dealerTxXpath = $this->xpath($dealerTxResp->getContent());
        $this->assertSame(0, $dealerTxXpath->query('//*[@data-transmittal-dropdown] | //table//tbody//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action")]')->length);
        // The Dealer's clickable row opens Vehicle Details while keeping Transmittals active in sidebar.
        $dealerRowHref = $dealerTxXpath->evaluate('string(//tr[@id="transmittal-unit-'.$record->id.'"]/@data-row-href)');
        $this->assertSame(route('lto.show', [$record, 'section' => 'vehicle', 'transmittal_id' => $transmittal->id, 'from' => 'transmittals']).'#section-vehicle', $dealerRowHref);

        $sections = ['vehicle', 'request', 'transfer', 'transmittal'];
        $vehicleProgress = null;
        $this->actingAs($staff);
        foreach ($sections as $section) {
            $url = route('lto.show', [
                'record' => $record,
                'section' => $section,
                'rfp_id' => $rfp->id,
                'transfer_id' => $transfer->id,
                'transmittal_id' => $transmittal->id,
            ]).'#section-'.$section;
            $unified = $this->xpath($this->get($url)->assertOk()->getContent());
            $this->assertSame($section, $unified->evaluate('string(//*[@data-unified-show-page]/@data-active-section)'));
            $this->assertSame($sections, array_map(
                fn ($node) => $node->getAttribute('data-show-section'),
                iterator_to_array($unified->query('//*[@data-show-section]')),
            ));

            $lifecycle = $unified->query('//*[@data-unified-show-page]//aside[@data-processing-lifecycle][not(ancestor::*[@data-show-section])]');
            $this->assertCount(1, $lifecycle);
            $this->assertCount(1, $unified->query('//*[self::h2 or self::h3][normalize-space(.)="Processing Lifecycle"]'));
            $this->assertStringContainsString('Vehicle Encoded / Imported', $lifecycle->item(0)->textContent);

            $steps = $unified->query('.//*[contains(concat(" ", normalize-space(@class), " "), " timeline-step-item ")]', $lifecycle->item(0));
            $progress = array_map(
                fn ($step) => [$step->getAttribute('class'), trim($step->textContent)],
                iterator_to_array($steps),
            );
            $this->assertNotEmpty($progress);
            $vehicleProgress ??= $progress;
            $this->assertSame($vehicleProgress, $progress);
        }

        // Req #7: Dashboard uses clickable rows without text "View" button or eye icon
        $dashXpath = $this->xpath($this->actingAs($staff)->get(route('dashboard'))->assertOk()->getContent());
        $this->assertSame(0, $dashXpath->query('//table[@data-table-key="dashboard-recent-vehicles"]//a[normalize-space(.)="View"]')->length);
        $this->assertSame(0, $dashXpath->query('//table[@data-table-key="dashboard-recent-vehicles"]//a[contains(@class,"unified-icon-action")]')->length);
        $this->assertSame(1, $dashXpath->query('//table[@data-table-key="dashboard-recent-vehicles"]//tr[@data-row-href]')->length);

        // Req #9: Print receipt button removed from Vehicle Records table for Dealers & LTO, kept on Vehicle Show
        $dealerLtoIndex = $this->actingAs($dealer)->get(route('lto.index'))->assertOk();
        $dealerLtoIndex->assertDontSee('data-vehicle-receipt-open', false)
            ->assertDontSee('Print receipt');
        $dealerShow = $this->actingAs($dealer)->get(route('lto.show', $record))->assertOk();
        $dealerShow->assertSee('Print receipt');
        $dealerShowXpath = $this->xpath($dealerShow->getContent());
        $this->assertSame(0, $dealerShowXpath->query('//*[@data-related-records-dropdown]')->length);
    }

    public function test_req10_unused_views_removed_and_batch_notifications_work(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/lto/_import-requirements.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/lto/_vehicle-registration-progress.blade.php'));
        $this->assertFileDoesNotExist(resource_path('views/components/registration-progress.blade.php'));

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $vehicles = collect([1, 2, 3])->map(fn ($i) => LtoRecord::create([
            'cs_no' => 'BATCH00'.$i, 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Batch '.$i,
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'created_by' => $staff->id,
        ]));

        $notifications = app(ProcessingNotifications::class);
        $notifications->sendToVehicles(
            $vehicles,
            'dealer_receipt_ready',
            fn () => 'Customer receiving ready',
            fn (LtoRecord $v) => "Confirm receiving for CS #{$v->cs_no}.",
            'NCR',
            fn (User $u) => $u->can('upload-dealer-receipt-documents'),
            $staff->id
        );

        $this->assertSame(3, LtoNotification::where('user_id', $dealer->id)->where('kind', 'dealer_receipt_ready')->count());

        $notifications->retireRemindersMany(LtoRecord::class, $vehicles->pluck('id')->all(), ['dealer_receipt_ready']);
        $this->assertSame(0, LtoNotification::where('user_id', $dealer->id)->whereNull('read_at')->count());
    }

    public function test_unified_show_transmittal_upload_is_decoupled_from_registration_inputs_and_returns_to_transmittal_section(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'cs_no' => 'UNIFIEDTX1', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Unified Upload Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'has_original_cr' => true, 'has_physical_plate' => true, 'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-UNIFIED-TX-1', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Registered', 'requested_by' => $staff->id,
        ]);
        $item = PaymentRequestItem::create(['payment_request_id' => $rfp->id, 'lto_record_id' => $record->id, 'amount' => 1000]);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        Storage::fake($disk);
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $type) {
            $path = "reg/{$record->id}/{$type}.pdf";
            Storage::disk($disk)->put($path, '%PDF-1.4 test');
            VehicleRegistrationDocument::create([
                'payment_request_id' => $rfp->id, 'payment_request_item_id' => $item->id, 'lto_record_id' => $record->id,
                'document_type' => $type, 'disk' => $disk, 'path' => $path, 'original_name' => "{$type}.pdf",
                'mime_type' => 'application/pdf', 'size' => 120, 'uploaded_by' => $staff->id,
            ]);
        }

        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $transmittal = $txWorkflow->create($staff, [$record->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);

        // Unified page shows both #section-request (with #registration-documents) and #section-transmittal (unsigned upload form)
        $unifiedResp = $this->actingAs($staff)
            ->get(route('lto.show', [$record, 'section' => 'transmittal', 'transmittal_id' => $transmittal->id]))
            ->assertOk();
        $xpath = $this->xpath($unifiedResp->getContent());

        // Transmittal file input must NOT share the .rfp-registration-file-input class (which caused RFP JS to disable it)
        $txFileInputs = $xpath->query('//section[@id="section-transmittal"]//form[contains(@class,"transmittal-signed-upload-form")]//input[@type="file" and @name="document"]');
        $this->assertGreaterThan(0, $txFileInputs->length);
        foreach ($txFileInputs as $input) {
            $classList = preg_split('/\s+/', trim((string) $input->getAttribute('class')));
            $this->assertContains('transmittal-file-input', $classList);
            $this->assertNotContains('rfp-registration-file-input', $classList);
        }

        // Hidden return_record_id is included on the embedded upload form
        $returnInputs = $xpath->query('//section[@id="section-transmittal"]//form[contains(@class,"transmittal-signed-upload-form")]//input[@type="hidden" and @name="return_record_id" and @value="'.$record->id.'"]');
        $this->assertGreaterThan(0, $returnInputs->length);

        // Document viewer modals are deduplicated per context and assets are loaded for image/PDF preview
        $this->assertSame(1, $xpath->query('//*[@id="rfp-document-viewer-modal"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="lto-document-viewer-modal"]')->length);
        $this->assertGreaterThanOrEqual(1, $xpath->query('//script[contains(@src,"document-viewer.js")]')->length);
        $this->assertGreaterThanOrEqual(1, $xpath->query('//link[contains(@href,"document-viewer.css")]')->length);
        $glsCss = file_get_contents(public_path('css/gls.css'));
        $this->assertDoesNotMatchRegularExpression('/\.unified-show-section\s*\{[^}]*isolation\s*:\s*isolate/s', $glsCss);

        // Uploading from unified page succeeds and redirects back to unified #section-transmittal
        $expectedUnifiedUrl = route('lto.show', [$record, 'section' => 'transmittal', 'transmittal_id' => $transmittal->id]).'#section-transmittal';
        $this->actingAs($staff)
            ->post(route('customer-transmittals.upload', $transmittal), [
                'return_record_id' => $record->id,
                'document' => UploadedFile::fake()->createWithContent('signed-scan.pdf', '%PDF-1.4 signed transmittal'),
            ])
            ->assertRedirect($expectedUnifiedUrl)
            ->assertSessionHasNoErrors();

        $this->assertTrue($transmittal->fresh()->isTransmitted());

        // Undoing from unified page also redirects cleanly back to unified #section-transmittal
        $this->actingAs($staff)
            ->post(route('customer-transmittals.undo', $transmittal), [
                'return_record_id' => $record->id,
            ])
            ->assertRedirect($expectedUnifiedUrl)
            ->assertSessionHasNoErrors();

        $this->assertFalse($transmittal->fresh()->isTransmitted());

        // Standalone upload without return_record_id still redirects to customer-transmittals.show
        $this->actingAs($staff)
            ->post(route('customer-transmittals.upload', $transmittal), [
                'document' => UploadedFile::fake()->createWithContent('standalone-scan.pdf', '%PDF-1.4 standalone'),
            ])
            ->assertRedirect(route('customer-transmittals.show', $transmittal))
            ->assertSessionHasNoErrors();
    }

    public function test_unified_show_imported_closed_vehicle_does_not_swallow_transmittal_validation_errors(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record = LtoRecord::create([
            'cs_no' => 'IMPCLOSE1', 'brand' => 'HONDA', 'model' => 'CIVIC', 'customer' => 'Imported Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'imported_closed_at' => now(), 'has_original_cr' => true, 'has_physical_plate' => true, 'created_by' => $staff->id,
        ]);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        Storage::fake($disk);
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT, VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $type) {
            $path = "imported/{$record->id}/{$type}.pdf";
            Storage::disk($disk)->put($path, '%PDF-1.4 imported');
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => $disk, 'path' => $path,
                'original_name' => "{$type}.pdf", 'mime_type' => 'application/pdf', 'size' => 120, 'uploaded_by' => $staff->id,
            ]);
        }

        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $transmittal = $txWorkflow->create($staff, [$record->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);

        // Submitting without a document produces a `document` error that must NOT be hijacked by imported-registration modal
        $response = $this->actingAs($staff)
            ->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag(['document' => ['The document field is required.']]))])
            ->get(route('lto.show', [$record, 'section' => 'transmittal', 'transmittal_id' => $transmittal->id]))
            ->assertOk();

        $xpath = $this->xpath($response->getContent());
        $this->assertSame(0, $xpath->query('//script[@id="rfp-registration-initial-errors"]')->length);
        $this->assertGreaterThan(0, $xpath->query('//section[@id="section-transmittal"]//*[contains(normalize-space(.), "The document field is required.")]')->length);

        $lifecycle = $xpath->query('//*[@data-unified-show-page]//aside[@data-processing-lifecycle][not(ancestor::*[@data-show-section])]');
        $this->assertCount(1, $lifecycle);
        $this->assertStringContainsString('Imported as Registered', $lifecycle->item(0)->textContent);
        $this->assertCount(1, $xpath->query('//*[self::h2 or self::h3][normalize-space(.)="Processing Lifecycle"]'));
    }

    public function test_unified_show_removes_top_nav_minimizes_rfp_identities_by_default_and_hides_embedded_included_vehicles_table(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $record1 = LtoRecord::create([
            'cs_no' => 'VIEWALL01', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Primary Vehicle Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Processing', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $record2 = LtoRecord::create([
            'cs_no' => 'VIEWALL02', 'brand' => 'HONDA', 'model' => 'BRV', 'customer' => 'Sibling Vehicle Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Processing', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-VIEWALL-1', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'request_series_code' => 'HON NCR 12 001 26',
            'status' => 'Processing', 'total_amount' => 3000, 'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create(['payment_request_id' => $rfp->id, 'lto_record_id' => $record1->id, 'amount' => 1500]);
        PaymentRequestItem::create(['payment_request_id' => $rfp->id, 'lto_record_id' => $record2->id, 'amount' => 1500]);

        // Unified view (/lto/{id}?section=request#section-request)
        $unifiedHtml = $this->actingAs($staff)
            ->get(route('lto.show', [$record1, 'section' => 'request']))
            ->assertOk()
            ->getContent();
        $unifiedXpath = $this->xpath($unifiedHtml);

        // 1. Top nav bar (.unified-show-nav) is removed
        $this->assertSame(0, $unifiedXpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " unified-show-nav ")]')->length);

        // 2. Toggle-all identities button starts minimized (aria-expanded="false") and BOTH RFP vehicles remain present & minimized
        $this->assertSame(1, $unifiedXpath->query('//section[@id="section-request"]//button[@id="rfp-toggle-all-identities-btn" and @aria-expanded="false"]')->length);
        $this->assertSame(2, $unifiedXpath->query('//section[@id="section-request"]//article[contains(concat(" ", normalize-space(@class), " "), " rfp-registration-vehicle ") and contains(concat(" ", normalize-space(@class), " "), " is-minimized ")]')->length);
        $this->assertStringContainsString('VIEWALL02', $unifiedHtml);

        // 3. OR/CR, Physical Plate, and Original CR controls stay displayed inside #section-request
        $this->assertGreaterThanOrEqual(4, $unifiedXpath->query('//section[@id="section-request"]//div[@data-registration-drop-zone]')->length);
        $this->assertSame(2, $unifiedXpath->query('//section[@id="section-request"]//*[@data-physical-plate-container]')->length);
        $this->assertSame(2, $unifiedXpath->query('//section[@id="section-request"]//*[@data-original-cr-panel]')->length);

        // 4. Redundant "Included vehicles" table (.rfp-section.rfp-vehicle-details) is removed in embedded unified view
        $this->assertSame(0, $unifiedXpath->query('//section[@id="section-request"]//*[@data-rfp-included-vehicles]')->length);

        // Standalone Payment Request view (/rfp/{id}) still starts expanded and keeps the Included vehicles table
        $standaloneXpath = $this->xpath($this->actingAs($staff)->get(route('rfp.show', $rfp))->assertOk()->getContent());
        $this->assertSame(1, $standaloneXpath->query('//button[@id="rfp-toggle-all-identities-btn" and @aria-expanded="true"]')->length);
        $this->assertSame(0, $standaloneXpath->query('//article[contains(concat(" ", normalize-space(@class), " "), " is-minimized ")]')->length);
        $this->assertSame(1, $standaloneXpath->query('//*[@data-rfp-included-vehicles]')->length);
    }

    public function test_unified_show_has_single_sticky_correlated_processing_lifecycle_without_duplicate_timelines(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'region' => 'NCR']);

        $record = LtoRecord::create([
            'cs_no' => 'CORRELATE1', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Correlated Lifecycle Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_physical_plate' => true, 'has_original_cr' => true,
            'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
            'short_payment_amount' => 450, 'short_payment_status' => 'Paid',
            'created_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CORR-01', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'request_series_code' => 'HON NCR 12 101 26',
            'status' => 'Registered', 'total_amount' => 1500, 'requested_by' => $staff->id, 'closed_at' => now(),
        ]);
        $item = PaymentRequestItem::create([
            'payment_request_id' => $rfp->id, 'lto_record_id' => $record->id, 'amount' => 1500,
            'has_physical_plate' => true, 'has_original_cr' => true,
            'registration_verified_at' => now(), 'registration_verified_by' => $staff->id,
        ]);
        $disk = (string) config('registration-documents.disk', 'registration_documents');
        Storage::fake($disk);
        foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
            $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
            Storage::disk($disk)->put($path, '%PDF-1.4 test');
            VehicleRegistrationDocument::create([
                'payment_request_item_id' => $item->id, 'document_type' => $type, 'disk' => $disk,
                'path' => $path, 'original_name' => $name, 'mime_type' => 'application/pdf', 'size' => 12,
                'uploaded_by' => $staff->id,
            ]);
        }
        $shortRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CORR-SP1', 'request_type' => LtoRequestWorkflow::SHORT_PAYMENT,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'request_series_code' => 'HON NCR 12 SP1 26',
            'source_rfp_id' => $rfp->id, 'status' => 'Paid',
            'total_amount' => 450, 'requested_by' => $staff->id,
        ]);
        PaymentRequestItem::create([
            'payment_request_id' => $shortRfp->id, 'lto_record_id' => $record->id, 'amount' => 450,
            'short_type' => 'Fees & Penalties', 'item_description' => 'Penalty fee',
        ]);
        // RFP-level transfer (payment_request_id set, lto_record_id null) must still correlate into both #section-transfer and Processing Lifecycle
        $transfer = AreaTransferRequest::create([
            'payment_request_id' => $rfp->id, 'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $staff->id,
            'assigned_to' => $staff->id, 'responded_at' => now(),
        ]);
        $txWorkflow = app(CustomerTransmittalWorkflow::class);
        $transmittal = $txWorkflow->create($staff, [$record->id], 'cash', 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);

        $sectionLabels = [
            'vehicle' => 'Vehicle Details',
            'request' => 'Payment Request',
            'transfer' => 'Area Transfer',
            'transmittal' => 'Transmittals',
        ];

        $this->actingAs($staff);
        foreach ($sectionLabels as $section => $label) {
            $html = $this->get(route('lto.show', [
                'record' => $record,
                'section' => $section,
                'rfp_id' => $rfp->id,
                'transfer_id' => $transfer->id,
                'transmittal_id' => $transmittal->id,
            ]))->assertOk()->getContent();
            $xpath = $this->xpath($html);

            // Exactly ONE timeline guide card and ONE Processing Lifecycle sidebar on the entire unified page
            $this->assertSame(1, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " rfp-timeline-guide-card ")]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-unified-show-page]//aside[@data-processing-lifecycle][not(ancestor::*[@data-show-section])]')->length);
            $this->assertSame(1, $xpath->query('//*[@data-unified-show-page]/div[contains(concat(" ", normalize-space(@class), " "), " vehicle-main-column ")]/following-sibling::aside[@data-processing-lifecycle]')->length);
            $this->assertSame(0, $xpath->query('//section[@data-show-section]//*[@id="transferTimelineTitle"]')->length);
            $this->assertSame(0, $xpath->query('//section[@data-show-section]//*[contains(concat(" ", normalize-space(@class), " "), " rfp-timeline-guide-card ")]')->length);

            // Related Records button is completely removed
            $this->assertSame(0, $xpath->query('//*[@data-related-records]')->length);
            $this->assertStringNotContainsString('Related Records', $html);

            // Section kicker badges and clickable lifecycle section links are removed; scroll correlation remains via data-lifecycle-section
            $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " unified-show-section-kicker ")]')->length);
            $this->assertSame(0, $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " lifecycle-section-link ")]')->length);
            $this->assertSame(0, $xpath->query('//*[@data-lifecycle-jump]')->length);
            $this->assertSame(0, $xpath->query('//*[@data-lifecycle-active-section]')->length);

            // Every section (vehicle, request, transfer, transmittal) is represented in the correlated lifecycle
            foreach (array_keys($sectionLabels) as $stepSection) {
                $this->assertGreaterThan(0, $xpath->query('//aside[@data-processing-lifecycle]//*[@data-lifecycle-section="'.$stepSection.'"]')->length);
            }

            // Transfer & transmittal links inside Processing Lifecycle jump directly to the embedded sections on the same unified page
            $this->assertGreaterThan(0, $xpath->query('//aside[@data-processing-lifecycle]//a[@href="#section-transfer" and contains(normalize-space(.), "View transfer")]')->length);
            $this->assertSame(1, $xpath->query('//aside[@data-processing-lifecycle]//*[@data-timeline-transmittal-form]//a[@href="#section-transmittal" and normalize-space(.)="'.$transmittal->reference().'"]')->length);

            // Short payment sub-steps render inside the unified Processing Lifecycle
            $this->assertGreaterThan(0, $xpath->query('//aside[@data-processing-lifecycle]//*[contains(normalize-space(.), "Short Payment: '.$shortRfp->request_series_code.'")]')->length);
        }

        // Admin retains Undo Last Transfer Step inside embedded #section-transfer even though duplicate transfer timeline sidebar is hidden
        $adminXpath = $this->xpath($this->actingAs($admin)->get(route('lto.show', [
            'record' => $record, 'section' => 'transfer', 'transfer_id' => $transfer->id,
        ]))->assertOk()->getContent());
        $this->assertSame(0, $adminXpath->query('//section[@id="section-transfer"]//*[@id="transferTimelineTitle"]')->length);
        $this->assertSame(1, $adminXpath->query('//section[@id="section-transfer"]//button[normalize-space(.)="Undo Last Transfer Step"]')->length);

        // Standalone show pages also have no Related Records button, and standalone transfer show keeps its timeline on the right
        foreach ([
            route('rfp.show', $rfp),
            route('transfers.show', $transfer),
            route('customer-transmittals.show', $transmittal),
        ] as $standaloneUrl) {
            $standaloneHtml = $this->actingAs($staff)->get($standaloneUrl)->assertOk()->getContent();
            $standaloneXpath = $this->xpath($standaloneHtml);
            $this->assertSame(0, $standaloneXpath->query('//*[@data-related-records]')->length, $standaloneUrl);
            $this->assertStringNotContainsString('Related Records', $standaloneHtml, $standaloneUrl);
        }

        $standaloneTransferXpath = $this->xpath($this->actingAs($staff)->get(route('transfers.show', $transfer))->assertOk()->getContent());
        $this->assertSame(1, $standaloneTransferXpath->query('//*[@id="transferTimelineTitle"]')->length);
        $this->assertSame(1, $standaloneTransferXpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " vehicle-main-column ")]/following-sibling::aside//h2[@id="transferTimelineTitle"]')->length);

        $this->assertFileDoesNotExist(resource_path('views/components/related-records.blade.php'));
        $this->assertFileDoesNotExist(app_path('Services/RelatedRecordLinks.php'));
    }
}
