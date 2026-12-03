<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\CustomerTransmittal;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Services\CustomerTransmittalWorkflow;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TableRowsNoActionButtonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake((string) config('registration-documents.disk', 'registration_documents'));
        RfpRates::ensureModelFeeReferences();
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    public function test_fees_table_rows_are_clickable_for_editors_and_contain_no_row_buttons(): void
    {
        $ltoAdmin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);

        $adminHtml = $this->actingAs($ltoAdmin)->get(route('fees.index'))->assertOk()->getContent();
        $adminXpath = $this->xpath($adminHtml);

        $this->assertSame(0, $adminXpath->query('//table[@data-table-key="model-fee-references"]//tbody//button')->length);
        $this->assertSame(0, $adminXpath->query('//table[@data-table-key="model-fee-references"]//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action")]')->length);

        $rows = $adminXpath->query('//table[@data-table-key="model-fee-references"]//tbody//tr[@data-preset-row]');
        $this->assertGreaterThan(0, $rows->length);
        foreach ($rows as $row) {
            $this->assertSame('openEditFeeModalFromRow(this)', $row->getAttribute('onclick'));
            $this->assertSame('0', $row->getAttribute('tabindex'));
            $this->assertSame('button', $row->getAttribute('role'));
            $this->assertStringStartsWith('Edit fees for ', $row->getAttribute('aria-label'));
        }
    }

    public function test_lto_transfers_and_transmittals_tables_have_no_row_action_or_dropdown_buttons_while_keeping_document_pills(): void
    {
        $itAdmin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'NCR']);
        $cebuSupervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active', 'region' => 'CEBU']);
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI']);
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'status' => 'active', 'region' => User::CNC_LUZON]);

        $disk = (string) config('registration-documents.disk', 'registration_documents');

        // Cash registered + transmitted vehicle
        $cashRecord = LtoRecord::create([
            'cs_no' => 'NOROWBTN01', 'brand' => 'HONDA', 'model' => 'CITY', 'customer' => 'Cash Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'transmittal_type' => 'Cash', 'outstanding_balance' => 0,
            'has_physical_plate' => true, 'has_original_cr' => true,
            'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ]);

        // Financing registered + transmitted to CNC
        $finRecord = LtoRecord::create([
            'cs_no' => 'NOROWBTN02', 'brand' => 'HONDA', 'model' => 'CIVIC', 'customer' => 'Financing Customer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'transmittal_type' => 'Financing', 'outstanding_balance' => 300000, 'financing_company' => 'BDO',
            'has_physical_plate' => true, 'has_original_cr' => true,
            'original_cr_confirmed_at' => now(), 'original_cr_confirmed_by' => $staff->id,
            'created_by' => $staff->id,
        ]);

        foreach ([$cashRecord, $finRecord] as $idx => $rec) {
            $rfp = PaymentRequest::create([
                'rfp_number' => 'RFP-NOBTN-'.$idx, 'request_type' => LtoRequestWorkflow::REGISTRATION,
                'brand' => 'HONDA', 'from_region' => 'NCR', 'request_series_code' => 'HON NCR 12 '.(700 + $idx).' 26',
                'status' => 'Registered', 'requested_by' => $staff->id, 'closed_at' => now(),
            ]);
            $item = PaymentRequestItem::create([
                'payment_request_id' => $rfp->id, 'lto_record_id' => $rec->id, 'amount' => 1500,
                'has_physical_plate' => true, 'has_original_cr' => true,
                'registration_verified_at' => now(), 'registration_verified_by' => $staff->id,
            ]);
            foreach ([VehicleRegistrationDocument::OFFICIAL_RECEIPT => 'or.pdf', VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION => 'cr.pdf'] as $type => $name) {
                $path = "registration-documents/{$rfp->id}/{$item->id}/{$name}";
                Storage::disk($disk)->put($path, '%PDF-1.4 test');
                VehicleRegistrationDocument::create([
                    'payment_request_item_id' => $item->id, 'document_type' => $type, 'disk' => $disk,
                    'path' => $path, 'original_name' => $name, 'mime_type' => 'application/pdf', 'size' => 12,
                    'uploaded_by' => $staff->id,
                ]);
            }
        }

        $workflow = app(CustomerTransmittalWorkflow::class);
        $cashForm = $workflow->create($staff, [$cashRecord->id], CustomerTransmittal::TYPE_CASH, 'Dealer Rep', $staff->name, [
            'destination' => 'dealer', 'original_cr' => true, 'physical_plate' => true,
        ]);
        $workflow->upload($cashForm, $staff, UploadedFile::fake()->createWithContent('cash-signed.pdf', '%PDF-1.4 signed'));

        $cncForm = $workflow->create($staff, [$finRecord->id], CustomerTransmittal::TYPE_FINANCING, 'CNC Rep', $staff->name);
        $workflow->upload($cncForm, $staff, UploadedFile::fake()->createWithContent('cnc-signed.pdf', '%PDF-1.4 signed'));

        // Transfers: awaiting approval, accepted, and rejected
        $pendingRecord = LtoRecord::create([
            'cs_no' => 'TRPEND01', 'brand' => 'HONDA', 'model' => 'BRV', 'customer' => 'Pending Transfer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU',
            'created_by' => $staff->id,
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $pendingRecord->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL, 'requested_by' => $staff->id,
        ]);

        $acceptedRecord = LtoRecord::create([
            'cs_no' => 'TRACCP02', 'brand' => 'HONDA', 'model' => 'HRV', 'customer' => 'Accepted Transfer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Registered', 'yana_status' => 'Registered',
            'has_physical_plate' => true, 'created_by' => $staff->id,
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $acceptedRecord->id, 'from_area' => 'CEBU', 'to_area' => 'NCR',
            'status' => AreaTransferRequest::STATUS_ACCEPTED, 'requested_by' => $cebuSupervisor->id,
            'assigned_to' => $staff->id, 'responded_at' => now(),
        ]);

        $rejectedRecord = LtoRecord::create([
            'cs_no' => 'TRREJ03', 'brand' => 'HONDA', 'model' => 'CRV', 'customer' => 'Rejected Transfer',
            'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'transfer_status' => AreaTransferRequest::STATUS_REJECTED, 'transfer_from_area' => 'NCR', 'transfer_to_area' => 'CEBU',
            'created_by' => $staff->id,
        ]);
        AreaTransferRequest::create([
            'lto_record_id' => $rejectedRecord->id, 'from_area' => 'NCR', 'to_area' => 'CEBU',
            'status' => AreaTransferRequest::STATUS_REJECTED, 'requested_by' => $staff->id,
            'response_notes' => 'Missing endorsement', 'responded_at' => now(),
        ]);

        // 1. LTO Index (IT Admin, Staff, Supervisor, Dealer, CNC)
        foreach ([$itAdmin, $staff, $supervisor, $dealer, $cnc] as $actor) {
            $xpath = $this->xpath($this->actingAs($actor)->get(route('lto.index'))->assertOk()->getContent());
            $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//tr//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action") or contains(@class,"unified-row-actions")]')->length, "LTO index row actions for {$actor->role}");
            // Only preserved document-link buttons are allowed inside tbody
            $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//button[not(contains(@class,"unified-document-link"))]')->length, "LTO index non-document button for {$actor->role}");
            $this->assertGreaterThan(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//td[@data-vehicle-documents]//*[contains(@class,"unified-document-link")]')->length, "LTO index document pills missing for {$actor->role}");
        }

        // 2. Transfers Index (IT Admin, Staff, Supervisor, Destination Supervisor)
        foreach ([$itAdmin, $staff, $supervisor, $cebuSupervisor] as $actor) {
            $xpath = $this->xpath($this->actingAs($actor)->get(route('transfers.index'))->assertOk()->getContent());
            $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//button')->length, "Transfers index button found for {$actor->role}");
            $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action") or contains(@class,"unified-row-actions") or contains(@class,"transfer-retry-action")]')->length, "Transfers index action found for {$actor->role}");
            $this->assertGreaterThan(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//tr[@data-row-href]')->length, "Transfers index clickable rows missing for {$actor->role}");
        }

        // 3. Transmittals Index (Units and Forms views across IT Admin, Staff, Supervisor, Dealer, CNC)
        foreach ([$itAdmin, $staff, $supervisor, $dealer, $cnc] as $actor) {
            foreach (['units' => [], 'forms' => ['view' => 'forms']] as $mode => $params) {
                $xpath = $this->xpath($this->actingAs($actor)->get(route('customer-transmittals.index', $params))->assertOk()->getContent());
                $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//*[contains(@class,"unified-row-dropdown") or contains(@class,"unified-icon-action") or contains(@class,"unified-row-actions") or @data-transmittal-dropdown]')->length, "Transmittals ({$mode}) row actions for {$actor->role}");
                $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]//tbody//button[not(contains(@class,"unified-document-link"))]')->length, "Transmittals ({$mode}) non-document button for {$actor->role}");
            }
        }
    }
}
