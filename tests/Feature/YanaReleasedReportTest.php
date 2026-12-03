<?php

namespace Tests\Feature;

use App\Models\FeeModelAlias;
use App\Models\LtoRecord;
use App\Models\User;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class YanaReleasedReportTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        RfpRates::ensureModelFeeReferences();
        FeeModelAlias::firstOrCreate(
            ['brand' => 'MITSUBISHI', 'normalized_description' => VehicleFeeCatalog::canonicalKey('L300 C/C 2.2D MT 2026')],
            ['model' => 'L300', 'description' => 'L300 C/C 2.2D MT 2026']
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_report_status_and_payment_method_are_ignored_and_balance_sets_hidden_type(): void
    {
        $rows = $this->rows();
        $rows[0][] = 'STATUS';
        $rows[0][] = 'Method of Payment';
        foreach (array_slice(array_keys($rows), 1) as $index) {
            $rows[$index][] = 'CLOSED';
            $rows[$index][] = 'Cash';
        }
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($rows));
        $this->assertSame([], $preview['rejected']);
        $this->assertSame([], $preview['warnings']);
        $this->assertSame('yana-released-report-v1', $preview['_format']);
        $this->assertSame(['Cash', 'Financing', 'Financing', 'Financing', 'Cash'], array_column(array_column($preview['rows'], 'values'), 'transmittal_type'));
        $this->assertSame(['For Request'], array_values(array_unique(array_column(array_column($preview['rows'], 'values'), 'yana_status'))));

        $user = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        // A tampered review cannot override the calculated type or inject a plate.
        $preview['rows'][1]['values']['transmittal_type'] = 'Cash';
        $preview['rows'][1]['values']['plate_assignment'] = 'UNTRUSTED';
        $result = app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
        $this->assertSame(5, $result['imported']);
        $record = LtoRecord::where('cs_no', 'YANA-002')->sole();
        $this->assertSame('Financing', $record->transmittal_type);
        $this->assertSame('1.00', $record->outstanding_balance);
        $this->assertNull($record->plate_assignment);
        $this->assertSame('CUSTOMER 2', $record->customer);
        $this->assertSame('MITSUBISHI PILI', $record->branch);
        $this->assertSame('CAMARINES SUR', $record->region);
        $this->assertSame('Encoded', $record->status);
        $this->assertNull($record->imported_closed_at);
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public function test_full_dynamics_headings_and_very_hidden_metadata_are_supported(): void
    {
        $rows = $this->rows();
        $rows[0] = [
            'BU', 'Site', 'NVSO Date Completed (NV Sales Order No.) (NV Sales Order)',
            'Description (Product) (Product)', 'Exterior Color (NV Sales Order No.) (NV Sales Order)',
            'CS No. (Stock Number) (Inventory New Vehicle)', 'Engine No. (Stock Number) (Inventory New Vehicle)',
            'Chassis No. (Stock Number) (Inventory New Vehicle)', 'Financing Company (NV Sales Order No.) (NV Sales Order)',
            'Customer', 'Description (BU) (Business Unit)', 'Outstanding/Financing Amount (NV Sales Order No.) (NV Sales Order)',
        ];
        $rows[1][2] = 46339.5831597222;
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($rows, metadata: true));
        $this->assertSame(5, $preview['row_count']);
        $this->assertSame([], $preview['rejected']);
        $this->assertSame('2026-11-13', $preview['rows'][0]['values']['release_date']);
        $this->assertSame('0012345', $preview['rows'][0]['values']['engine_no']);
    }

    public function test_original_reference_report_rejects_models_missing_from_the_fee_catalog(): void
    {
        $path = 'c:/Users/GATEWAY - JR/Downloads/Released Report LTO View - Today 11-13-2026 2-03-04 PM.xlsx';
        if (! is_file($path)) {
            $this->markTestSkipped('The user supplied reference is not installed on this machine.');
        }
        $preview = app(VehicleSpreadsheet::class)->preview(new UploadedFile($path, basename($path), null, null, true));
        $this->assertSame(13, $preview['row_count']);
        $this->assertSame([], $preview['rejected']);
        $needsSelectionRows = array_values(array_map(
            fn ($r) => $r['row'],
            array_filter($preview['rows'], fn ($r) => ! empty($r['model_needs_selection']))
        ));
        $this->assertSame([2, 3, 4, 5, 6, 7, 9, 10, 13, 14], $needsSelectionRows);
        foreach ($preview['rows'] as $row) {
            if (in_array($row['row'], [8, 11, 12], true)) {
                $this->assertFalse($row['model_needs_selection']);
                $this->assertSame('GEELY EX2 MAX', $row['matched_fee_model']);
            } elseif (in_array($row['row'], [9, 10, 13], true)) {
                $this->assertStringContainsString('Monjaro', $row['original_model']);
                $this->assertNull($row['matched_fee_model']);
                $this->assertSame([], $row['closest_models']);
                $this->assertNotEmpty($row['brand_models']);
            } else {
                $this->assertNull($row['matched_fee_model']);
                $this->assertNotEmpty($row['closest_models']);
                $this->assertNotEmpty($row['brand_models']);
            }
        }
        try {
            app(VehicleSpreadsheet::class)->persist($preview, User::factory()->create(['role' => User::ROLE_IT_ADMIN]), LtoRecord::query());
            $this->fail('Unconfirmed YANA models must not persist without model selection.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertDatabaseEmpty('lto_records');
        }
        $this->assertCount(13, $preview['rows']);
        $this->assertSame([], $preview['errors']);
        $this->assertSame('CM01', $preview['rows'][0]['values']['bu']);
        $this->assertSame('MITSUBISHI PILI', $preview['rows'][0]['values']['branch']);
    }

    public function test_reimport_preserves_existing_registration_workflow_and_source_flags(): void
    {
        $record = LtoRecord::create([
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR',
            'model' => 'L300 C/C 2.2D MT 2026', 'color' => 'Polar White', 'cs_no' => 'YANA-001',
            'customer' => 'ORIGINAL OWNER', 'status' => 'Registered', 'yana_status' => 'Registered',
            'imported_closed_at' => now(),
        ]);
        $before = $record->imported_closed_at->toDateTimeString();
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($this->rows()));
        $this->assertNotEmpty($preview['warnings'][0]['duplicate_prompt']);
        app(VehicleSpreadsheet::class)->persist($preview, User::factory()->create(['role' => User::ROLE_IT_ADMIN]), LtoRecord::query());
        $record->refresh();
        $this->assertSame('Registered', $record->status);
        $this->assertSame('Registered', $record->yana_status);
        $this->assertSame($before, $record->imported_closed_at->toDateTimeString());
        $this->assertSame('CUSTOMER 1', $record->customer);
    }

    public function test_invalid_balance_rejects_the_entire_import_before_any_rows_are_saved(): void
    {
        $rows = $this->rows();
        $rows[2][11] = '-1.00';
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($rows));
        $this->assertCount(1, $preview['rejected']);
        $this->assertSame(3, $preview['rejected'][0]['row']);
        try {
            app(VehicleSpreadsheet::class)->persist($preview, User::factory()->create(['role' => User::ROLE_IT_ADMIN]), LtoRecord::query());
            $this->fail('A rejected report must not be saved.');
        } catch (ValidationException) {
            $this->assertDatabaseEmpty('lto_records');
        }
    }

    public function test_unknown_business_unit_cannot_use_an_account_default_or_forged_branch(): void
    {
        $rows = $this->rows();
        $rows[1][10] = 'UNKNOWN DEALERSHIP';
        $user = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'region' => 'CAMARINES SUR', 'branch' => 'LTO CamSur Department']);
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($rows), $user);
        $this->assertCount(1, $preview['rejected']);
        $this->assertStringContainsString('Business Unit', implode(' ', $preview['rejected'][0]['reasons']));
    }

    public function test_export_is_twelve_reimportable_columns_with_no_workflow_or_type_columns(): void
    {
        $this->assertCount(12, VehicleFields::exportDefinitions());
        $this->assertArrayNotHasKey('transmittal_type', VehicleFields::exportDefinitions());
        $this->assertArrayNotHasKey('yana_status', VehicleFields::exportDefinitions());
        $rows = $this->rows();
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($rows));
        $user = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
        $export = [VehicleFields::headers()];
        foreach (LtoRecord::orderBy('id')->get() as $record) {
            $export[] = VehicleFields::exportRow($record);
        }
        $roundtrip = app(VehicleSpreadsheet::class)->preview($this->workbook($export));
        $this->assertSame([], $roundtrip['rejected']);
        $this->assertSame(1.0, (float) $roundtrip['rows'][1]['values']['outstanding_balance']);
        $this->assertSame('Financing', $roundtrip['rows'][1]['values']['transmittal_type']);
    }

    public function test_missing_balance_column_rejects_legacy_or_incomplete_workbooks(): void
    {
        $rows = array_map(fn ($row) => array_slice($row, 0, 11), $this->rows());
        $this->expectException(ValidationException::class);
        app(VehicleSpreadsheet::class)->preview($this->workbook($rows));
    }

    public function test_legacy_records_export_and_reimport_without_inventing_bu_or_site_values(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($this->rows()));
        app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
        LtoRecord::query()->update(['bu' => null, 'site' => null, 'business_unit' => null]);
        $export = [VehicleFields::headers()];
        foreach (LtoRecord::orderBy('id')->get() as $record) {
            $export[] = VehicleFields::exportRow($record);
        }
        $this->assertNull($export[1][0]);
        $this->assertNull($export[1][1]);
        $roundtrip = app(VehicleSpreadsheet::class)->preview($this->workbook($export));
        $this->assertSame([], $roundtrip['rejected']);
        $this->assertNull($roundtrip['rows'][0]['values']['bu']);
        $this->assertNull($roundtrip['rows'][0]['values']['site']);
        $this->assertSame('MITSUBISHI PILI', $roundtrip['rows'][0]['values']['branch']);
    }

    public function test_formatted_numeric_identifiers_keep_their_leading_zeroes(): void
    {
        $file = $this->workbook($this->rows());
        $book = IOFactory::load($file->getRealPath());
        $sheet = $book->getActiveSheet();
        $sheet->setCellValue('G2', 12345);
        $sheet->getStyle('G2')->getNumberFormat()->setFormatCode('0000000');
        (new Xlsx($book))->save($file->getRealPath());
        $book->disconnectWorksheets();
        $preview = app(VehicleSpreadsheet::class)->preview($file);
        $this->assertSame('0012345', $preview['rows'][0]['values']['engine_no']);
    }

    private function rows(): array
    {
        $rows = [VehicleFields::headers()];
        foreach (['0', '1.00', '0.01', '₱1,234.50', ''] as $index => $balance) {
            $rows[] = ['CM01', 'CM01-Vehicle', '2026-11-12', 'L300 C/C 2.2D MT 2026', 'Polar White', sprintf('YANA-%03d', $index + 1), '0012345', '00012345678901234', $index ? 'TEST BANK' : null, 'Customer '.($index + 1), 'Mitsubishi CamSur', $balance];
        }

        return $rows;
    }

    private function workbook(array $rows, bool $metadata = false): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'yana-report-');
        $this->files[] = $path;
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Released Report LTO View');
        $sheet->fromArray($rows, null, 'A1', true);
        $sheet->getStyle('G2:H20')->getNumberFormat()->setFormatCode('@');
        if ($metadata) {
            $hidden = $book->createSheet()->setTitle('hiddenSheet');
            $hidden->setCellValue('A1', 'Dynamics metadata, never vehicle data');
            $hidden->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
        }
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'YANA Released Report.xlsx', null, null, true);
    }
}
