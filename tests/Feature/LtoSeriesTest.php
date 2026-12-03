<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpSeries;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class LtoSeriesTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(Carbon::create(2026, 10, 15, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'brand' => 'HONDA', 'region' => 'NCR',
        ]));
    }

    public function test_encoding_assigns_series_and_rejects_manual_overrides_on_create_and_edit(): void
    {
        $payload = $this->payload();
        $this->get(route('lto.create'))->assertOk()
            ->assertDontSee('name="request_series_code"', false);
        $this->post(route('lto.store'), [...$payload, 'request_series_code' => 'MANUAL'])
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::sole();
        $this->assertSame('Hon NCR 10 001 26', $record->request_series_code);
        $this->assertSame('Encoded', $record->status);
        foreach ([route('lto.index'), route('lto.show', $record), route('lto.edit', $record)] as $url) {
            $this->get($url)->assertOk()->assertDontSee('name="request_series_code"', false)
                ->assertDontSee($record->request_series_code);
        }
        $this->put(route('lto.update', $record), [...$payload, 'status' => 'Completed', 'request_series_code' => 'FORGED'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Hon NCR 10 001 26', $record->fresh()->request_series_code);
        $this->assertSame('Encoded', $record->fresh()->status);

        $this->post(route('lto.store'), [...$payload, 'cs_no' => 'NEW-002'])->assertSessionHasNoErrors();
        $this->assertSame('Hon NCR 10 002 26', LtoRecord::latest('id')->first()->request_series_code);
    }

    public function test_series_continue_after_existing_vehicle_and_payment_request_codes_and_reset_by_scope(): void
    {
        LtoRecord::create([...$this->payload(), 'brand' => 'HONDA', 'region' => 'NCR', 'request_series_code' => 'Hon NCR 10 008 26']);
        PaymentRequest::create(['rfp_number' => 'RFP-EXISTING', 'request_series_code' => 'Hon NCR 10 007 26']);

        $this->post(route('lto.store'), [...$this->payload(), 'cs_no' => 'NEW-002'])->assertSessionHasNoErrors();
        $this->assertSame('Hon NCR 10 009 26', LtoRecord::latest('id')->first()->request_series_code);
        $this->assertSame('Hon NCR 10 010 26', RfpSeries::code('HONDA', 'NCR'));
        foreach ([
            ['HONDA', 'SL', '2026-10-15', 'Hon SL 10 001 26'],
            ['MITSUBISHI', 'NCR', '2026-10-15', 'Mit NCR 10 001 26'],
            ['HONDA', 'NCR', '2026-11-01', 'Hon NCR 11 001 26'],
            ['HONDA', 'NCR', '2027-10-01', 'Hon NCR 10 001 27'],
        ] as [$brand, $area, $date, $expected]) {
            $this->assertSame($expected, RfpSeries::code($brand, $area, $date));
        }
    }

    public function test_xlsx_import_generates_codes_ignores_uploaded_codes_and_preserves_codes_on_reimport(): void
    {
        $rows = [
            [...self::HEADERS, 'Brand', 'Request Series Code', 'LTO CODE', 'Plate Ending Request', 'EXCESS'],
            ['HONDA MAKATI', 'NCR', 'CITY', 'White', '2026-10-01', 'IMPORT-001', '00123', '000123456', 'First Customer', 'For Request', 'HONDA', 'RSC-FORGED', 'LTO-123', '7', '1,250.50'],
            ['HONDA MAKATI', 'NCR', 'CITY', 'Red', '2026-10-02', 'IMPORT-002', '', '', 'Second Customer', 'For Request', 'HONDA', 'Hon NCR 10 999 26', '', '', '0'],
            ['HONDA MAKATI', 'NCR', 'CITY', '', '', 'IMPORT-003', '', '', 'Third Customer', 'For Request', 'HONDA', '', '', '', '0'],
            ['HONDA MAKATI', 'NCR', 'CITY', '', '', 'IMPORT-004', '', '', 'Fourth Customer', 'For Request', 'HONDA', '', '', '', '0'],
            ['HONDA MAKATI', 'NCR', 'CITY', '', '', 'IMPORT-005', '', '', 'Fifth Customer', 'For Request', 'HONDA', '', '', '', '0'],
        ];
        $this->import($this->xlsx($rows));
        $first = LtoRecord::where('cs_no', 'IMPORT-001')->firstOrFail();
        $this->assertSame('Hon NCR 10 001 26', $first->request_series_code);
        $this->assertSame('HONDA', $first->brand);
        $this->assertSame('White', $first->color);
        $this->assertSame('2026-10-01', $first->release_date->format('Y-m-d'));
        $this->assertNull($first->lto_code);
        $this->assertNull($first->plate_ending_request);
        $this->assertSame('0.00', $first->excess);
        $this->assertSame('Encoded', $first->status);
        $this->assertSame('in_house', $first->processor_type);
        $this->assertSame('Hon NCR 10 002 26', LtoRecord::where('cs_no', 'IMPORT-002')->value('request_series_code'));
        $third = LtoRecord::where('cs_no', 'IMPORT-003')->firstOrFail();
        $this->assertSame('Hon NCR 10 003 26', $third->request_series_code);
        $this->assertSame('NCR', $third->region);
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame('Hon NCR 10 005 26', LtoRecord::where('cs_no', 'IMPORT-005')->value('request_series_code'));
        $this->assertDatabaseCount('payment_requests', 0);

        $this->travelTo(Carbon::create(2026, 11, 1, 12, 0, 0, 'Asia/Manila'));
        $rows[1][8] = 'Updated Customer';
        $this->import($this->xlsx($rows));
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame('Updated Customer', $first->fresh()->customer);
        $this->assertSame('Hon NCR 10 001 26', $first->fresh()->request_series_code);
        $this->assertSame('Hon NCR 11 001 26', RfpSeries::code('HONDA', 'NCR'));
    }

    public function test_blank_template_and_xlsx_roundtrip_include_the_yana_status(): void
    {
        $contents = $this->get(route('lto.template'))->assertOk()->streamedContent();
        $this->from(route('lto.index'))->post(route('lto.import'), [
            'file' => UploadedFile::fake()->createWithContent('template.xlsx', $contents),
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), 'Minimum 5'));
        $this->assertDatabaseEmpty('lto_records');
        $headers = self::HEADERS;
        $values = ['HONDA MAKATI', 'NCR', 'CITY', 'Blue', '2026-03-01', 'CS00001', '000123', '000456789', 'JUAN DELA CRUZ', 'For Request'];
        $vehicleRows = [$values];
        for ($index = 2; $index <= 5; $index++) {
            $vehicleRows[] = [...array_slice($values, 0, 5), sprintf('CS%05d', $index),
                '000123', '000456789', 'Roundtrip Customer '.$index, 'For Request'];
        }
        $path = tempnam(sys_get_temp_dir(), 'lto-roundtrip-');
        try {
            file_put_contents($path, $contents);
            $book = IOFactory::load($path);
            $this->assertSame($headers, $book->getActiveSheet()->rangeToArray('A1:J1')[0]);
            $this->assertSame('', $book->getActiveSheet()->getBackgroundImage());
            $book->getActiveSheet()->fromArray($vehicleRows, null, 'A2');
            (new Xlsx($book))->save($path);
            $book->disconnectWorksheets();
            $this->import(UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path)));
            $this->assertDatabaseCount('lto_records', 5);
            $record = LtoRecord::where('cs_no', 'CS00001')->firstOrFail();
            $this->assertSame('Hon NCR 10 001 26', $record->request_series_code);
            $this->assertSame('000123', $record->engine_no);
            $this->assertSame('000456789', $record->chassis_no);
            $this->assertSame('2026-03-01', $record->release_date->format('Y-m-d'));

            $export = $this->get(route('lto.export'))->assertOk()->streamedContent();
            file_put_contents($path, $export);
            $book = IOFactory::load($path);
            $this->assertSame([$headers, ...$vehicleRows], $book->getActiveSheet()->toArray(null, true, false, false));
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_invalid_upload_consumes_no_numbers_and_a_corrected_batch_preserves_legacy_unassigned_codes(): void
    {
        $existing = LtoRecord::create([...$this->payload(), 'brand' => 'HONDA', 'region' => 'NCR']);
        $this->post(route('lto.import'), ['file' => $this->xlsx([
            ['Branch', 'Region', 'Model', 'Customer', 'CS Number', 'Status'],
            ['', 'NCR', 'CITY', 'Skipped', 'SKIP-001', 'For Request'],
            ['HONDA MAKATI', 'NCR', '', 'Skipped', 'SKIP-002', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'CITY', 'Updated Customer', 'NEW-001', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'CITY', 'New Customer', 'NEW-002', 'For Request'],
            ['HONDA MAKATI', 'NCR', 'CITY', 'Another Customer', 'NEW-003', 'For Request'],
        ])])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => count($errors['rows']) === 2)
            ->assertSessionMissing('lto_import');

        $this->assertDatabaseCount('lto_records', 1);
        $this->assertSame('New Customer', $existing->fresh()->customer);
        $this->assertDatabaseEmpty('payment_request_sequences');

        $rows = [
            ['Branch', 'Region', 'Model', 'Customer', 'CS Number', 'Status'],
            ['HONDA MAKATI', 'NCR', 'CITY', 'Updated Customer', 'NEW-001', 'For Request'],
        ];
        for ($index = 2; $index <= 5; $index++) {
            $rows[] = ['HONDA MAKATI', 'NCR', 'CITY', 'New Customer '.$index, sprintf('NEW-%03d', $index), 'For Request'];
        }
        $this->import($this->xlsx($rows));

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertNull($existing->fresh()->request_series_code);
        $this->assertSame('Updated Customer', $existing->fresh()->customer);
        $this->assertSame('Hon NCR 10 001 26', LtoRecord::where('cs_no', 'NEW-002')->value('request_series_code'));
        $this->assertSame('Hon NCR 10 004 26', LtoRecord::where('cs_no', 'NEW-005')->value('request_series_code'));
        $this->assertSame('Hon NCR 10 005 26', RfpSeries::code('HONDA', 'NCR'));
    }

    public function test_failed_encoding_rolls_back_the_reserved_number(): void
    {
        DB::unprepared("CREATE TRIGGER reject_encoding BEFORE INSERT ON lto_records BEGIN SELECT RAISE(ABORT, 'Simulated failure'); END");
        $this->post(route('lto.store'), $this->payload())->assertStatus(500);
        $this->assertDatabaseCount('lto_records', 0);
        $this->assertDatabaseCount('payment_request_sequences', 0);
    }

    private function payload(): array
    {
        return ['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => 'CITY', 'color' => 'White',
            'customer' => 'New Customer', 'cs_no' => 'NEW-001'];
    }

    private function import(UploadedFile $file): void
    {
        $response = $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $file]);
        if ($response->status() === 200) {
            $response->assertViewIs('lto.import-review');
            $response = $this->post(route('lto.import.confirm'), [
                'token' => $response->viewData('token'), 'confirmed' => 1,
            ]);
        }
        $response->assertSessionHasNoErrors()->assertSessionHas('success')->assertSessionMissing('error')
            ->assertSessionMissing('vehicle_import_errors');
    }

    private function xlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'lto-series-');
        try {
            (new Xlsx($spreadsheet))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $spreadsheet->disconnectWorksheets();
            unlink($path);
        }
    }
}
