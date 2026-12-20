<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LtoDocumentsColumnTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = 'lto_docs_col_'.Str::lower(Str::random(10));
        config(['registration-documents.disk' => $this->disk]);
        Storage::fake($this->disk);
    }

    public function test_cnc_lto_and_dealer_users_see_interactive_documents_column_beside_cs_no_without_availability_labels(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $supervisor = $this->user(User::ROLE_LTO_SUPERVISOR);
        $ltoAdmin = $this->user(User::ROLE_LTO_ADMIN);
        $dealer = $this->user(User::ROLE_DEALERS);
        $cnc = $this->user(User::ROLE_CNC);

        // Vehicle 1: RFP registration with OR uploaded, CR missing, Original CR confirmed, Physical Plate unconfirmed.
        $rfpVehicle = $this->record($staff, 'DOC-RFP-01', [
            'status' => 'Processing',
            'yana_status' => 'Processing',
            'has_original_cr' => true,
            'has_physical_plate' => false,
            'transmittal_type' => 'Financing',
            'financing_company' => 'BDO',
            'outstanding_balance' => 250000,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-DOCS-01',
            'request_series_code' => 'Hon NCR 11 401 26',
            'request_type' => 'LTO Registration Fees',
            'status' => 'Processing',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_by' => $staff->id,
            'total_amount' => 1000,
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $rfpVehicle->id,
            'item_description' => 'Registration fee',
            'amount' => 1000,
        ]);
        Storage::disk($this->disk)->put('rfp/or.pdf', '%PDF-1.4 OR');
        $orDoc = $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => $this->disk,
            'path' => 'rfp/or.pdf',
            'original_name' => 'or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 11,
            'uploaded_by' => $staff->id,
        ]);

        // Vehicle 2: Imported closed cash vehicle transmitted to dealer with OR + CR + Original CR + Physical Plate.
        $transmittal = CustomerTransmittal::create([
            'type' => 'cash',
            'status' => 'Transmitted',
            'prepared_by' => $staff->id,
            'prepared_by_name' => $staff->name,
            'records_count' => 1,
            'vehicles' => [],
            'disk' => $this->disk,
            'path' => 'transmittals/signed.pdf',
            'transmitted_at' => now(),
        ]);
        $importedVehicle = $this->record($staff, 'DOC-IMP-02', [
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'outstanding_balance' => 250000,
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
            'has_original_cr' => true,
            'has_physical_plate' => true,
            'customer_transmittal_id' => $transmittal->id,
            'dealer_received_or_at' => now(),
            'dealer_received_cr_at' => now(),
            'dealer_received_plate_at' => now(),
        ]);
        foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
            $path = 'imported/'.$type.'.pdf';
            Storage::disk($this->disk)->put($path, '%PDF-1.4 '.$type);
            $importedVehicle->importedRegistrationDocuments()->create([
                'document_type' => $type,
                'disk' => $this->disk,
                'path' => $path,
                'original_name' => $type.'.pdf',
                'mime_type' => 'application/pdf',
                'size' => 16,
                'uploaded_by' => $staff->id,
            ]);
        }

        $roles = [
            [$staff, true],
            [$supervisor, true],
            [$ltoAdmin, false],
            [$dealer, false],
            [$cnc, false],
        ];

        foreach ($roles as [$actor, $canEditStatusDocs]) {
            $response = $this->actingAs($actor)->get(route('lto.index', ['per_page' => 50]))->assertOk();
            $xpath = $this->xpath($response);

            // Documents column sits immediately beside CS NO and is excluded from export.
            $this->assertSame(1, $xpath->query('//th[@data-sort-field="cs_no"]/following-sibling::th[1][@data-vehicle-documents and @data-export-ignore and normalize-space(.)="Documents"]')->length, $actor->role);
            $this->assertSame(1, $xpath->query('//*[@data-document-viewer="lto"]')->length, $actor->role);

            // Legacy availability label texts are removed from the table body.
            $tableBodyText = $xpath->evaluate('normalize-space(//table[@id="unifiedProcessingTable"]/tbody)');
            $this->assertStringNotContainsString('Not Available', $tableBodyText, $actor->role);
            $this->assertStringNotContainsString('Original CR Copy Available?', $tableBodyText, $actor->role);
            $this->assertStringNotContainsString('Physical Plate Available?', $tableBodyText, $actor->role);

            // Verify RFP vehicle row (OR uploaded, CR Copy missing, CR Original true, Physical Plate false for non-CNC; hidden for CNC).
            $rfpRow = '//tr[@id="lto-vehicle-row-'.$rfpVehicle->id.'"]';
            $rfpDocs = $rfpRow.'/td[@data-vehicle-field="cs_no"]/following-sibling::td[1][@data-vehicle-documents and @data-export-ignore]';
            $this->assertSame(1, $xpath->query($rfpDocs)->length, $actor->role);
            $expectedDocsText = $actor->isCNC() ? 'OR CR Copy CR Original' : 'OR CR Copy CR Original Physical Plate';
            $this->assertSame($expectedDocsText, $xpath->evaluate('normalize-space('.$rfpDocs.')'), $actor->role);

            $orLink = $xpath->query($rfpDocs.'//a[contains(@class,"lto-doc-preview-trigger") and @data-document-available="true" and @aria-haspopup="dialog" and normalize-space(.)="OR"]')->item(0);
            $this->assertNotNull($orLink, $actor->role);
            $this->assertSame(route('rfp.registration.preview', [$rfp, $item, $orDoc]), $orLink->getAttribute('href'), $actor->role);
            $this->get($orLink->getAttribute('href'))->assertOk();

            $crCopyBtn = $xpath->query($rfpDocs.'//button[@data-document-available="false" and @disabled and not(@data-document-notice) and not(@aria-haspopup) and normalize-space(.)="CR Copy"]')->item(0);
            $this->assertNotNull($crCopyBtn, $actor->role);

            $crOrigBtn = $xpath->query($rfpDocs.'//button[@data-document-available="true" and @aria-haspopup="dialog" and not(@disabled) and normalize-space(.)="CR Original"]')->item(0);
            $this->assertNotNull($crOrigBtn, $actor->role);
            if ($canEditStatusDocs) {
                $this->assertSame('true', $crOrigBtn->getAttribute('aria-checked'), $actor->role);
            }
            $this->assertSame($canEditStatusDocs, $crOrigBtn->hasAttribute('data-original-cr-edit'), $actor->role);
            $this->assertSame(! $canEditStatusDocs, $crOrigBtn->hasAttribute('data-document-notice'), $actor->role);

            $plateBtn = $xpath->query($rfpDocs.'//button[@data-document-available="false" and normalize-space(.)="Physical Plate"]')->item(0);
            if ($actor->isCNC()) {
                $this->assertNull($plateBtn, $actor->role);
                $this->assertSame(0, $xpath->query($rfpDocs.'//input[@data-physical-plate]')->length, $actor->role);
            } else {
                $this->assertNotNull($plateBtn, $actor->role);
                if ($canEditStatusDocs) {
                    $this->assertSame('false', $plateBtn->getAttribute('aria-checked'), $actor->role);
                }
                $this->assertSame($canEditStatusDocs, $plateBtn->hasAttribute('data-physical-plate-edit'), $actor->role);
                $this->assertSame(! $canEditStatusDocs, $plateBtn->hasAttribute('disabled'), $actor->role);
                $this->assertFalse($plateBtn->hasAttribute('data-document-notice'), $actor->role);
            }

            // Verify imported closed vehicle row (all 4 available for non-CNC; OR, CR Copy, CR Original only for CNC).
            $impRow = '//tr[@id="lto-vehicle-row-'.$importedVehicle->id.'"]';
            $impDocs = $impRow.'/td[@data-vehicle-field="cs_no"]/following-sibling::td[1][@data-vehicle-documents]';
            $this->assertSame($actor->isCNC() ? 3 : 4, $xpath->query($impDocs.'//*[@data-document-available="true"]')->length, $actor->role);
            $impCrOrigBtn = $xpath->query($impDocs.'//button[normalize-space(.)="CR Original"]')->item(0);
            $this->assertNotNull($impCrOrigBtn, $actor->role);
            if ($canEditStatusDocs) {
                $this->assertSame('true', $impCrOrigBtn->getAttribute('aria-checked'), $actor->role);
            }
            if (! $actor->isCNC()) {
                $impPlateBtn = $xpath->query($impDocs.'//button[normalize-space(.)="Physical Plate"]')->item(0);
                $this->assertNotNull($impPlateBtn, $actor->role);
                if ($canEditStatusDocs) {
                    $this->assertSame('true', $impPlateBtn->getAttribute('aria-checked'), $actor->role);
                }
            }
            foreach (['OR', 'CR Copy'] as $label) {
                $previewLink = $xpath->query($impDocs.'//a[contains(@class,"lto-doc-preview-trigger") and normalize-space(.)="'.$label.'"]')->item(0);
                $this->assertNotNull($previewLink, $actor->role.' '.$label);
                $this->get($previewLink->getAttribute('href'))->assertOk();
            }
            if ($actor->isDealers()) {
                $crLink = $xpath->query($impDocs.'//a[normalize-space(.)="CR Copy"]')->item(0);
                $this->assertStringContainsString('The dealer has received the CR.', $crLink->getAttribute('data-audit'));
            }
        }
    }

    public function test_imported_closed_vehicle_falls_back_to_rfp_registration_document_preview_when_imported_docs_absent(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $vehicle = $this->record($staff, 'DOC-HYBRID-03', [
            'status' => 'Registered',
            'yana_status' => 'Registered',
            'imported_closed_at' => now(),
            'imported_closed_by' => $staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-HYBRID-03',
            'request_type' => 'LTO Registration Fees',
            'status' => 'Registered',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_by' => $staff->id,
            'total_amount' => 1000,
        ]);
        $item = $rfp->items()->create(['lto_record_id' => $vehicle->id, 'amount' => 1000]);
        Storage::disk($this->disk)->put('rfp/hybrid-cr.pdf', '%PDF-1.4 CR');
        $crDoc = $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
            'disk' => $this->disk,
            'path' => 'rfp/hybrid-cr.pdf',
            'original_name' => 'hybrid-cr.pdf',
            'mime_type' => 'application/pdf',
            'size' => 11,
            'uploaded_by' => $staff->id,
        ]);

        $xpath = $this->xpath($this->actingAs($staff)->get(route('lto.index'))->assertOk());
        $docs = '//tr[@id="lto-vehicle-row-'.$vehicle->id.'"]/td[@data-vehicle-documents]';
        $crLink = $xpath->query($docs.'//a[contains(@class,"lto-doc-preview-trigger") and @data-document-available="true" and normalize-space(.)="CR Copy"]')->item(0);
        $this->assertNotNull($crLink);
        $this->assertSame(route('rfp.registration.preview', [$rfp, $item, $crDoc]), $crLink->getAttribute('href'));
        $this->get($crLink->getAttribute('href'))->assertOk();
    }

    public function test_cr_original_and_physical_plate_cannot_be_interacted_with_before_documents_are_uploaded(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $unrequested = $this->record($staff, 'DOC-LOCKED-04', [
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);

        $xpath = $this->xpath($this->actingAs($staff)->get(route('lto.index'))->assertOk());
        $docs = '//tr[@id="lto-vehicle-row-'.$unrequested->id.'"]/td[@data-vehicle-documents]';

        foreach (['CR Original', 'Physical Plate'] as $label) {
            $button = $xpath->query($docs.'//button[@data-document-available="false" and @disabled and not(@data-document-notice) and not(@data-update-url) and normalize-space(.)="'.$label.'"]')->item(0);
            $this->assertNotNull($button, $label);
        }
    }

    public function test_cnc_sees_standard_vehicle_statuses_without_physical_plate_in_lto_index(): void
    {
        $staff = $this->user(User::ROLE_LTO_STAFF);
        $cnc = $this->user(User::ROLE_CNC);

        $forRegistration = $this->record($staff, 'CNC-STAT-REG', [
            'status' => 'For Request',
            'yana_status' => 'For Request',
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);

        $forShortPayment = $this->record($staff, 'CNC-STAT-SP', [
            'status' => 'For Short Payment',
            'yana_status' => 'Processing',
            'short_payment_amount' => 500,
            'short_payment_status' => 'Processing',
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);

        $onGoing = $this->record($staff, 'CNC-STAT-ONGOING', [
            'status' => 'Processing',
            'yana_status' => 'Processing',
            'has_original_cr' => false,
            'has_physical_plate' => false,
        ]);
        $onGoingRfp = PaymentRequest::create([
            'rfp_number' => 'RFP-CNC-ONGOING',
            'request_series_code' => 'Hon NCR 11 402 26',
            'request_type' => 'LTO Registration Fees',
            'status' => 'Processing',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_by' => $staff->id,
            'total_amount' => 1000,
        ]);
        $onGoingRfp->items()->create([
            'lto_record_id' => $onGoing->id,
            'item_description' => 'Registration fee',
            'amount' => 1000,
        ]);

        $pendingTransmittal = $this->record($staff, 'CNC-STAT-PEND', [
            'status' => 'Processing',
            'yana_status' => 'Processing',
            'has_original_cr' => true,
            'has_physical_plate' => false,
        ]);

        $cncXpath = $this->xpath($this->actingAs($cnc)->get(route('lto.index', ['per_page' => 50]))->assertOk());
        $staffXpath = $this->xpath($this->actingAs($staff)->get(route('lto.index', ['per_page' => 50]))->assertOk());

        $expectedStatuses = [
            $forRegistration->id => 'For RFP Registration',
            $forShortPayment->id => 'For RFP Short Payment',
            $onGoing->id => 'On Going',
            $pendingTransmittal->id => 'Pending Transmittal (LTO)',
        ];

        foreach ($expectedStatuses as $recordId => $expectedBadge) {
            $badgeQuery = '//tr[@id="lto-vehicle-row-'.$recordId.'"]/@data-vehicle-display-status';
            $this->assertNotSame('', $cncXpath->evaluate('string('.$badgeQuery.')'), 'CNC status for '.$recordId);

            $docsQuery = '//tr[@id="lto-vehicle-row-'.$recordId.'"]/td[@data-vehicle-documents]';
            $this->assertSame('OR CR Copy CR Original', $cncXpath->evaluate('normalize-space('.$docsQuery.')'));
            $this->assertSame(0, $cncXpath->query($docsQuery.'//button[@data-physical-plate-edit]')->length);
        }
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'region' => $role === User::ROLE_CNC ? User::CNC_LUZON : 'NCR',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
        ]);
    }

    private function record(User $staff, string $csNo, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(array_replace([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY',
            'customer' => 'DOCUMENTS CUSTOMER',
            'cs_no' => $csNo,
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
            'mv_file_no' => 'MV-'.$csNo,
            'plate_assignment' => 'ABC123',
            'address' => '123 MAKATI AVENUE',
            'has_physical_plate' => false,
            'has_original_cr' => false,
            'outstanding_balance' => 10000,
        ], $overrides));
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
