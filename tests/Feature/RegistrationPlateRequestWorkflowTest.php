<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestItem;
use App\Models\User;
use App\Services\RegistrationDocumentAcceptance;
use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationPlateRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['registration-documents.disk' => 'registration_documents']);
        Storage::fake('registration_documents');
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS',
        ]);
        $this->actingAs($this->staff);
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')
            ->andReturnUsing(fn (string $path): string => explode("\n%TEST-TEXT\n", file_get_contents($path), 2)[1] ?? '');
    }

    #[DataProvider('recordModes')]
    public function test_special_plate_requests_match_all_characters_without_spaces_on_both_documents(bool $snapshotOnly): void
    {
        [$rfp, $item] = $this->registrationRequest('Special Plate Request', 'ABC 9876', $snapshotOnly);
        $snapshotBefore = $item->unit_snapshot;
        $url = route('rfp.registration.upload', [$rfp, $item]);

        $this->postJson($url, [
            ...$this->pair('A B C 9 8 7 6', 'ABC9876'), 'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true)->assertJsonMissingPath('mismatches');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame($snapshotBefore, $item->fresh()->unit_snapshot);
        $this->postJson($url, $this->pair('ABC9876', 'ABC 9876'))->assertOk()
            ->assertJsonPath('values.plate_assignment', 'ABC 9876');

        $this->assertSame('ABC 9876', $item->fresh()->unit_snapshot['plate_assignment']);
        if (! $snapshotOnly) {
            $this->assertSame('ABC 9876', $item->record->fresh()->plate_assignment);
        }
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertOk();
        $this->postJson(route('rfp.finish', $rfp), ['verified' => '1'])->assertOk();
        $this->assertSame('Finished', $rfp->fresh()->status);
    }

    #[DataProvider('endingRequests')]
    public function test_ending_requests_accept_different_prefixes_but_require_the_last_character(string $name, string $request, string $orPlate, string $crPlate): void
    {
        [$rfp, $item] = $this->registrationRequest($name, $request);
        $snapshotBefore = $item->unit_snapshot;
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair($orPlate, $crPlate), 'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true)->assertJsonMissingPath('mismatches');
        $this->assertSame($snapshotBefore, $item->fresh()->unit_snapshot);

        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), $this->pair($orPlate, $crPlate))->assertOk()
            ->assertJsonPath('values.plate_assignment', $crPlate);
        $this->assertSame($crPlate, $item->fresh()->unit_snapshot['plate_assignment']);
        $this->assertSame($crPlate, $item->record->fresh()->plate_assignment);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public static function endingRequests(): array
    {
        return [
            'regular chosen digit' => ['Regular Plate Request', '8', 'XYZ 1238', 'AAA 9998'],
            'zero digit' => ['Regular Plate Request', '0', 'XYZ 1230', 'AAA 9990'],
            'legacy regular full plate' => ['Regular Plate Request', 'ABC 1238', 'XYZ 9878', 'DEF 0008'],
            'legacy plate ending fee' => ['Plate Ending', 'ABC 1238', 'XYZ 9878', 'DEF 0008'],
        ];
    }

    #[DataProvider('documentTypes')]
    public function test_each_document_checks_requested_special_plate_and_requires_confirmation_for_a_difference(string $type): void
    {
        [$rfp, $item] = $this->registrationRequest('Special Plate Request', 'ABC 9876');
        $files = $this->pair('ABC 9876', 'ABC 9876');
        $files[$type] = $this->pdf($type, ['plate_assignment' => 'ABC 9877']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$files, 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true)
            ->assertJsonCount(1, 'mismatches')->assertJsonPath('mismatches.0.field', 'plate_assignment')
            ->assertJsonPath('mismatches.0.document_type', $type);

        $this->assertDatabaseEmpty('vehicle_registration_documents');
        $this->assertSame('Approved', $rfp->fresh()->status);
        $this->assertSame($this->vehicle()['plate_assignment'], $item->record->fresh()->plate_assignment);
    }

    #[DataProvider('documentTypes')]
    public function test_each_document_checks_the_final_character_instead_of_finding_the_digit_inside_the_plate(string $type): void
    {
        [$rfp, $item] = $this->registrationRequest('Regular Plate Request', '8');
        $files = $this->pair('XYZ 1238', 'ABC 9998');
        $files[$type] = $this->pdf($type, ['plate_assignment' => 'XYZ 1287']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$files, 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true)
            ->assertJsonCount(1, 'mismatches')->assertJsonPath('mismatches.0.document_type', $type);
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    public function test_no_plate_request_skips_plate_comparison_and_populates_uploaded_values(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $item->record->update(['mv_file_no' => null, 'plate_assignment' => null, 'address' => null]);
        $item->update(['unit_snapshot' => [...$item->unit_snapshot, 'mv_file_no' => null, 'plate_assignment' => null, 'address' => null]]);

        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair('XYZ 1234', 'XYZ 1234', ['mv_file_no' => '9988776655', 'address' => '77 UPLOADED ROAD, MAKATI CITY']),
            'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true);
        $this->assertNull($item->record->fresh()->mv_file_no);
        $this->assertNull($item->record->fresh()->plate_assignment);
        $this->assertNull($item->record->fresh()->address);
        $this->assertDatabaseEmpty('vehicle_registration_documents');

        $this->postJson(route('rfp.registration.upload', [$rfp, $item]),
            $this->pair('XYZ 1234', 'XYZ 1234', ['mv_file_no' => '9988776655', 'address' => '77 UPLOADED ROAD, MAKATI CITY'])
        )->assertOk()
            ->assertJsonPath('values.mv_file_no', '9988776655')
            ->assertJsonPath('values.plate_assignment', 'XYZ 1234')
            ->assertJsonPath('values.address', '77 UPLOADED ROAD, MAKATI CITY');

        $record = $item->record->fresh();
        $this->assertSame('9988776655', $record->mv_file_no);
        $this->assertSame('XYZ 1234', $record->plate_assignment);
        $this->assertSame('77 UPLOADED ROAD, MAKATI CITY', $record->address);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSeeText('9988776655')->assertSeeText('XYZ 1234')->assertSeeText('77 UPLOADED ROAD, MAKATI CITY');
        $this->get(route('lto.show', $record))->assertOk()->assertSeeText('9988776655')->assertSeeText('XYZ 1234')->assertSeeText('77 UPLOADED ROAD, MAKATI CITY');
    }

    public function test_accepted_requested_plate_difference_populates_uploaded_identity_and_keeps_request_hint(): void
    {
        [$rfp, $item] = $this->registrationRequest('Special Plate Request', 'ABC 9876');
        $url = route('rfp.registration.upload', [$rfp, $item]);
        $this->postJson($url, [
            ...$this->pair('ABC 9877', 'ABC 9876'), 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true)->assertJsonCount(1, 'mismatches');

        $this->postJson($url, [
            ...$this->pair('ABC 9877', 'ABC 9876'), 'mismatch_acknowledged' => '1',
        ])->assertOk()->assertJsonPath('values.plate_assignment', 'ABC 9876');
        $this->assertSame('ABC 9876', $item->fresh()->unit_snapshot['plate_assignment']);
        $this->assertSame('ABC 9876', $item->record->fresh()->plate_assignment);
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('data-accepted-mismatch="plate_assignment"', false);
        $this->get(route('lto.show', $item->record))->assertOk()->assertSee('data-accepted-mismatch="plate_assignment"', false);
        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertOk();
    }

    public function test_a_saved_requested_plate_is_sufficient_when_the_base_vehicle_plate_is_not_assigned_yet(): void
    {
        [$rfp, $item] = $this->registrationRequest('Special Plate Request', 'ABC 9876');
        $item->record->update(['plate_assignment' => null]);
        $snapshot = $item->unit_snapshot;
        $snapshot['plate_assignment'] = null;
        $item->update(['unit_snapshot' => $snapshot]);

        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair('ABC9876', 'ABC 9876'), 'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true);
        $this->assertNull($item->record->fresh()->plate_assignment);
        $this->assertSame($snapshot, $item->fresh()->unit_snapshot);
    }

    #[DataProvider('recordModes')]
    public function test_an_active_linked_plate_ending_request_is_used_only_for_its_vehicle(bool $snapshotOnly): void
    {
        [$rfp, $item] = $this->registrationRequest(snapshotOnly: $snapshotOnly);
        $this->linkedPlateEnding($rfp, $item, 'Paid', 'ABC 9878');
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair('XYZ 1238', 'DEF 0008'), 'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true);

        $other = $snapshotOnly ? null : LtoRecord::create([...$this->vehicle(), 'cs_no' => 'OTHER-UNIT', 'created_by' => $this->staff->id]);
        $otherItem = $rfp->items()->create([
            'lto_record_id' => $other?->id,
            'unit_snapshot' => [
                ...$this->vehicle(),
                'cs_no' => 'OTHER-UNIT',
                'additional_fees' => [['item_name' => 'Regular Plate Request', 'plate_number' => '9', 'amount' => 100]],
            ],
            'item_description' => 'Other vehicle registration', 'amount' => 1000,
        ]);
        $this->postJson(route('rfp.registration.upload', [$rfp, $otherItem]), [
            ...$this->pair('XYZ 1238', 'DEF 0008'), 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true)->assertJsonCount(2, 'mismatches');
        $this->assertDatabaseEmpty('vehicle_registration_documents');
    }

    #[DataProvider('inactiveRequestStatuses')]
    public function test_cancelled_or_rejected_linked_plate_requests_are_ignored(string $status): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->linkedPlateEnding($rfp, $item, $status, 'ABC 9878');
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair('XYZ 1239', 'DEF 0009'), 'validation_only' => '1',
        ])->assertOk()->assertJsonPath('validated', true);
    }

    public function test_changed_plate_request_invalidates_old_mismatch_acceptance_and_final_verification(): void
    {
        [$rfp, $item] = $this->registrationRequest('Special Plate Request', 'ABC 9876');
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair('ABC 9876', 'ABC 9876', ['color' => 'BLUE']), 'mismatch_acknowledged' => '1',
        ])->assertOk();
        $verification = app(RegistrationDocumentVerification::class);
        $acceptance = app(RegistrationDocumentAcceptance::class);
        $documents = $item->registrationDocuments()->get()->all();
        $this->assertTrue($acceptance->storedPairAcknowledged($documents, $verification->vehicleForItem($item->fresh())));

        $snapshot = $item->fresh()->unit_snapshot;
        $snapshot['additional_fees'][0]['plate_number'] = 'ABC 9877';
        $item->update(['unit_snapshot' => $snapshot]);
        $this->assertFalse($acceptance->storedPairAcknowledged($documents, $verification->vehicleForItem($item->fresh())));
        $this->postJson(route('rfp.registration.verify', [$rfp, $item]))->assertUnprocessable();
        $this->assertSame('ABC 9876', $item->record->fresh()->plate_assignment);
        $this->assertSame($this->vehicle()['color'], $item->record->fresh()->color);
        $this->assertDatabaseCount('vehicle_registration_documents', 2);
    }

    public function test_imported_replacements_check_the_record_plate_ending_request_in_both_documents(): void
    {
        $record = $this->importedVehicle();
        $record->update(['mv_file_no' => null, 'plate_assignment' => null, 'address' => null]);
        $url = route('lto.imported-registration.upload', $record);
        $this->postJson($url, [
            ...$this->pair('XYZ 1238', 'ABC 9998', ['mv_file_no' => '8877665544', 'address' => '88 IMPORTED AVE, MAKATI CITY']),
        ])->assertOk()
            ->assertJsonPath('values.mv_file_no', '8877665544')
            ->assertJsonPath('values.plate_assignment', 'ABC 9998')
            ->assertJsonPath('values.address', '88 IMPORTED AVE, MAKATI CITY');
        $paths = $record->importedRegistrationDocuments()->pluck('path')->all();

        $this->postJson($url, [
            'official_receipt' => $this->pdf('official_receipt', ['plate_assignment' => 'XYZ 1287']),
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true)
            ->assertJsonCount(1, 'mismatches')->assertJsonPath('mismatches.0.document_type', 'official_receipt');

        $this->assertSame($paths, $record->importedRegistrationDocuments()->pluck('path')->all());
        $fresh = $record->fresh();
        $this->assertSame('8877665544', $fresh->mv_file_no);
        $this->assertSame('ABC 9998', $fresh->plate_assignment);
        $this->assertSame('88 IMPORTED AVE, MAKATI CITY', $fresh->address);
        $this->assertSame('8', (string) $fresh->plate_ending_request);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->get(route('lto.show', $fresh))->assertOk()->assertSeeText('8877665544')->assertSeeText('ABC 9998')->assertSeeText('88 IMPORTED AVE, MAKATI CITY');
    }

    public function test_import_staging_uses_existing_vehicle_request_and_preserves_it_through_final_import(): void
    {
        $record = $this->importedVehicle();
        $token = $this->stageImport();
        $url = route('lto.import.documents');
        $this->postJson($url, [
            'token' => $token, 'row' => 2, 'validation_only' => '1',
            'closed_documents' => [2 => [
                'official_receipt' => $this->pdf('official_receipt', ['plate_assignment' => 'XYZ 1287']),
                'certificate_of_registration' => $this->pdf('certificate_of_registration', ['plate_assignment' => 'ABC 9998']),
            ]],
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true)
            ->assertJsonCount(1, 'mismatches')->assertJsonPath('mismatches.0.document_type', 'official_receipt');
        $this->assertDatabaseEmpty('imported_registration_documents');

        $this->postJson($url, [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '1', 'mismatch_acknowledged' => '1',
            'closed_documents' => [2 => [
                'official_receipt' => $this->pdf('official_receipt', ['plate_assignment' => 'XYZ 1238', 'color' => 'BLUE']),
                'certificate_of_registration' => $this->pdf('certificate_of_registration', ['plate_assignment' => 'ABC 9998', 'color' => 'BLUE']),
            ]],
        ])->assertOk();
        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $this->assertSame($this->vehicle()['plate_assignment'], $record->fresh()->plate_assignment);
        $this->assertSame($this->vehicle()['color'], $record->fresh()->color);
        $this->assertSame('8', (string) $record->fresh()->plate_ending_request);
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false)
            ->assertDontSee('data-accepted-mismatch="plate_assignment"', false);
    }

    public function test_final_import_cannot_reuse_confirmation_after_the_existing_plate_request_changes(): void
    {
        $record = $this->importedVehicle();
        $token = $this->stageImport();
        $this->postJson(route('lto.import.documents'), [
            'token' => $token, 'row' => 2, 'has_physical_plate' => '1', 'mismatch_acknowledged' => '1',
            'closed_documents' => [2 => [
                'official_receipt' => $this->pdf('official_receipt', ['plate_assignment' => 'XYZ 1238', 'color' => 'BLUE']),
                'certificate_of_registration' => $this->pdf('certificate_of_registration', ['plate_assignment' => 'ABC 9998', 'color' => 'BLUE']),
            ]],
        ])->assertOk();
        $record->update(['plate_ending_request' => '9']);

        $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1'])
            ->assertRedirect(route('lto.import.review', ['token' => $token]))->assertSessionHasErrors();
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertSame($this->vehicle()['color'], $record->fresh()->color);
        $this->assertSame($this->vehicle()['plate_assignment'], $record->fresh()->plate_assignment);
    }

    public static function recordModes(): array
    {
        return ['live vehicle' => [false], 'standalone snapshot' => [true]];
    }

    public static function documentTypes(): array
    {
        return ['official receipt' => ['official_receipt'], 'certificate of registration' => ['certificate_of_registration']];
    }

    public static function inactiveRequestStatuses(): array
    {
        return ['cancelled' => ['Cancelled'], 'rejected' => ['Rejected']];
    }

    private function registrationRequest(?string $plateType = null, ?string $requestedPlate = null, bool $snapshotOnly = false): array
    {
        $vehicle = $this->vehicle();
        $snapshot = $vehicle;
        if ($plateType !== null) {
            $snapshot['additional_fees'] = [['item_name' => $plateType, 'plate_number' => $requestedPlate, 'amount' => 100]];
        }
        $record = $snapshotOnly ? null : LtoRecord::create([...$vehicle, 'status' => 'Under Registration', 'created_by' => $this->staff->id]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'PLATE-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'request_series_code' => 'MG NCR 11 001 26', 'brand' => 'MG', 'from_region' => 'NCR',
            'requested_by' => $this->staff->id, 'payment_mode' => 'Check', 'total_amount' => 1000, 'status' => 'Approved',
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => $snapshot,
            'item_description' => 'Registration fees', 'amount' => 1000,
        ]);

        return [$rfp, $item];
    }

    private function linkedPlateEnding(PaymentRequest $rfp, PaymentRequestItem $item, string $status, string $plate): void
    {
        $child = PaymentRequest::create([
            'rfp_number' => 'PLATE-SP-'.Str::uuid(), 'request_type' => 'LTO Fees - Short Payment',
            'source_rfp_id' => $rfp->id, 'request_series_code' => 'MG NCR 11 002 26',
            'brand' => 'MG', 'from_region' => 'NCR', 'requested_by' => $this->staff->id,
            'payment_mode' => 'Check', 'total_amount' => 100, 'status' => $status,
        ]);
        $child->items()->create([
            'lto_record_id' => $item->lto_record_id, 'unit_snapshot' => $item->unit_snapshot,
            'short_type' => 'Plate Ending', 'plate_number' => $plate, 'item_description' => 'Plate ending request', 'amount' => 100,
        ]);
    }

    private function importedVehicle(): LtoRecord
    {
        return LtoRecord::create([
            ...$this->vehicle(), 'status' => 'Closed', 'yana_status' => 'Closed',
            'imported_closed_at' => now(), 'has_physical_plate' => true,
            'plate_ending_request' => '8', 'created_by' => $this->staff->id,
        ]);
    }

    private function stageImport(): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(VehicleFields::headers(), null, 'A1');
        for ($row = 2; $row <= 6; $row++) {
            $vehicle = [...$this->vehicle(), 'cs_no' => $row === 2 ? $this->vehicle()['cs_no'] : 'PLATE-IMPORT-'.$row,
                'yana_status' => $row === 2 ? 'Closed' : 'For Request'];
            $sheet->fromArray(array_map(fn ($field) => $vehicle[$field] ?? null, array_keys(VehicleFields::definitions())), null, 'A'.$row);
        }
        $path = tempnam(sys_get_temp_dir(), 'plate-import-');
        try {
            (new Xlsx($book))->save($path);
            $file = UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
            $this->post(route('lto.import'), ['file' => $file])->assertOk()->assertViewIs('lto.import-review');

            return session('lto_import.token');
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function vehicle(): array
    {
        return [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'color' => 'White', 'customer' => 'SAMPLE CUSTOMER', 'cs_no' => 'PLATE-001',
            'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'mv_file_no' => '00123456789', 'plate_assignment' => 'NAA 1234',
            'address' => '123 SYSTEM STREET, MAKATI CITY', 'yana_status' => 'For Request',
        ];
    }

    private function pair(?string $orPlate = null, ?string $crPlate = null, array $changes = []): array
    {
        return [
            'official_receipt' => $this->pdf('official_receipt', [...$changes, 'plate_assignment' => $orPlate ?? $this->vehicle()['plate_assignment']]),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', [...$changes, 'plate_assignment' => $crPlate ?? $this->vehicle()['plate_assignment']]),
            'has_physical_plate' => '1',
        ];
    }

    private function pdf(string $type, array $changes = []): UploadedFile
    {
        $vehicle = [...$this->vehicle(), ...$changes];
        $text = ($type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION').
            "\nNAME: {$vehicle['customer']}\nADDRESS: {$vehicle['address']}\nCOLOR: {$vehicle['color']}".
            "\nPLATE NO.: {$vehicle['plate_assignment']}\nFILE NO.: {$vehicle['mv_file_no']}";
        if ($type !== 'official_receipt') {
            $text .= "\nENGINE NO.: {$vehicle['engine_no']}\nCHASSIS NO.: {$vehicle['chassis_no']}";
        }
        $path = tempnam(sys_get_temp_dir(), 'plate-workflow-');
        file_put_contents($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n%TEST-TEXT\n".$text);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, 'SAMPLE CUSTOMER '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf', 'application/pdf', null, true);
    }
}
