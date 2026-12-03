<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RegistrationDocumentText;
use App\Services\RfpPdf;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationPlateRequestPdfRoundTripTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('plateRequests')]
    public function test_request_rules_survive_export_preview_browser_save_and_standalone_validation(
        bool $snapshotOnly, string $name, string $target, string $type, string $expected,
        string $orPlate, string $crPlate, string $wrongPlate
    ): void {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
            'brand' => 'MG', 'branch' => 'MG OTIS',
        ]);
        $this->actingAs($staff);
        $this->mock(RegistrationDocumentText::class)->shouldReceive('extract')
            ->andReturnUsing(fn (string $path): string => explode("\n%TEST-TEXT\n", file_get_contents($path), 2)[1] ?? '');
        $record = $snapshotOnly ? null : LtoRecord::create([
            ...$this->vehicle(), 'region' => 'NCR', 'status' => 'For Request', 'created_by' => $staff->id,
        ]);
        $source = PaymentRequest::create([
            'rfp_number' => 'PLATE-PDF-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'brand' => 'MG', 'from_region' => 'NCR', 'requested_date' => '2026-11-04',
            'payment_mode' => 'Check', 'request_series_code' => 'MG NCR 11 001 26',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_by' => $staff->id, 'status' => PaymentRequest::STATUS_FOR_APPROVAL, 'total_amount' => 1000,
        ]);
        $source->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => [...$this->vehicle(), 'additional_fees' => [[
                'item_name' => $name, 'plate_number' => $target, 'amount' => '100.00',
            ]]],
            'account_number' => 'LTO-01', 'item_description' => 'Registration fees', 'amount' => 1000,
        ]);

        $preview = $this->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('request.pdf', app(RfpPdf::class)->render($source)),
        ])->assertOk();
        $draft = $preview->viewData('draft');
        $snapshot = $draft['items'][0]['unit_snapshot'];
        $this->assertSame($type, $snapshot['plate_request_type']);
        $this->assertSame($expected, $snapshot['plate_request_value']);
        $this->assertArrayNotHasKey('additional_fees', $snapshot);
        $this->assertSame($this->vehicle()['plate_assignment'], $snapshot['plate_assignment']);

        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$preview->getContent());
        $xpath = new DOMXPath($dom);
        foreach (['plate_request_type' => $type, 'plate_request_value' => $expected] as $field => $value) {
            $input = $xpath->query('//input[@name="items[0][unit_snapshot]['.$field.']"]')->item(0);
            $this->assertNotNull($input, $field.' must survive browser submission.');
            $this->assertSame($value, $input->getAttribute('value'));
        }
        $preview->assertSeeText($type === 'special' ? 'Special plate request' : 'Plate ending request');

        $draft['items_json'] = json_encode($draft['items'], JSON_THROW_ON_ERROR);
        $draft['item_count'] = 1;
        unset($draft['items']);
        $this->post(route('rfp.import.store'), $draft)->assertSessionHasNoErrors()->assertRedirect();
        $imported = PaymentRequest::latest('id')->firstOrFail();
        $this->assertNotSame($source->id, $imported->id);
        $item = $imported->items()->sole();
        $this->assertNull($item->lto_record_id);
        $this->assertSame($snapshot, $item->unit_snapshot);
        $this->assertSame('1000.00', $imported->total_amount);
        $this->assertSame('1000.00', $item->amount);
        $this->assertSame(1, $imported->items()->count());

        // Exporting the portable copy again must retain the type after fee rows were removed.
        $secondDraft = $this->parseExport($imported);
        $this->assertSame($type, $secondDraft['items'][0]['unit_snapshot']['plate_request_type']);
        $this->assertSame($expected, $secondDraft['items'][0]['unit_snapshot']['plate_request_value']);

        $imported->update(['status' => 'Approved']);
        $url = route('rfp.registration.upload', [$imported, $item]);
        $this->postJson($url, [...$this->pair($orPlate, $wrongPlate), 'validation_only' => '1'])
            ->assertUnprocessable()->assertJsonPath('mismatch_required', true)
            ->assertJsonPath('mismatches.0.document_type', 'certificate_of_registration')
            ->assertJsonPath('mismatches.0.comparison', 'plate_request');
        $this->postJson($url, [...$this->pair($orPlate, $crPlate), 'validation_only' => '1'])
            ->assertOk()->assertJsonPath('validated', true)->assertJsonMissingPath('mismatches');
        $this->postJson($url, $this->pair($orPlate, $crPlate))->assertOk();
        $this->assertSame($snapshot, $item->fresh()->unit_snapshot);
        $this->assertSame($this->vehicle()['plate_assignment'], $item->fresh()->unit_snapshot['plate_assignment']);
    }

    public static function plateRequests(): array
    {
        return [
            'special linked vehicle' => [false, 'Special Plate Request', 'SP - 0123', 'special', 'SP-0123', 'S P - 0 1 2 3', 'SP-0123', 'SP-0124'],
            'special standalone snapshot' => [true, 'Special Plate Request', 'SP - 0123', 'special', 'SP-0123', 'S P - 0 1 2 3', 'SP-0123', 'SP-0124'],
            'regular linked zero ending' => [false, 'Regular Plate Request', '0', 'ending', '0', 'ABC 1230', 'XYZ 7890', 'XYZ 7891'],
            'legacy standalone ending' => [true, 'Plate Ending', 'OLD 1237', 'ending', '7', 'ABC 4567', 'XYZ 0007', 'XYZ 0008'],
        ];
    }

    #[DataProvider('requestsWithoutEffectivePlate')]
    public function test_export_does_not_port_a_stale_ending_without_an_effective_request(string $status): void
    {
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff);
        $record = LtoRecord::create([
            ...$this->vehicle(), 'region' => 'NCR', 'status' => 'For Request', 'created_by' => $staff->id,
            'plate_ending_request' => '9',
        ]);
        $source = PaymentRequest::create([
            'rfp_number' => 'NO-PLATE-PDF-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'brand' => 'MG', 'from_region' => 'NCR', 'requested_date' => '2026-11-04',
            'payment_mode' => 'Check', 'request_series_code' => 'MG NCR 11 001 26',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'], 'requested_by' => $staff->id,
            'status' => $status, 'total_amount' => 1000,
        ]);
        $source->items()->create([
            'lto_record_id' => $record->id, 'unit_snapshot' => [...$this->vehicle(), 'plate_ending_request' => '9',
                ...($status === 'Cancelled' ? ['additional_fees' => [[
                    'item_name' => 'Regular Plate Request', 'plate_number' => '9', 'amount' => '100.00',
                ]]] : []),
            ],
            'item_description' => 'Registration fees', 'amount' => 1000,
        ]);

        $snapshot = $this->parseExport($source)['items'][0]['unit_snapshot'];
        $this->assertArrayNotHasKey('plate_request_type', $snapshot);
        $this->assertArrayNotHasKey('plate_request_value', $snapshot);
        $this->assertArrayNotHasKey('plate_ending_request', $snapshot);
        $this->assertSame('9', $record->fresh()->plate_ending_request);
    }

    public static function requestsWithoutEffectivePlate(): array
    {
        return ['ordinary live request with old ending' => ['Approved'], 'cancelled request' => ['Cancelled']];
    }

    private function parseExport(PaymentRequest $request): array
    {
        $path = tempnam(sys_get_temp_dir(), 'plate-pdf-export-');
        try {
            file_put_contents($path, app(RfpPdf::class)->render($request));

            return app(RfpPdf::class)->parse($path);
        } finally {
            unlink($path);
        }
    }

    private function pair(string $orPlate, string $crPlate): array
    {
        return [
            'official_receipt' => $this->document('official_receipt', $orPlate),
            'certificate_of_registration' => $this->document('certificate_of_registration', $crPlate),
            'has_physical_plate' => '1',
        ];
    }

    private function document(string $type, string $plate): UploadedFile
    {
        $vehicle = $this->vehicle();
        $text = ($type === 'official_receipt' ? 'OFFICIAL RECEIPT' : 'CERTIFICATE OF REGISTRATION').
            "\nNAME: {$vehicle['customer']}\nADDRESS: {$vehicle['address']}\nPLATE NO: {$plate}\nFILE NO: {$vehicle['mv_file_no']}";
        if ($type !== 'official_receipt') {
            $text .= "\nENGINE NO: {$vehicle['engine_no']}\nCHASSIS NO: {$vehicle['chassis_no']}";
        }
        $path = tempnam(sys_get_temp_dir(), 'plate-pdf-document-');
        file_put_contents($path, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n%TEST-TEXT\n".$text);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, 'SAMPLE CUSTOMER '.($type === 'official_receipt' ? 'OR' : 'CR').'.pdf', 'application/pdf', null, true);
    }

    private function vehicle(): array
    {
        return [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'model' => 'MG 5', 'customer' => 'SAMPLE CUSTOMER',
            'cs_no' => 'PLATE-PDF-001', 'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'mv_file_no' => '000123456789', 'plate_assignment' => 'OLD 1111', 'address' => '123 SYSTEM STREET, MAKATI CITY',
        ];
    }
}
