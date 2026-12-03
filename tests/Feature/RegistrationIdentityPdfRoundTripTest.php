<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpPdf;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationIdentityPdfRoundTripTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('vehicleSources')]
    public function test_pdf_preview_and_browser_submission_preserve_registration_identity(bool $snapshotOnly, bool $staleSnapshot = false): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $this->actingAs($staff);
        $identity = [
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'model' => 'CITY',
            'customer' => 'JUAN DELA CRUZ', 'cs_no' => 'ROUNDTRIP-001',
            'engine_no' => 'ENGINE-001', 'chassis_no' => 'CHASSIS-001',
            'mv_file_no' => '000123456789', 'plate_assignment' => 'ABC 1234',
            // Longer than the generic 255-character snapshot limit; address supports 1,000.
            'address' => '123 SAMPLE STREET, '.str_repeat('SAMPLE SUBDIVISION, ', 15).'MAKATI CITY',
        ];
        $record = $snapshotOnly ? null : LtoRecord::create([
            ...$identity, 'region' => 'NCR', 'status' => 'For Request', 'created_by' => $staff->id,
        ]);
        $source = PaymentRequest::create([
            'rfp_number' => 'IDENTITY-'.Str::uuid(), 'request_type' => 'LTO Registration Fees',
            'brand' => 'HONDA', 'from_region' => 'NCR', 'requested_date' => '2026-10-27',
            'payment_mode' => 'Check', 'request_series_code' => 'Hon NCR 10 001 26',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_by' => $staff->id, 'status' => PaymentRequest::STATUS_FOR_APPROVAL,
            'total_amount' => 1000,
        ]);
        $savedSnapshot = $snapshotOnly ? $identity : null;
        if ($staleSnapshot) {
            $savedSnapshot = [
                ...array_diff_key($identity, array_flip(['mv_file_no', 'address'])),
                'customer' => 'OLD CUSTOMER', 'engine_no' => 'OLD ENGINE',
                'chassis_no' => 'OLD CHASSIS', 'plate_assignment' => 'OLD 9999',
            ];
        }
        $source->items()->create([
            'lto_record_id' => $record?->id, 'unit_snapshot' => $savedSnapshot,
            'account_number' => 'LTO-01', 'item_description' => 'Registration fees', 'amount' => 1000,
        ]);

        $preview = $this->post(route('rfp.import.preview'), [
            'pdf_file' => UploadedFile::fake()->createWithContent('request.pdf', app(RfpPdf::class)->render($source)),
        ])->assertOk();
        $draft = $preview->viewData('draft');
        $this->assertIdentity($identity, $draft['items'][0]['unit_snapshot']);

        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$preview->getContent());
        $xpath = new DOMXPath($dom);
        foreach (['mv_file_no', 'plate_assignment', 'address'] as $field) {
            $input = $xpath->query('//input[@name="items[0][unit_snapshot]['.$field.']"]')->item(0);
            $this->assertNotNull($input, $field.' must survive the browser form.');
            $this->assertSame($identity[$field], $input->getAttribute('value'));
        }

        // The browser packages all account lines into JSON before posting the import.
        $draft['items_json'] = json_encode($draft['items'], JSON_THROW_ON_ERROR);
        $draft['item_count'] = 1;
        unset($draft['items']);
        $this->post(route('rfp.import.store'), $draft)->assertSessionHasNoErrors()->assertRedirect();

        $imported = PaymentRequest::latest('id')->firstOrFail();
        $this->assertNotSame($source->id, $imported->id);
        $item = $imported->items()->sole();
        $this->assertNull($item->lto_record_id);
        $this->assertIdentity($identity, $item->unit_snapshot);
        $this->assertSame('000123456789', $item->unit_snapshot['mv_file_no']);
    }

    public static function vehicleSources(): array
    {
        return [
            'standalone snapshot' => [true],
            'linked vehicle without a snapshot' => [false],
            'linked vehicle with stale identity and missing new fields' => [false, true],
        ];
    }

    private function assertIdentity(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }
}
