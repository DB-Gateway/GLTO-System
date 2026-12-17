<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RegistrationDocumentText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationAcceptedMismatchHintTest extends TestCase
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
    public function test_rfp_marks_only_accepted_fields_and_updates_uploaded_identity_fields(bool $snapshotOnly): void
    {
        [$rfp, $item] = $this->registrationRequest($snapshotOnly);
        $original = $item->unit_snapshot;
        $uploaded = [
            'mv_file_no' => '999888777',
            'plate_assignment' => 'NEW 4321',
            'address' => '456 DOCUMENT STREET, MAKATI CITY',
        ];
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLUE', ...$uploaded]),
            'mismatch_acknowledged' => '1',
        ])->assertOk()
            ->assertJsonPath('values.mv_file_no', $uploaded['mv_file_no'])
            ->assertJsonPath('values.plate_assignment', $uploaded['plate_assignment'])
            ->assertJsonPath('values.address', $uploaded['address']);

        $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false)
            ->assertDontSee('data-accepted-mismatch="address"', false)
            ->assertDontSee('data-accepted-mismatch="mv_file_no"', false)
            ->assertDontSee('data-accepted-mismatch="plate_assignment"', false)
            ->assertSeeText('Mismatch accepted')
            ->assertSeeText($original['color'])
            ->assertSeeText($uploaded['mv_file_no'])
            ->assertSeeText($uploaded['plate_assignment'])
            ->assertSeeText($uploaded['address'])
            ->assertDontSee('data-accepted-mismatch="engine_no"', false);
        $snapshot = $item->fresh()->unit_snapshot;
        $this->assertSame($original['color'], $snapshot['color']);
        $this->assertSame($uploaded['mv_file_no'], $snapshot['mv_file_no']);
        $this->assertSame($uploaded['plate_assignment'], $snapshot['plate_assignment']);
        $this->assertSame($uploaded['address'], $snapshot['address']);
        if (! $snapshotOnly) {
            $this->get(route('lto.show', $item->record))->assertOk()
                ->assertSee('data-accepted-mismatch="color"', false)
                ->assertDontSee('data-accepted-mismatch="address"', false)
                ->assertSeeText('Mismatch accepted')
                ->assertSeeText($original['color'])
                ->assertSeeText($uploaded['mv_file_no'])
                ->assertSeeText($uploaded['plate_assignment'])
                ->assertSeeText($uploaded['address']);
            $freshRecord = $item->record->fresh();
            $this->assertSame($original['color'], $freshRecord->color);
            $this->assertSame($uploaded['mv_file_no'], $freshRecord->mv_file_no);
            $this->assertSame($uploaded['plate_assignment'], $freshRecord->plate_assignment);
            $this->assertSame($uploaded['address'], $freshRecord->address);
        }
    }

    public static function recordModes(): array
    {
        return ['live vehicle' => [false], 'standalone snapshot' => [true]];
    }

    public function test_imported_vehicle_marks_only_the_differing_field_and_matching_replacement_clears_it(): void
    {
        $record = LtoRecord::create([
            ...$this->vehicle(), 'status' => 'Closed', 'yana_status' => 'Closed',
            'imported_closed_at' => now(), 'has_physical_plate' => true, 'created_by' => $this->staff->id,
        ]);
        $this->postJson(route('lto.imported-registration.upload', $record), [
            ...$this->pair(['color' => 'BLUE']), 'mismatch_acknowledged' => '1',
        ])->assertOk();

        $this->get(route('lto.show', $record))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false)
            ->assertDontSee('data-accepted-mismatch="address"', false)
            ->assertSeeText('Mismatch accepted')
            ->assertSeeText('White');
        $this->assertSame('White', $record->fresh()->color);
        $this->assertSame($this->vehicle()['address'], $record->fresh()->address);

        $this->postJson(route('lto.imported-registration.upload', $record), [
            'certificate_of_registration' => $this->pdf('certificate_of_registration'),
        ])->assertOk();
        $this->get(route('lto.show', $record))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
    }

    public function test_or_only_difference_is_marked_even_when_the_cr_matches_the_system(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(), 'official_receipt' => $this->pdf('official_receipt', ['color' => 'GREEN']),
            'mismatch_acknowledged' => '1',
        ])->assertOk();

        $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false)
            ->assertDontSee('data-accepted-mismatch="address"', false);
        $this->get(route('lto.show', $item->record))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false)
            ->assertDontSee('data-accepted-mismatch="address"', false);
        $this->assertSame('White', $item->record->fresh()->color);
    }

    public function test_matching_documents_do_not_show_hints_even_if_acknowledgement_is_submitted(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(), 'mismatch_acknowledged' => '1',
        ])->assertOk();

        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
        $this->get(route('lto.show', $item->record))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
    }

    public function test_unaccepted_differences_do_not_show_as_accepted(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLUE']), 'validation_only' => '1',
        ])->assertUnprocessable()->assertJsonPath('mismatch_required', true);

        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
        $this->get(route('lto.show', $item->record))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
    }

    public function test_editing_current_vehicle_data_invalidates_old_hints_on_both_pages(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLUE']), 'mismatch_acknowledged' => '1',
        ])->assertOk();
        $this->get(route('rfp.show', $rfp))->assertOk()->assertSee('data-accepted-mismatch="color"', false);

        $item->record->update(['address' => '789 UPDATED SYSTEM STREET, MAKATI CITY']);

        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
        $this->get(route('lto.show', $item->record))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
        $this->assertSame('White', $item->record->fresh()->color);
    }

    public function test_a_stale_snapshot_does_not_mark_its_different_color_as_the_accepted_system_value(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $item->record->update(['color' => 'Red']);
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLUE']), 'mismatch_acknowledged' => '1',
        ])->assertOk();

        $response = $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false);
        $this->assertSame(1, preg_match('/<table[^>]*data-table-key="rfp-included-vehicles".*?<\/table>/s', $response->getContent(), $table));
        $this->assertStringNotContainsString('data-accepted-mismatch="color"', $table[0]);
        $this->assertSame('White', $item->fresh()->unit_snapshot['color']);
        $this->assertSame('Red', $item->record->fresh()->color);
        $this->get(route('lto.show', $item->record))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false);
    }

    public function test_undo_removes_hints_when_the_only_differing_document_is_removed(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLUE']), 'mismatch_acknowledged' => '1',
        ])->assertOk();
        $certificate = $item->registrationDocuments()->where('document_type', 'certificate_of_registration')->sole();
        $this->get(route('lto.show', $item->record))->assertOk()->assertSee('data-accepted-mismatch="color"', false);

        $this->postJson(route('rfp.registration.undo', [$rfp, $item, $certificate]))->assertOk();

        $this->get(route('rfp.show', $rfp))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
        $this->get(route('lto.show', $item->record))->assertOk()->assertDontSee('data-accepted-mismatch=', false);
    }

    private function registrationRequest(bool $snapshotOnly = false): array
    {
        $vehicle = $this->vehicle();
        $record = $snapshotOnly ? null : LtoRecord::create([
            ...$vehicle, 'status' => 'Under Registration', 'created_by' => $this->staff->id,
        ]);
        $rfp = PaymentRequest::create([
            'rfp_number' => 'HINT-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'request_series_code' => 'MG NCR 11 001 26', 'brand' => 'MG', 'from_region' => 'NCR',
            'requested_by' => $this->staff->id, 'payment_mode' => 'Check',
            'total_amount' => 1000, 'status' => 'Approved',
        ]);
        $item = $rfp->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => $vehicle,
            'item_description' => 'Vehicle registration fees', 'amount' => 1000,
        ]);

        return [$rfp, $item];
    }

    public function test_ignoring_an_accepted_mismatch_removes_only_that_fields_hint(): void
    {
        [$rfp, $item] = $this->registrationRequest();
        $this->postJson(route('rfp.registration.upload', [$rfp, $item]), [
            ...$this->pair(['color' => 'BLUE', 'engine_no' => 'OTHER-ENGINE']),
            'physical_plate_confirmed' => '1',
            'mismatch_acknowledged' => '1',
        ])->assertOk();

        $ignoreUrl = route('lto.accepted-mismatch.ignore', $item->record);
        $this->get(route('lto.show', $item->record))->assertOk()
            ->assertSee('data-accepted-mismatch="color"', false)
            ->assertSee('data-accepted-mismatch="engine_no"', false)
            ->assertSee('data-ignore-url="'.$ignoreUrl.'"', false)
            ->assertSee('data-accepted-mismatch-ignore', false)
            ->assertSee('>Ignore mismatch</button>', false);

        $this->postJson($ignoreUrl, ['field' => 'color'])
            ->assertOk()
            ->assertJson([
                'ignored' => true,
                'field' => 'color',
                'saved_value' => 'White',
            ]);

        $this->assertSame('White', $item->record->fresh()->color);
        $this->assertSame('White', $item->fresh()->unit_snapshot['color']);

        $this->get(route('lto.show', $item->record))->assertOk()
            ->assertDontSee('data-accepted-mismatch="color"', false)
            ->assertSee('data-accepted-mismatch="engine_no"', false)
            ->assertSeeText('White');
    }

    public function test_ignoring_mismatch_keeps_saved_system_value_in_per_request_and_group_views(): void
    {
        [$rfp, $firstItem] = $this->registrationRequest();
        $secondVehicle = [
            ...$this->vehicle(),
            'cs_no' => 'HINT-002',
            'customer' => 'SECOND CUSTOMER',
            'engine_no' => 'ENGINE-002',
            'chassis_no' => 'MRHRV5899TT020449',
            'mv_file_no' => '00987654321',
            'plate_assignment' => 'NQV 9662',
        ];
        $secondRecord = LtoRecord::create([
            ...$secondVehicle,
            'status' => 'Under Registration',
            'created_by' => $this->staff->id,
        ]);
        $secondItem = $rfp->items()->create([
            'lto_record_id' => $secondRecord->id,
            'unit_snapshot' => $secondVehicle,
            'item_description' => 'Vehicle registration fees',
            'amount' => 1000,
        ]);

        // Upload mismatched CRs for both vehicles in the same group RFP.
        $this->postJson(route('rfp.registration.upload', [$rfp, $firstItem]), [
            ...$this->pair(['chassis_no' => 'CHASSIS-WRONG-1']),
            'mismatch_acknowledged' => '1',
        ])->assertOk();

        $secondCr = $this->pdfForVehicle($secondVehicle, 'certificate_of_registration', [
            'chassis_no' => 'MRHRV5899TT0204',
        ]);
        $secondOr = $this->pdfForVehicle($secondVehicle, 'official_receipt');
        $this->postJson(route('rfp.registration.upload', [$rfp, $secondItem]), [
            'official_receipt' => $secondOr,
            'certificate_of_registration' => $secondCr,
            'has_physical_plate' => '1',
            'physical_plate_confirmed' => '1',
            'mismatch_acknowledged' => '1',
        ])->assertOk();

        $ignoreUrl = route('lto.accepted-mismatch.ignore', $secondRecord);

        // Per-request view (?section=vehicle) and group view (?section=request&group_view=1) both expose the hint + ignore URL.
        $this->get(route('lto.show', ['record' => $secondRecord, 'section' => 'vehicle']))->assertOk()
            ->assertSee('data-accepted-mismatch="chassis_no"', false)
            ->assertSee('data-ignore-url="'.$ignoreUrl.'"', false)
            ->assertSeeText('MRHRV5899TT020449');

        $this->get(route('lto.show', ['record' => $secondRecord, 'section' => 'request', 'group_view' => 1]))->assertOk()
            ->assertSee('data-accepted-mismatch="chassis_no"', false)
            ->assertSee('data-ignore-url="'.$ignoreUrl.'"', false)
            ->assertSeeText('MRHRV5899TT020449');

        // Ignore the mismatch on the second vehicle.
        $this->postJson($ignoreUrl, ['field' => 'chassis_no'])
            ->assertOk()
            ->assertJson([
                'ignored' => true,
                'field' => 'chassis_no',
                'saved_value' => 'MRHRV5899TT020449',
            ]);

        // Saved system value must be preserved identically on the record and snapshot (never replaced with proposed document value).
        $this->assertSame('MRHRV5899TT020449', $secondRecord->fresh()->chassis_no);
        $this->assertSame('MRHRV5899TT020449', $secondItem->fresh()->unit_snapshot['chassis_no']);

        // Per-request view keeps the saved system value and removes the hint.
        $this->get(route('lto.show', ['record' => $secondRecord, 'section' => 'vehicle']))->assertOk()
            ->assertDontSee('data-accepted-mismatch="chassis_no"', false)
            ->assertSeeText('MRHRV5899TT020449');

        // Group view keeps the saved system value, removes the second vehicle's hint, and leaves the first vehicle's hint intact.
        $firstIgnoreUrl = route('lto.accepted-mismatch.ignore', $firstItem->record);
        $this->get(route('lto.show', ['record' => $secondRecord, 'section' => 'request', 'group_view' => 1]))->assertOk()
            ->assertDontSee('data-ignore-url="'.$ignoreUrl.'"', false)
            ->assertSee('data-ignore-url="'.$firstIgnoreUrl.'"', false)
            ->assertSeeText('MRHRV5899TT020449');
    }

    private function vehicle(): array
    {
        return [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'color' => 'White', 'customer' => 'SAMPLE CUSTOMER', 'cs_no' => 'HINT-001',
            'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'mv_file_no' => '00123456789', 'plate_assignment' => 'NAA 1234',
            'address' => '123 SYSTEM STREET, MAKATI CITY', 'yana_status' => 'For Request',
        ];
    }

    private function pair(array $certificateChanges = []): array
    {
        return [
            'official_receipt' => $this->pdf('official_receipt'),
            'certificate_of_registration' => $this->pdf('certificate_of_registration', $certificateChanges),
            'has_physical_plate' => '1',
            'physical_plate_confirmed' => '1',
        ];
    }

    private function pdf(string $type, array $changes = []): UploadedFile
    {
        return $this->pdfForVehicle($this->vehicle(), $type, $changes);
    }

    private function pdfForVehicle(array $baseVehicle, string $type, array $changes = []): UploadedFile
    {
        $vehicle = [...$baseVehicle, ...$changes];
        $text = ($type === 'official_receipt' ? "OFFICIAL RECEIPT\nRECEIVED FROM: " : "CERTIFICATE OF REGISTRATION\nOWNER'S NAME: ").
            $vehicle['customer']."\nADDRESS: ".$vehicle['address']."\nCOLOR: ".$vehicle['color'].
            "\nPLATE NO.: ".$vehicle['plate_assignment']."\nFILE NO.: ".$vehicle['mv_file_no'];
        if ($type === 'certificate_of_registration') {
            $text .= "\nENGINE NO.: ".$vehicle['engine_no']."\nCHASSIS NO.: ".$vehicle['chassis_no'];
        }
        $path = tempnam(sys_get_temp_dir(), 'accepted-hint-');
        file_put_contents($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n%TEST-TEXT\n".$text);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $vehicle['customer'].' '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf', 'application/pdf', null, true);
    }
}
