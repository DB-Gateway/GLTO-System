<?php

namespace Tests\Feature;

use App\Models\CustomerTransmittal;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VehicleRegistrationDocument;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class LtoExportOrCrPlateTest extends TestCase
{
    use RefreshDatabase;

    public function test_yana_export_action_keeps_registration_document_statuses_on_the_table(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        // Vehicle 1: No documents, no physical plate
        $v1 = $this->createRecord($staff, 'CS-NONE-01', false);

        // Vehicle 2: Imported OR uploaded, no CR, no physical plate
        $v2 = $this->createRecord($staff, 'CS-OR-02', false);
        $v2->importedRegistrationDocuments()->create([
            'document_type' => ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'local',
            'path' => 'exports/or.pdf',
            'original_name' => 'or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
        ]);

        // Vehicle 3: Payment request with CR uploaded, physical plate confirmed
        $v3 = $this->createRecord($staff, 'CS-CR-03', true);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-TEST-001',
            'request_type' => 'LTO Registration Fees',
            'status' => 'Processing',
            'brand' => 'HONDA',
            'from_region' => 'NCR',
            'requested_by' => $staff->id,
            'total_amount' => 500,
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $v3->id,
            'item_description' => 'Registration Fee',
            'amount' => 500,
            'has_physical_plate' => true,
        ]);
        $item->registrationDocuments()->create([
            'document_type' => VehicleRegistrationDocument::CERTIFICATE_OF_REGISTRATION,
            'disk' => 'local',
            'path' => 'exports/cr.pdf',
            'original_name' => 'cr.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
        ]);

        // Vehicle 4: Imported with both OR and CR, physical plate confirmed
        $v4 = $this->createRecord($staff, 'CS-BOTH-04', true);
        foreach ([ImportedRegistrationDocument::OFFICIAL_RECEIPT, ImportedRegistrationDocument::CERTIFICATE_OF_REGISTRATION] as $docType) {
            $v4->importedRegistrationDocuments()->create([
                'document_type' => $docType,
                'disk' => 'local',
                'path' => "exports/{$docType}.pdf",
                'original_name' => "{$docType}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 1024,
                'uploaded_by' => $staff->id,
            ]);
        }

        $response = $this->actingAs($staff)->get(route('lto.index', [
            'per_page' => 50,
            'sort_by' => 'id',
            'sort_order' => 'asc',
        ]))->assertOk();

        $xpath = $this->xpath($response);

        $this->assertSame(1, $xpath->query('//a[starts-with(@href,"'.route('lto.export').'") and @data-loading-skip]')->length);
        $this->assertSame(0, $xpath->query('//button[@data-export-table]')->length);
        $this->assertSame(0, $xpath->query('//table[@id="unifiedProcessingTable"]/@data-export-or-label | //table[@id="unifiedProcessingTable"]/@data-export-cr-label | //table[@id="unifiedProcessingTable"]/@data-export-physical-plate-label | //table[@id="unifiedProcessingTable"]/@data-export-current-status-label')->length);

        // Verify Status Uploaded header is ignored on export
        $this->assertSame(1, $xpath->query('//table[@id="unifiedProcessingTable"]/thead/tr/th[@data-sort-field="yana_status"][@data-export-ignore]')->length);

        // Verify row 1 attributes
        $r1 = '//tr[@data-record-id="'.$v1->id.'"]';
        $this->assertSame('No', $xpath->evaluate('string('.$r1.'/@data-export-or)'));
        $this->assertSame('No', $xpath->evaluate('string('.$r1.'/@data-export-cr)'));
        $this->assertSame('No', $xpath->evaluate('string('.$r1.'/@data-export-physical-plate)'));
        $this->assertSame(1, $xpath->query($r1.'/td[@data-vehicle-field="yana_status"][@data-export-ignore]')->length);
        $this->assertSame(4, $xpath->query($r1.'/td[@data-vehicle-documents and @data-export-ignore]//*[@data-document-available="false"]')->length);

        // Verify row 2 attributes
        $r2 = '//tr[@data-record-id="'.$v2->id.'"]';
        $this->assertSame('Yes', $xpath->evaluate('string('.$r2.'/@data-export-or)'));
        $this->assertSame('No', $xpath->evaluate('string('.$r2.'/@data-export-cr)'));
        $this->assertSame('No', $xpath->evaluate('string('.$r2.'/@data-export-physical-plate)'));
        $this->assertSame('OR', $xpath->evaluate('normalize-space('.$r2.'/td[@data-vehicle-documents]//*[@data-document-available="true"])'));

        // Verify row 3 attributes
        $r3 = '//tr[@data-record-id="'.$v3->id.'"]';
        $this->assertSame('No', $xpath->evaluate('string('.$r3.'/@data-export-or)'));
        $this->assertSame('Yes', $xpath->evaluate('string('.$r3.'/@data-export-cr)'));
        $this->assertSame('Yes', $xpath->evaluate('string('.$r3.'/@data-export-physical-plate)'));

        // Verify row 4 attributes
        $r4 = '//tr[@data-record-id="'.$v4->id.'"]';
        $this->assertSame('Yes', $xpath->evaluate('string('.$r4.'/@data-export-or)'));
        $this->assertSame('Yes', $xpath->evaluate('string('.$r4.'/@data-export-cr)'));
        $this->assertSame('Yes', $xpath->evaluate('string('.$r4.'/@data-export-physical-plate)'));

        // Simulate Table Export via POST /lto/export/table
        $tableRows = [
            ['CS NO', 'OR', 'CR', 'PHYSICAL PLATE', 'CURRENT STATUS'],
            [$v1->cs_no, 'No', 'No', 'No', 'RFP Registration'],
            [$v2->cs_no, 'Yes', 'No', 'No', 'RFP Registration'],
            [$v3->cs_no, 'No', 'Yes', 'Yes', 'On Going Registration'],
            [$v4->cs_no, 'Yes', 'Yes', 'Yes', 'Registration Completed'],
        ];

        $exportDownload = $this->post(route('lto.export.table'), ['rows' => $tableRows])->assertOk();
        $sheetRows = $this->spreadsheetRows($exportDownload->streamedContent());

        $this->assertSame('OR', $sheetRows[0][1]);
        $this->assertSame('CR', $sheetRows[0][2]);
        $this->assertSame('PHYSICAL PLATE', $sheetRows[0][3]);
        $this->assertSame('CURRENT STATUS', $sheetRows[0][4]);
        $this->assertNotContains('STATUS UPLOADED', $sheetRows[0]);

        $this->assertSame(['CS-NONE-01', 'No', 'No', 'No', 'RFP Registration'], $sheetRows[1]);
        $this->assertSame(['CS-OR-02', 'Yes', 'No', 'No', 'RFP Registration'], $sheetRows[2]);
        $this->assertSame(['CS-CR-03', 'No', 'Yes', 'Yes', 'On Going Registration'], $sheetRows[3]);
        $this->assertSame(['CS-BOTH-04', 'Yes', 'Yes', 'Yes', 'Registration Completed'], $sheetRows[4]);
    }

    public function test_full_lto_export_retains_only_yana_vehicle_information(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $v1 = $this->createRecord($staff, 'CS-EX-01', false);
        $v2 = $this->createRecord($staff, 'CS-EX-02', true);
        $v2->importedRegistrationDocuments()->create([
            'document_type' => ImportedRegistrationDocument::OFFICIAL_RECEIPT,
            'disk' => 'local',
            'path' => 'exports/or.pdf',
            'original_name' => 'or.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'uploaded_by' => $staff->id,
        ]);

        $exportResponse = $this->actingAs($staff)->get(route('lto.export', ['format' => 'xlsx']))->assertOk();
        $sheetRows = $this->spreadsheetRows($exportResponse->streamedContent());

        $headers = $sheetRows[0];
        $expectedHeaders = array_column(VehicleFields::exportDefinitions($staff), 'label');
        $this->assertSame($expectedHeaders, $headers);
        $this->assertCount(16, $headers);

        $chassisIndex = array_search('Chassis No.', $headers, true);
        $this->assertSame('Official Receipt', $headers[$chassisIndex + 1]);
        $this->assertSame('Certificate of Registration Copy', $headers[$chassisIndex + 2]);
        $this->assertSame('Certificate of Registration Original', $headers[$chassisIndex + 3]);
        $this->assertSame('Physical Plate', $headers[$chassisIndex + 4]);

        $csIndex = array_search('CS Number', $headers, true);
        $orIndex = $chassisIndex + 1;
        $crCopyIndex = $chassisIndex + 2;
        $crOrigIndex = $chassisIndex + 3;
        $plateIndex = $chassisIndex + 4;

        $row1 = collect(array_slice($sheetRows, 1))->firstWhere($csIndex, $v1->cs_no);
        $this->assertNotNull($row1);
        $this->assertSame('NO', $row1[$orIndex]);
        $this->assertSame('NO', $row1[$crCopyIndex]);
        $this->assertSame('NO', $row1[$crOrigIndex]);
        $this->assertSame('NO', $row1[$plateIndex]);

        $row2 = collect(array_slice($sheetRows, 1))->firstWhere($csIndex, $v2->cs_no);
        $this->assertNotNull($row2);
        $this->assertSame('YES', $row2[$orIndex]);
        $this->assertSame('NO', $row2[$crCopyIndex]);
        $this->assertSame('NO', $row2[$crOrigIndex]);
        $this->assertSame('YES', $row2[$plateIndex]);
    }

    public function test_dealer_receipt_statuses_remain_independent_from_yana_export(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);
        $expected = [
            'UNRECEIVED' => ['No', 'No', 'No'],
            'OR-ONLY' => ['Yes', 'No', 'No'],
            'CR-ONLY' => ['No', 'Yes', 'No'],
            'OR-CR' => ['Yes', 'Yes', 'No'],
            'ALL' => ['Yes', 'Yes', 'Yes'],
            'UNSAVED' => ['No', 'No', 'No'],
        ];
        $records = [];
        $this->actingAs($dealer);
        foreach ($expected as $key => $values) {
            $record = $this->createReceiptReadyRecord($staff, 'CS-DEALER-'.$key);
            $records[$key] = $record;
            if ($key === 'UNSAVED') {
                $record->update([
                    'dealer_received_or_at' => now(), 'dealer_received_cr_at' => now(), 'dealer_received_plate_at' => now(),
                    'dealer_receipt_saved_at' => null,
                ]);
            } elseif ($key !== 'UNRECEIVED') {
                $this->patch(route('lto.receipt-confirmation.update', $record), [
                    'received_or' => $values[0] === 'Yes', 'received_cr' => $values[1] === 'Yes', 'received_plate' => $values[2] === 'Yes',
                ])->assertSessionHasNoErrors()->assertRedirect();
            }
        }

        $table = $this->get(route('lto.index', ['per_page' => 50]))->assertOk();
        $xpath = $this->xpath($table);
        foreach ($records as $key => $record) {
            $this->assertSame($expected[$key], $this->tableDocumentStatuses($xpath, $record), $key);
        }
        $export = $this->get(route('lto.export'))->assertOk();
        $sheetRows = $this->spreadsheetRows($export->streamedContent());
        $expectedDealerHeaders = array_column(VehicleFields::exportDefinitions($dealer), 'label');
        $this->assertSame($expectedDealerHeaders, $sheetRows[0]);
        $this->assertCount(count($records) + 1, $sheetRows);

        $chassisIndex = array_search('Chassis No.', $sheetRows[0], true);
        $this->assertSame('Official Receipt', $sheetRows[0][$chassisIndex + 1]);
        $this->assertSame('Certificate of Registration Copy', $sheetRows[0][$chassisIndex + 2]);
        $this->assertSame('Certificate of Registration Original', $sheetRows[0][$chassisIndex + 3]);
        $this->assertSame('Physical Plate', $sheetRows[0][$chassisIndex + 4]);

        $this->post(route('lto.receipt-confirmation.undo', $records['OR-ONLY']), ['password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $afterUndo = $this->get(route('lto.index'))->assertOk();
        $this->assertSame(['No', 'No', 'No'], $this->tableDocumentStatuses($this->xpath($afterUndo), $records['OR-ONLY']));
        $staffTable = $this->actingAs($staff)->get(route('lto.index'))->assertOk();
        $this->assertSame(['Yes', 'Yes', 'Yes'], $this->tableDocumentStatuses($this->xpath($staffTable), $records['CR-ONLY']));
    }

    public function test_export_uses_the_transmittal_status_filter(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $transmitted = $this->createReceiptReadyRecord($staff, 'CS-TRANSMITTED');
        $this->createRecord($staff, 'CS-NOT-TRANSMITTED', true);

        $export = $this->actingAs($staff)->get(route('lto.export', ['transmittal_status' => 'transmitted']))->assertOk();
        $rows = $this->spreadsheetRows($export->streamedContent());
        $csIndex = array_search('CS Number', $rows[0], true);

        $this->assertSame([$transmitted->cs_no], array_column(array_slice($rows, 1), $csIndex));
    }

    public function test_dealer_export_transmitted_documents_and_outstanding_balance_conditions(): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => 'NCR', 'branch' => 'HONDA MAKATI',
        ]);

        $v1 = $this->createRecord($staff, 'CS-DEALER-01', true);
        $v1->update([
            'id' => 101,
            'branch' => 'HONDA MAKATI',
            'imported_closed_at' => now(),
            'has_original_cr' => true,
            'has_physical_plate' => true,
            'outstanding_balance' => 0.00,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $v1->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'local', 'path' => 'exports/v1-'.$type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $staff->id,
            ]);
        }

        // 2. OR + CR Copy + Plate, NO CR Original
        $v2 = $this->createRecord($staff, 'CS-DEALER-02', true);
        $v2->update([
            'id' => 102,
            'branch' => 'HONDA MAKATI',
            'imported_closed_at' => now(),
            'has_original_cr' => false,
            'has_physical_plate' => true,
            'outstanding_balance' => 150000.00,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $v2->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'local', 'path' => 'exports/v2-'.$type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $staff->id,
            ]);
        }

        // 3. OR + CR Copy + CR Original, NO Plate
        $v3 = $this->createRecord($staff, 'CS-DEALER-03', false);
        $v3->update([
            'id' => 103,
            'branch' => 'HONDA MAKATI',
            'imported_closed_at' => now(),
            'has_original_cr' => true,
            'has_physical_plate' => false,
            'outstanding_balance' => 0.00,
        ]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $v3->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'local', 'path' => 'exports/v3-'.$type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $staff->id,
            ]);
        }

        // 4. No documents at all
        $v4 = $this->createRecord($staff, 'CS-DEALER-04', false);
        $v4->update([
            'id' => 104,
            'branch' => 'HONDA MAKATI',
            'customer_transmittal_id' => null,
            'has_original_cr' => false,
            'has_physical_plate' => false,
            'outstanding_balance' => 0.00,
        ]);

        $export = $this->actingAs($dealer)->get(route('lto.export'))->assertOk();
        $rows = $this->spreadsheetRows($export->streamedContent());

        $headers = $rows[0];
        $this->assertSame(array_column(VehicleFields::exportDefinitions($staff), 'label'), $headers);
        $csIdx = array_search('CS Number', $headers, true);
        $chassisIdx = array_search('Chassis No.', $headers, true);
        $orIdx = $chassisIdx + 1;
        $crPhotoIdx = $chassisIdx + 2;
        $crOrigIdx = $chassisIdx + 3;
        $plateIdx = $chassisIdx + 4;

        // V1: OR, CR Copy, CR Original, Plate -> YES, YES, YES, YES
        $r1 = collect(array_slice($rows, 1))->firstWhere($csIdx, $v1->cs_no);
        $this->assertNotNull($r1);
        $this->assertSame('YES', $r1[$orIdx]);
        $this->assertSame('YES', $r1[$crPhotoIdx]);
        $this->assertSame('YES', $r1[$crOrigIdx]);
        $this->assertSame('YES', $r1[$plateIdx]);

        // V2: OR, CR Copy, no CR Original, Plate -> YES, YES, NO, YES
        $r2 = collect(array_slice($rows, 1))->firstWhere($csIdx, $v2->cs_no);
        $this->assertNotNull($r2);
        $this->assertSame('YES', $r2[$orIdx]);
        $this->assertSame('YES', $r2[$crPhotoIdx]);
        $this->assertSame('NO', $r2[$crOrigIdx]);
        $this->assertSame('YES', $r2[$plateIdx]);

        // V3: OR, CR Copy, CR Original, no Plate -> YES, YES, YES, NO
        $r3 = collect(array_slice($rows, 1))->firstWhere($csIdx, $v3->cs_no);
        $this->assertNotNull($r3);
        $this->assertSame('YES', $r3[$orIdx]);
        $this->assertSame('YES', $r3[$crPhotoIdx]);
        $this->assertSame('YES', $r3[$crOrigIdx]);
        $this->assertSame('NO', $r3[$plateIdx]);

        // V4: None -> NO, NO, NO, NO
        $r4 = collect(array_slice($rows, 1))->firstWhere($csIdx, $v4->cs_no);
        $this->assertNotNull($r4);
        $this->assertSame('NO', $r4[$orIdx]);
        $this->assertSame('NO', $r4[$crPhotoIdx]);
        $this->assertSame('NO', $r4[$crOrigIdx]);
        $this->assertSame('NO', $r4[$plateIdx]);
    }

    private function createReceiptReadyRecord(User $user, string $csNo): LtoRecord
    {
        $record = $this->createRecord($user, $csNo, true);
        $transmittal = CustomerTransmittal::create([
            'type' => 'cash', 'status' => 'Transmitted', 'prepared_by' => $user->id,
            'prepared_by_name' => $user->name, 'records_count' => 1, 'vehicles' => [],
            'disk' => 'local', 'path' => 'exports/signed-transmittal-'.$csNo.'.pdf', 'transmitted_at' => now(),
        ]);
        $record->update(['status' => 'Registered', 'yana_status' => 'Registered', 'imported_closed_at' => now(),
            'has_original_cr' => true, 'customer_transmittal_id' => $transmittal->id]);
        foreach (ImportedRegistrationDocument::TYPES as $type => $label) {
            $record->importedRegistrationDocuments()->create([
                'document_type' => $type, 'disk' => 'local', 'path' => 'exports/'.$type.'.pdf',
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'uploaded_by' => $user->id,
            ]);
        }

        return $record;
    }

    private function tableDocumentStatuses(DOMXPath $xpath, LtoRecord $record): array
    {
        $row = '//tr[@data-record-id="'.$record->id.'"]';
        $this->assertSame(1, $xpath->query($row)->length);

        return array_map(fn ($field) => $xpath->evaluate('string('.$row.'/@data-export-'.$field.')'), ['or', 'cr', 'physical-plate']);
    }

    private function createRecord(User $user, string $csNo, bool $hasPlate): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY',
            'color' => 'White', 'release_date' => '2026-10-01', 'cs_no' => $csNo,
            'engine_no' => 'ENG-'.$csNo, 'chassis_no' => 'CHAS-'.$csNo, 'customer' => 'CUSTOMER '.$csNo,
            'mv_file_no' => 'MV-'.$csNo, 'plate_assignment' => 'ABC '.$csNo, 'address' => 'Sample Address',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'has_physical_plate' => $hasPlate, 'created_by' => $user->id,
        ]);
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

    private function spreadsheetRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        try {
            file_put_contents($path, $content);
            $book = IOFactory::load($path);
            try {
                return $book->getActiveSheet()->toArray();
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            @unlink($path);
        }
    }
}
