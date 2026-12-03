<?php

namespace Tests\Feature;

use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\VehicleRegistrationDocument;
use App\Services\RegistrationDocumentAcceptance;
use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class RegistrationDocumentAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const VEHICLE = [
        'customer' => 'SAMPLE CUSTOMER', 'engine_no' => 'ENGINE123', 'chassis_no' => 'CHASSIS123',
        'mv_file_no' => '123456789', 'plate_assignment' => 'ABC 1234',
        'address' => '10 SAMPLE STREET, MAKATI CITY', 'color' => 'WHITE',
    ];

    public function test_only_current_accepted_mismatches_mark_their_actual_fields(): void
    {
        $acceptance = app(RegistrationDocumentAcceptance::class);
        $receipt = $this->document(ImportedRegistrationDocument::class, 'official_receipt', ['color' => 'BLUE']);
        $certificate = $this->document(ImportedRegistrationDocument::class, 'certificate_of_registration');
        $receipt->accepted_mismatches = $this->mismatches('official_receipt', ['color' => 'BLUE']);
        $certificate->accepted_mismatches = [];

        $this->assertSame(['color'], $acceptance->acceptedFields([$receipt, $certificate], self::VEHICLE));
        $this->assertSame([], $acceptance->acceptedFields([$receipt, $certificate], [...self::VEHICLE, 'color' => 'RED']));
        Storage::disk('local')->put($receipt->path, 'changed file');
        $this->assertSame([], $acceptance->acceptedFields([$receipt, $certificate], self::VEHICLE));
    }

    public function test_empty_or_unacknowledged_metadata_needs_no_file_reads(): void
    {
        $acceptance = Mockery::mock(RegistrationDocumentAcceptance::class)->makePartial();
        $acceptance->shouldNotReceive('forStored');
        $receipt = new VehicleRegistrationDocument(['document_type' => 'official_receipt', 'accepted_mismatches' => []]);
        $certificate = new VehicleRegistrationDocument([
            'document_type' => 'certificate_of_registration',
            'accepted_mismatches' => $this->mismatches('certificate_of_registration', ['color' => 'BLUE']),
        ]);

        $this->assertSame([], $acceptance->acceptedFields([$receipt, $certificate], self::VEHICLE));
    }

    public function test_undo_or_matching_replacement_cannot_retain_the_removed_document_hint(): void
    {
        $acceptance = app(RegistrationDocumentAcceptance::class);
        $receipt = $this->document(VehicleRegistrationDocument::class, 'official_receipt', ['color' => 'BLUE']);
        $receipt->accepted_mismatches = $this->mismatches('official_receipt', ['color' => 'BLUE']);
        $certificate = $this->document(VehicleRegistrationDocument::class, 'certificate_of_registration', ['address' => '20 OTHER STREET']);
        $certificate->accepted_mismatches = $this->mismatches('certificate_of_registration', ['address' => '20 OTHER STREET']);

        $this->assertEqualsCanonicalizing(['color', 'address'], $acceptance->acceptedFields([$receipt, $certificate], self::VEHICLE));
        $this->assertSame(['address'], $acceptance->acceptedFields([$certificate], self::VEHICLE));
        $matchingReceipt = $this->document(VehicleRegistrationDocument::class, 'official_receipt');
        $matchingReceipt->accepted_mismatches = [];
        $this->assertSame(['address'], $acceptance->acceptedFields([$matchingReceipt, $certificate], self::VEHICLE));
    }

    public function test_backfill_records_exact_historical_fields_without_changing_vehicle_or_request_data(): void
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->andReturnUsing(fn ($path) => file_get_contents($path));
        $record = LtoRecord::create([...self::VEHICLE, 'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR',
            'model' => 'MG 5', 'cs_no' => 'BACKFILL-1', 'status' => 'Closed']);
        $this->savePair($record->importedRegistrationDocuments(), ImportedRegistrationDocument::class, ['color' => 'BLUE']);
        $rfp = PaymentRequest::create(['rfp_number' => 'BACKFILL-RFP', 'status' => 'Approved']);
        $item = $rfp->items()->create(['unit_snapshot' => self::VEHICLE, 'amount' => 1000]);
        $this->savePair($item->registrationDocuments(), VehicleRegistrationDocument::class, ['engine_no' => 'OTHERENGINE']);
        $before = [$record->fresh()->toArray(), $rfp->fresh()->toArray(), $item->fresh()->toArray()];

        $this->artisan('registration:backfill-accepted-mismatches')
            ->expectsOutput('Backfilled 4 document(s); skipped 0 stale, incomplete or unreadable pair(s).')->assertSuccessful();

        $acceptance = app(RegistrationDocumentAcceptance::class);
        $this->assertSame(['color'], $acceptance->acceptedFields($record->importedRegistrationDocuments()->get()->all(), self::VEHICLE));
        $this->assertSame(['engine_no'], $acceptance->acceptedFields($item->registrationDocuments()->get()->all(), self::VEHICLE));
        $this->assertSame($before, [$record->fresh()->toArray(), $rfp->fresh()->toArray(), $item->fresh()->toArray()]);
        $this->artisan('registration:backfill-accepted-mismatches')
            ->expectsOutput('Backfilled 0 document(s); skipped 0 stale, incomplete or unreadable pair(s).')->assertSuccessful();
    }

    public function test_backfill_skips_stale_or_unreadable_accepted_pairs(): void
    {
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')->andReturnUsing(fn ($path) => file_get_contents($path));
        foreach (['stale', 'unreadable'] as $case) {
            $record = LtoRecord::create([...self::VEHICLE, 'brand' => 'MG', 'model' => 'MG 5', 'cs_no' => 'BACKFILL-'.$case]);
            $this->savePair($record->importedRegistrationDocuments(), ImportedRegistrationDocument::class, ['color' => 'BLUE']);
            if ($case === 'stale') {
                $record->update(['color' => 'RED']);
            } else {
                foreach ($record->importedRegistrationDocuments()->get() as $document) {
                    Storage::disk('local')->put($document->path, 'UNREADABLE SCAN');
                    $document->update(['mismatch_accepted_signature' => app(RegistrationDocumentAcceptance::class)->forStored($document, self::VEHICLE)]);
                }
            }
        }

        $this->artisan('registration:backfill-accepted-mismatches')
            ->expectsOutput('Backfilled 0 document(s); skipped 2 stale, incomplete or unreadable pair(s).')->assertSuccessful();
        $this->assertSame(4, ImportedRegistrationDocument::whereNull('accepted_mismatches')->count());
    }

    private function savePair($relation, string $class, array $changes): void
    {
        foreach (['official_receipt', 'certificate_of_registration'] as $type) {
            $document = $this->document($class, $type, $changes);
            $relation->create($document->getAttributes());
        }
    }

    private function document(string $class, string $type, array $changes = []): VehicleRegistrationDocument|ImportedRegistrationDocument
    {
        $values = [...self::VEHICLE, ...$changes];
        $text = ($type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION').
            "\nNAME: {$values['customer']}\nADDRESS: {$values['address']}\nPLATE NO: {$values['plate_assignment']}\nFILE NO: {$values['mv_file_no']}".
            "\nENGINE NO: {$values['engine_no']}\nCHASSIS NO: {$values['chassis_no']}\nCOLOR: {$values['color']}";
        $path = 'accepted-hints/'.uniqid().'.pdf';
        Storage::disk('local')->put($path, $text);
        $document = new $class(['document_type' => $type, 'disk' => 'local', 'path' => $path,
            'original_name' => 'SAMPLE CUSTOMER '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf',
            'mime_type' => 'application/pdf', 'size' => strlen($text)]);
        $document->mismatch_accepted_signature = app(RegistrationDocumentAcceptance::class)->forStored($document, self::VEHICLE);

        return $document;
    }

    private function mismatches(string $type, array $changes): array
    {
        return array_map(fn ($field) => ['field' => $field, 'label' => RegistrationDocumentVerification::FIELDS[$field],
            'current' => self::VEHICLE[$field], 'proposed' => $changes[$field], 'document_type' => $type], array_keys($changes));
    }
}
