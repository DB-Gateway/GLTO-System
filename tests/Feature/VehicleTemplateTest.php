<?php

namespace Tests\Feature;

use App\Models\AreaTransferRequest;
use App\Models\ImportedRegistrationDocument;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Support\ExportFilename;
use App\Support\VehicleBranches;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VehicleTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Manila']);
        $this->travelTo(Carbon::create(2026, 10, 16, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'brand' => 'MG',
            'region' => 'NCR',
            'branch' => 'MG OTIS',
        ]));
    }

    public function test_vehicle_can_be_created_with_a_brand_and_ignores_operational_overrides(): void
    {
        $this->post(route('lto.store'), [...$this->payload(),
            'yana_status' => 'Closed',
            'status' => 'Completed', 'processor_type' => 'outsource',
            'processor_name' => 'FORGED PROCESSOR', 'payment_method' => 'Petty Cash',
            'lto_fee' => 1, 'pnp_fee' => 2, 'misc_fee' => 3,
            'plate_assignment' => 'FORGED PLATE', 'remarks' => 'FORGED REMARK',
            'request_series_code' => 'FORGED SERIES',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::sole();
        $this->assertSame('MG OTIS', $record->branch);
        $this->assertSame('MG 5 CVT', $record->model);
        $this->assertSame('Pearl White', $record->color);
        $this->assertSame('2026-10-01', $record->release_date->format('Y-m-d'));
        $this->assertSame('000042', $record->cs_no);
        $this->assertSame('0000012345', $record->engine_no);
        $this->assertSame('0000VIN1234567890', $record->chassis_no);
        $this->assertSame('VEHICLE CUSTOMER', $record->customer);
        $this->assertSame('MG', $record->brand);
        $this->assertSame('NCR', $record->region);
        $this->assertSame('Mg NCR 10 001 26', $record->request_series_code);
        $this->assertSame('Encoded', $record->status);
        $this->assertSame('For Request', $record->yana_status);
        $this->assertNotSame('FORGED PROCESSOR', $record->processor_name);
        $this->assertNotSame('outsource', $record->processor_type);
        $this->assertNotSame('Petty Cash', $record->payment_method);
        $this->assertNotSame('1.00', $record->lto_fee);
        $this->assertSame('FORGED PLATE', $record->plate_assignment);
        $this->assertNull($record->remarks);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_optional_vehicle_fields_can_be_empty(): void
    {
        $this->post(route('lto.store'), [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'cs_no' => 'OPTIONAL-001', 'customer' => 'CUSTOMER',
        ])->assertSessionHasNoErrors();

        $record = LtoRecord::sole();
        $this->assertNull($record->color);
        $this->assertNull($record->release_date);
        $this->assertNull($record->engine_no);
        $this->assertNull($record->chassis_no);
        $this->assertSame('For Request', $record->yana_status);
        $this->assertNotEmpty($record->request_series_code);
    }

    public function test_invalid_explicit_regions_are_rejected_on_create_and_edit(): void
    {
        $this->post(route('lto.store'), [...$this->payload(), 'region' => 'UNKNOWN'])
            ->assertSessionHasErrors('region');
        $this->assertDatabaseEmpty('lto_records');

        $record = $this->legacyRecord();
        $this->put(route('lto.update', $record), [
            ...$this->payload(), 'region' => 'UNKNOWN', 'customer' => 'REJECTED CUSTOMER',
        ])->assertSessionHasErrors('region');
        $this->assertSame('NCR', $record->fresh()->region);
        $this->assertSame('VEHICLE CUSTOMER', $record->fresh()->customer);
    }

    #[DataProvider('viewOnlyVehicleRoles')]
    public function test_dealer_accounts_cannot_encode_vehicles_even_inside_their_scope(string $role): void
    {
        $user = User::factory()->create([
            'role' => $role, 'status' => 'active', 'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS',
        ]);
        LtoRecord::create([
            'brand' => 'MG', 'region' => 'SOUTH LUZON', 'branch' => 'MG BATANGAS',
            'model' => 'Another Model', 'customer' => 'ANOTHER CUSTOMER', 'cs_no' => 'OTHER-SCOPE-001',
        ]);

        $this->actingAs($user)->post(route('lto.store'), $this->payload())
            ->assertForbidden();

        $this->assertDatabaseMissing('lto_records', ['cs_no' => '000042']);
        $this->get(route('lto.index'))->assertOk()->assertDontSee('ANOTHER CUSTOMER');
    }

    public static function viewOnlyVehicleRoles(): array
    {
        return [
            'dealer' => [User::ROLE_DEALERS],
        ];
    }

    #[DataProvider('requiredFields')]
    public function test_template_identity_fields_are_required(string $field): void
    {
        $payload = $this->payload();
        unset($payload[$field]);
        $this->post(route('lto.store'), $payload)->assertSessionHasErrors($field);
        $this->assertDatabaseEmpty('lto_records');
    }

    public static function requiredFields(): array
    {
        return array_map(fn ($field) => [$field], ['brand', 'branch', 'region', 'model', 'cs_no', 'customer']);
    }

    public function test_edit_updates_template_fields_without_modifying_existing_operational_or_payment_data(): void
    {
        $record = $this->legacyRecord();
        [$payment, $item] = $this->paymentFor($record);
        $before = $record->getRawOriginal();
        $paymentBefore = $payment->getRawOriginal();
        $itemBefore = $item->getRawOriginal();

        $this->put(route('lto.update', $record), [...$this->payload(),
            'color' => 'Red', 'customer' => 'UPDATED CUSTOMER',
            'status' => 'Encoded', 'processor_name' => 'FORGED',
            'processor_type' => 'in_house', 'payment_method' => 'Check',
            'lto_fee' => 0, 'lto_code' => 'FORGED', 'remarks' => 'FORGED',
            'request_series_code' => 'FORGED',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.show', $record));

        $record->refresh();
        $this->assertSame('Red', $record->color);
        $this->assertSame('UPDATED CUSTOMER', $record->customer);
        foreach ($this->legacyFields() as $field) {
            $this->assertSame($before[$field], $record->getRawOriginal($field), "Existing {$field} must be preserved.");
        }
        $this->assertSame($paymentBefore, $payment->fresh()->getRawOriginal());
        $this->assertSame($itemBefore, $item->fresh()->getRawOriginal());
    }

    public function test_vehicle_forms_and_displays_use_the_template_fields(): void
    {
        $record = $this->legacyRecord();
        $fields = ['brand', 'branch', 'region', 'model', 'color', 'release_date', 'cs_no', 'engine_no', 'chassis_no', 'customer', 'yana_status', 'mv_file_no', 'plate_assignment', 'address'];
        $removed = ['item_no', 'docs_received_date', 'status', 'processor_name', 'processor_type',
            'payment_method', 'lto_fee', 'pnp_fee', 'misc_fee', 'lto_code', 'remarks'];

        foreach ([route('lto.create'), route('lto.edit', $record)] as $url) {
            $response = $this->get($url)->assertOk();
            foreach ($fields as $field) {
                $response->assertSee('name="'.$field.'"', false);
            }
            foreach ($removed as $field) {
                $response->assertDontSee('name="'.$field.'"', false);
            }
        }
        foreach ([route('lto.index'), route('lto.show', $record)] as $url) {
            $this->get($url)->assertOk()->assertSee('Pearl White')
                ->assertDontSee('LEGACY SECRET PROCESSOR')
                ->assertDontSee('LEGACY SECRET REMARK')
                ->assertDontSee('LEGACY SECRET LTO CODE');
        }
    }

    public function test_xlsx_import_selects_proposed_template_and_upserts_without_touching_payment_snapshots(): void
    {
        $record = $this->legacyRecord();
        [$payment, $item] = $this->paymentFor($record);
        $before = $record->getRawOriginal();
        $paymentBefore = $payment->getRawOriginal();
        $itemBefore = $item->getRawOriginal();
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Unrelated active sheet')->fromArray([
            ['BRANCH', 'MODEL', 'COLOR', 'CS NO', 'CUSTOMER NAME'],
            ['Wrong Branch', 'Wrong Model', 'Wrong Color', 'WRONG-001', 'WRONG CUSTOMER'],
        ]);
        $sheet = $book->createSheet();
        $sheet->setTitle('Proposed template');
        $sheet->fromArray([
            self::HEADERS,
            ['MG OTIS', 'NCR', 'MG 5 CVT', 'Blue', Date::PHPToExcel(new \DateTime('2026-09-04')), 42, 12345, '0000VIN1234567890', 'LAST IMPORTED CUSTOMER', 'For Request'],
        ]);
        $sheet->getStyle('F2')->getNumberFormat()->setFormatCode('000000');
        $sheet->getStyle('G2')->getNumberFormat()->setFormatCode('0000000000');
        $sheet->setCellValueExplicit('H2', '0000VIN1234567890', DataType::TYPE_STRING);
        $this->completeImportSheet($sheet);
        $book->setActiveSheetIndex(0);
        $file = $this->xlsx($book);

        $this->import($file);
        $this->assertDatabaseCount('lto_records', 5);
        $record->refresh();
        $this->assertSame('LAST IMPORTED CUSTOMER', $record->customer);
        $this->assertSame('Blue', $record->color);
        $this->assertSame('2026-09-04', $record->release_date->format('Y-m-d'));
        $this->assertSame('000042', $record->cs_no);
        $this->assertSame('0000012345', $record->engine_no);
        $this->assertSame('0000VIN1234567890', $record->chassis_no);
        foreach ($this->legacyFields() as $field) {
            $this->assertSame($before[$field], $record->getRawOriginal($field), "Import must preserve {$field}.");
        }
        $this->assertSame($paymentBefore, $payment->fresh()->getRawOriginal());
        $this->assertSame($itemBefore, $item->fresh()->getRawOriginal());
    }

    public function test_xlsx_import_accepts_the_workbook_headings_and_preserves_string_identifiers(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            [...self::HEADERS, 'PROCESSOR NAME', 'LTO FEE', 'REQUEST SERIES CODE'],
            ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-01', '000007', '0000123', '0000VIN', 'EXCEL CUSTOMER',
                'For Request', 'FORGED PROCESSOR', 1, 'FORGED SERIES'],
        ]);
        $this->completeImportSheet($book->getActiveSheet());
        $this->import($this->xlsx($book));

        $this->assertDatabaseCount('lto_records', 5);
        $record = LtoRecord::where('cs_no', '000007')->firstOrFail();
        $this->assertSame('000007', $record->cs_no);
        $this->assertSame('0000123', $record->engine_no);
        $this->assertSame('0000VIN', $record->chassis_no);
        $this->assertSame('White', $record->color);
        $this->assertSame('2026-10-01', $record->release_date->format('Y-m-d'));
        $this->assertSame('Mg NCR 10 001 26', $record->request_series_code);
        $this->assertSame('Encoded', $record->status);
        $this->assertSame('For Request', $record->yana_status);
        $this->assertNotSame('FORGED PROCESSOR', $record->processor_name);
        $this->assertNotSame('1.00', $record->lto_fee);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_import_accepts_status_uploaded_and_ignores_current_workflow_status(): void
    {
        $headers = self::HEADERS;
        $headers[9] = 'STATUS UPLOADED';
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            [...$headers, 'CURRENT STATUS'],
            ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-01', 'STATUS-IMPORT', '', '', 'STATUS CUSTOMER',
                'For Request', 'Registered'],
        ]);
        $this->completeImportSheet($book->getActiveSheet());
        $this->import($this->xlsx($book));

        $this->assertDatabaseHas('lto_records', [
            'cs_no' => 'STATUS-IMPORT', 'yana_status' => 'For Request', 'status' => 'Encoded',
        ]);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_import_rejects_a_file_without_vehicle_template_headers(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['Name', 'Amount'], ['Example', 100]]);
        $file = $this->xlsx($book);
        $response = $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $file]);

        $response->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), 'template columns'));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_multi_sheet_import_requires_proposed_template_instead_of_importing_an_arbitrary_sheet(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Other sheet')->fromArray([
            self::HEADERS,
            ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-01', 'WRONG-001', '', '', 'WRONG CUSTOMER', 'For Request'],
        ]);
        $book->createSheet()->setTitle('Another sheet');

        $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $this->xlsx($book)])
            ->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), 'Proposed template'));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_color_search_and_branch_filter_return_matching_vehicles_in_both_list_and_export(): void
    {
        $matching = $this->legacyRecord();
        LtoRecord::create([...$this->payload(), 'cs_no' => 'OTHER-COLOR', 'brand' => 'MG', 'region' => 'NCR', 'color' => 'Blue']);
        LtoRecord::create([...$this->payload(), 'cs_no' => 'OTHER-BRANCH', 'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG LAS PIÑAS']);
        $filters = ['search' => 'Pearl White', 'branch' => 'MG OTIS'];

        $this->get(route('lto.index', $filters))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [$matching->id]);
        $response = $this->get(route('lto.export', [...$filters, 'format' => 'xlsx']))->assertOk();
        $rows = $this->xlsxRows($response->streamedContent());
        $this->assertCount(2, $rows);
        $this->assertSame('000042', $rows[1][5]);
        $this->assertSame('Pearl White', $rows[1][3]);
    }

    public function test_brand_filter_applies_to_table_counts_and_export(): void
    {
        $matching = $this->legacyRecord();
        LtoRecord::create([...$this->payload(), 'cs_no' => 'HONDA-001', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR']);
        $filters = ['brand' => 'MG', 'branch' => 'MG OTIS'];

        $this->get(route('lto.index', $filters))->assertOk()
            ->assertViewHas('brands', fn ($brands) => $brands->contains('MG') && $brands->contains('HONDA'))
            ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === [$matching->id])
            ->assertViewHas('totalUnits', 1)
            ->assertSeeText('Brand: MG')
            ->assertSee('brand=MG', false);

        $rows = $this->xlsxRows($this->get(route('lto.export', [...$filters, 'format' => 'xlsx']))
            ->assertOk()->streamedContent());
        $this->assertCount(2, $rows);
        $this->assertSame('000042', $rows[1][5]);
    }

    public function test_oversized_sheets_are_rejected_before_any_partial_import(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([
            self::HEADERS,
            ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-01', 'EARLY-001', '', '', 'EARLY CUSTOMER', 'For Request'],
        ]);
        $book->getActiveSheet()->setCellValue('F100001', 'OUTSIDE-IMPORT-LIMIT');

        $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $this->xlsx($book)])
            ->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), '100,000 rows'));
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_dealer_exports_follow_the_same_area_visibility_as_the_list(): void
    {
        $visible = $this->legacyRecord();
        $otherBranch = LtoRecord::create([...$this->payload(), 'cs_no' => 'OTHER-BRANCH', 'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG LAS PIÑAS']);
        $otherBrand = LtoRecord::create([...$this->payload(), 'cs_no' => 'OTHER-BRAND', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR']);
        $otherRegion = LtoRecord::create([...$this->payload(), 'cs_no' => 'OTHER-REGION', 'brand' => 'MG', 'region' => 'SOUTH LUZON', 'branch' => 'MG BATANGAS']);

        $visibleIds = [$visible->id, $otherBranch->id, $otherBrand->id];
        $this->actingAs(User::factory()->create(['role' => User::ROLE_DEALERS, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS']));
        $this->get(route('lto.index', ['sort_by' => 'id', 'sort_order' => 'asc']))->assertOk()
            ->assertViewHas('records', fn ($records) => $records->pluck('id')->all() === $visibleIds);
        $response = $this->get(route('lto.export', ['format' => 'xlsx']))->assertOk();
        $rows = $this->xlsxRows($response->streamedContent());
        $this->assertCount(count($visibleIds) + 1, $rows);
        $this->assertSame('000042', $rows[1][5]);
        $this->assertContains('OTHER-BRAND', array_column($rows, 5));
        $this->assertNotContains('OTHER-REGION', array_column($rows, 5));
        $this->get(route('lto.show', $otherBrand))->assertOk();
        $this->get(route('lto.show', $otherRegion))->assertNotFound();
        $this->get(route('lto.edit', $otherRegion))->assertForbidden();
    }

    public function test_template_keeps_import_columns_and_exports_use_registration_columns(): void
    {
        $record = $this->legacyRecord();
        $record->update(['created_by' => auth()->id()]);
        $template = $this->get(route('lto.template'))->assertOk();
        $this->assertSame([...self::HEADERS, 'MV FILE / FILE NO', 'PLATE NUMBER', 'ADDRESS'], $this->xlsxRows($template->streamedContent())[0]);

        $xlsx = $this->get(route('lto.export', ['format' => 'xlsx']))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'vehicle-export-');
        try {
            file_put_contents($path, $xlsx->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame('Proposed template', $sheet->getTitle());
            $this->assertSame(['BRANCH', 'REGION PROCESSED', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'MV FILE / FILE NO', 'PLATE NUMBER', 'ADDRESS', 'OR', 'CR', 'PHYSICAL PLATE', 'CURRENT STATUS'], $sheet->rangeToArray('A1:P1')[0]);
            $this->assertSame('P', $sheet->getHighestDataColumn());
            $this->assertSame('000042', $sheet->getCell('F2')->getFormattedValue());
            $this->assertSame('0000012345', $sheet->getCell('G2')->getFormattedValue());
            $this->assertSame('0000VIN1234567890', $sheet->getCell('H2')->getFormattedValue());
            $this->assertSame($record->color, $sheet->getCell('D2')->getValue());
            $this->assertSame('No', $sheet->getCell('M2')->getValue());
            $this->assertSame('No', $sheet->getCell('N2')->getValue());
            $this->assertSame('No', $sheet->getCell('O2')->getValue());
            $this->assertSame('RFP Registration', $sheet->getCell('P2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_template_has_no_watermark_and_formats_identifier_columns(): void
    {
        $contents = $this->get(route('lto.template'))->assertOk()->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'vehicle-theme-');
        try {
            file_put_contents($path, $contents);
            $book = IOFactory::load($path);
            try {
                $sheet = $book->getActiveSheet();
                $this->assertSame('', $sheet->getBackgroundImage());
                $this->assertSame('172033', $sheet->getStyle('A1')->getFill()->getStartColor()->getRGB());
                $this->assertSame('@', $sheet->getStyle('F2')->getNumberFormat()->getFormatCode());
                $this->assertSame('@', $sheet->getStyle('H26')->getNumberFormat()->getFormatCode());
                $this->assertSame('yyyy-mm-dd', $sheet->getStyle('E2')->getNumberFormat()->getFormatCode());
                $this->assertSame(array_fill(0, 13, null), $sheet->rangeToArray('A2:M2')[0]);
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_all_roles_export_uploaded_and_current_status_separately_in_vehicle_and_visible_table_exports(): void
    {
        $staff = auth()->user();
        $cases = [
            'AVAILABLE' => [[], null, 'RFP Registration'],
            'PENDING' => [[], ['LTO Registration Fees', 'For Approval'], 'On Going Registration'],
            'ONGOING' => [[], ['LTO Registration Fees', 'Approved'], 'On Going Registration'],
            'SHORT' => [['status' => 'Closed', 'yana_status' => 'Closed'], ['LTO Fees - Short Payment', 'Processing'], 'RFP Short Registration'],
            'COMPLETED' => [[], ['LTO Registration Fees', 'Closed'], 'Registered'],
            'CANCELLED' => [[], ['LTO Registration Fees', 'Cancelled'], 'RFP Registration'],
            'PAID-SHORT' => [['status' => 'Closed', 'yana_status' => 'Closed'], ['LTO Fees - Short Payment', 'Paid'], 'Registered'],
            'IMPORTED-MISSING-DOCUMENTS' => [['status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now()], null, 'On Going Registration'],
            'IMPORTED-COMPLETE-DOCUMENTS' => [['status' => 'Closed', 'yana_status' => 'Closed', 'imported_closed_at' => now()], null, 'Registered'],
            'TRANSFER' => [['transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL], null, 'Registration Transfer'],
            'TRANSFER-SHORT' => [['status' => 'Closed', 'yana_status' => 'Closed', 'transfer_status' => AreaTransferRequest::STATUS_AWAITING_APPROVAL], ['LTO Fees - Short Payment', 'Processing'], 'Registration Transfer'],
            'TRANSFER-REJECTED' => [['transfer_status' => AreaTransferRequest::STATUS_REJECTED], ['LTO Registration Fees', 'Approved'], 'On Going Registration'],
            'TRANSFER-COMPLETED' => [['status' => 'Closed', 'yana_status' => 'Closed', 'transfer_status' => 'Transferred'], null, 'Registered'],
            'LEGACY-UNKNOWN-UPLOADED' => [['yana_status' => null], ['LTO Registration Fees', 'Approved'], 'On Going Registration'],
        ];
        $expectedUploaded = [];
        $expectedCurrent = [];
        foreach ($cases as $csNo => [$attributes, $request, $label]) {
            $record = LtoRecord::create(array_replace($this->payload(), [
                'cs_no' => $csNo, 'status' => 'Encoded', 'created_by' => $staff->id,
            ], $attributes));
            if ($request) {
                $rfp = PaymentRequest::create([
                    'rfp_number' => 'EXPORT-'.$csNo, 'request_type' => $request[0], 'status' => $request[1],
                    'brand' => 'MG', 'from_region' => 'NCR', 'requested_by' => $staff->id, 'total_amount' => 100,
                ]);
                $rfp->items()->create(['lto_record_id' => $record->id, 'item_description' => 'Fee', 'amount' => 100]);
            }
            if ($csNo === 'IMPORTED-COMPLETE-DOCUMENTS') {
                foreach (array_keys(ImportedRegistrationDocument::TYPES) as $type) {
                    $record->importedRegistrationDocuments()->create([
                        'document_type' => $type, 'disk' => 'local', 'path' => "exports/{$type}.pdf",
                        'original_name' => "{$type}.pdf", 'mime_type' => 'application/pdf', 'size' => 100,
                        'uploaded_by' => $staff->id,
                    ]);
                }
            }
            $expectedUploaded[$csNo] = $record->yana_status;
            $expectedCurrent[$csNo] = $label;
        }

        foreach (User::getRoles() as $role) {
            $viewer = $role === User::ROLE_LTO_STAFF ? $staff : User::factory()->create([
                'role' => $role, 'status' => 'active', 'region' => 'NCR',
            ]);
            $this->actingAs($viewer);
            $response = $this->get(route('lto.index', ['per_page' => 100, 'sort_by' => 'id', 'sort_order' => 'asc']))->assertOk();
            $document = new \DOMDocument;
            $previous = libxml_use_internal_errors(true);
            try {
                $document->loadHTML($response->getContent());
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            $xpath = new \DOMXPath($document);
            $headers = [
                $xpath->evaluate('string(//th[@data-sort-field="region"]/@data-export-value)'),
                $xpath->evaluate('string(//table[@id="unifiedProcessingTable"]/@data-export-or-label)'),
                $xpath->evaluate('string(//table[@id="unifiedProcessingTable"]/@data-export-cr-label)'),
                $xpath->evaluate('string(//table[@id="unifiedProcessingTable"]/@data-export-physical-plate-label)'),
                $xpath->evaluate('string(//table[@id="unifiedProcessingTable"]/@data-export-current-status-label)'),
            ];
            $this->assertSame(['REGION PROCESSED', 'OR', 'CR', 'PHYSICAL PLATE', 'CURRENT STATUS'], $headers, $role);
            $this->assertSame(12, $xpath->query('//table[@id="unifiedProcessingTable"]/thead/tr/th[not(@data-export-ignore)]')->length, $role);
            $this->assertSame(1, $xpath->query('//table[@id="unifiedProcessingTable"]/thead/tr/th[@data-sort-field="yana_status"][@data-export-ignore]')->length, $role);
            $tableRows = [$headers];
            foreach ($xpath->query('//tr[@data-row-kind="unit"]') as $row) {
                $this->assertSame(1, $xpath->query('td[@data-vehicle-field="yana_status"][@data-export-ignore]', $row)->length, $role);
                $tableRows[] = [
                    'NCR',
                    $row->getAttribute('data-export-or'),
                    $row->getAttribute('data-export-cr'),
                    $row->getAttribute('data-export-physical-plate'),
                    $row->getAttribute('data-export-current-status'),
                ];
            }
            $this->assertSame(array_values($expectedCurrent), array_column(array_slice($tableRows, 1), 4), $role);
            $download = $this->post(route('lto.export.table'), ['rows' => $tableRows])->assertOk();
            $expectedTableRows = array_map(fn ($row) => array_map(fn ($value) => $value === '' ? null : $value, $row), $tableRows);
            $this->assertSame($expectedTableRows, $this->xlsxRows($download->streamedContent()), $role);

            $rows = $this->xlsxRows($this->get(route('lto.export'))->assertOk()->streamedContent());
            $this->assertSame('REGION PROCESSED', $rows[0][1], $role);
            $this->assertSame('OR', $rows[0][12], $role);
            $this->assertSame('CR', $rows[0][13], $role);
            $this->assertSame('PHYSICAL PLATE', $rows[0][14], $role);
            $this->assertSame('CURRENT STATUS', $rows[0][15], $role);
            $this->assertNotContains('STATUS UPLOADED', $rows[0], $role);
            $this->assertSame($expectedCurrent, array_column(array_slice($rows, 1), 15, 5), $role);
            $orByCs = array_column(array_slice($rows, 1), 12, 5);
            $crByCs = array_column(array_slice($rows, 1), 13, 5);
            $plateByCs = array_column(array_slice($rows, 1), 14, 5);
            $this->assertSame('Yes', $orByCs['IMPORTED-COMPLETE-DOCUMENTS'], $role);
            $this->assertSame('Yes', $crByCs['IMPORTED-COMPLETE-DOCUMENTS'], $role);
            $this->assertSame('No', $orByCs['AVAILABLE'], $role);
            $this->assertSame('No', $crByCs['AVAILABLE'], $role);
            $this->assertSame('No', $plateByCs['AVAILABLE'], $role);
        }
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'ONGOING', 'yana_status' => 'For Request']);
    }

    public function test_branch_presets_are_on_the_website_and_the_workbook_has_two_consolidated_reference_guides(): void
    {
        $response = $this->get(route('lto.index'))->assertOk()->assertSee('Minimum 5 importing requests');
        foreach (VehicleBranches::entries() as $entry) {
            $response->assertSee($entry['label'])->assertSee($entry['region']);
        }
        $path = tempnam(sys_get_temp_dir(), 'vehicle-branch-guide-');
        try {
            file_put_contents($path, $this->get(route('lto.template'))->assertOk()->streamedContent());
            $book = IOFactory::load($path);
            try {
                $sheet = $book->getActiveSheet();
                $this->assertSame([], $sheet->getDataValidationCollection());
                $this->assertNull($book->getSheetByName('Guide - Branches'));
                $this->assertNull($book->getNamedRange('VehicleBranchOptions'));
                $this->assertSame(array_fill(0, 13, null), $sheet->rangeToArray('A2:M2')[0]);
                $this->assertSame(['Proposed template', 'Branch - Guide'], $book->getSheetNames());
                $this->assertNotNull($book->getSheetByName('Branch - Guide'));
                $this->assertNull($book->getSheetByName('Vehicle - Guide'));
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_import_rejects_other_formats_and_disguised_workbooks(): void
    {
        foreach (['vehicles.csv', 'vehicles.txt', 'vehicles.xls', 'vehicles.xlsx'] as $name) {
            $this->from(route('lto.index'))->post(route('lto.import'), [
                'file' => UploadedFile::fake()->createWithContent($name, "BRANCH,MODEL,CS NO,CUSTOMER NAME\nBranch,Model,001,Customer\n"),
            ])->assertRedirect(route('lto.index'))
                ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), '.xlsx'));
        }
        $book = new Spreadsheet;
        $valid = $this->xlsx($book);
        $this->post(route('lto.import'), [
            'file' => UploadedFile::fake()->createWithContent('renamed.csv', file_get_contents($valid->getRealPath())),
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), '.xlsx'));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_all_excel_downloads_share_the_template_theme_without_watermarks(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'excel-theme-');
        try {
            foreach (['template', 'empty_export', 'populated_export'] as $case) {
                if ($case === 'populated_export') {
                    $this->legacyRecord()->update(['created_by' => auth()->id()]);
                }
                $route = $case === 'template' ? 'lto.template' : 'lto.export';
                file_put_contents($path, $this->followingRedirects()->get(route($route))->assertOk()->streamedContent());
                $book = IOFactory::load($path);
                try {
                    $sheet = $book->getActiveSheet();
                    $this->assertSame('', $sheet->getBackgroundImage());
                    $this->assertCount(0, $sheet->getDrawingCollection());
                    $this->assertSame('Calibri', $book->getDefaultStyle()->getFont()->getName());
                    $this->assertSame('172033', $sheet->getStyle('I1')->getFill()->getStartColor()->getRGB());
                    $this->assertSame('FFFFFF', $sheet->getStyle('I1')->getFont()->getColor()->getRGB());
                    $this->assertSame('DC2626', $sheet->getStyle('I1')->getBorders()->getBottom()->getColor()->getRGB());
                    $this->assertSame(36.0, $sheet->getRowDimension(1)->getRowHeight());
                    $this->assertSame(32.0, $sheet->getColumnDimension('I')->getWidth());
                    $this->assertSame('C2', $sheet->getFreezePane());
                    $this->assertFalse($sheet->getShowGridlines());
                    $this->assertSame('landscape', $sheet->getPageSetup()->getOrientation());
                    $lastRow = match ($case) {
                        'template' => 26,
                        'empty_export' => 1,
                        default => 2,
                    };
                    $lastColumn = $case === 'template' ? 'M' : 'N';
                    $this->assertSame('A1:'.$lastColumn.$lastRow, $sheet->getAutoFilter()->getRange());
                    $this->assertSame('172033', $sheet->getStyle($lastColumn.'1')->getFill()->getStartColor()->getRGB());
                    if ($lastRow > 1) {
                        $this->assertSame('172033', $sheet->getStyle('A2')->getFont()->getColor()->getRGB());
                        $this->assertSame('hair', $sheet->getStyle('A2')->getBorders()->getBottom()->getBorderStyle());
                    }
                    if ($case === 'populated_export') {
                        $this->assertSame('000042', $sheet->getCell('F2')->getValue());
                        $this->assertSame(2, $sheet->getHighestDataRow());
                    }
                } finally {
                    $book->disconnectWorksheets();
                }
            }
        } finally {
            unlink($path);
        }
    }

    public function test_all_roles_get_vehicle_excel_exports_and_only_staff_get_the_import_template(): void
    {
        foreach (User::getRoles() as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']));
            $this->get(route('lto.index'))->assertOk()->assertDontSee('CSV')->assertSee('data-export-table', false);
            $this->get(route('lto.export'))->assertOk()
                ->assertDownload(ExportFilename::make('Vehicles', auth()->user()));
            if ($role === User::ROLE_LTO_STAFF) {
                $this->get(route('lto.index'))->assertSee('Download the Proposed template');
                $this->get(route('lto.template'))->assertOk()->assertDownload('GLS_Proposed_Template.xlsx');
            } else {
                $this->get(route('lto.index'))->assertDontSee('Download the Proposed template');
                $this->get(route('lto.template'))->assertForbidden();
            }
            $this->getJson(route('lto.export', ['format' => 'csv']))->assertUnprocessable();
        }
    }

    private function payload(): array
    {
        return ['brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5 CVT', 'color' => 'Pearl White',
            'release_date' => '2026-10-01', 'cs_no' => '000042', 'engine_no' => '0000012345',
            'chassis_no' => '0000VIN1234567890', 'customer' => 'VEHICLE CUSTOMER', 'yana_status' => 'For Request'];
    }

    private function legacyRecord(): LtoRecord
    {
        return LtoRecord::create([...$this->payload(), 'brand' => 'MG', 'region' => 'NCR',
            'request_series_code' => 'Mg NCR 10 008 26', 'status' => 'Funds Requested',
            'processor_type' => 'outsource', 'processor_name' => 'LEGACY SECRET PROCESSOR',
            'payment_method' => 'Petty Cash', 'check_pay_to' => 'Legacy Payee',
            'lto_fee' => 700, 'pnp_fee' => 200, 'misc_fee' => 150,
            'lto_code' => 'LEGACY SECRET LTO CODE', 'plate_assignment' => 'ABC1234',
            'remarks' => 'LEGACY SECRET REMARK'])->fresh();
    }

    private function legacyFields(): array
    {
        return ['brand', 'region', 'request_series_code', 'status', 'processor_type', 'processor_name',
            'payment_method', 'check_pay_to', 'lto_fee', 'pnp_fee', 'misc_fee', 'total_fee',
            'lto_code', 'plate_assignment', 'remarks'];
    }

    private function paymentFor(LtoRecord $record): array
    {
        $payment = PaymentRequest::create(['rfp_number' => 'RFP-PRESERVED', 'brand' => 'MG',
            'from_region' => 'NCR', 'total_amount' => 1050, 'rate_snapshot' => ['lto_fee' => 700],
            'status' => 'Approved', 'request_series_code' => $record->request_series_code]);
        $item = $payment->items()->create(['lto_record_id' => $record->id, 'amount' => 1050,
            'item_description' => 'Original payment description',
            'unit_snapshot' => ['customer' => 'Original Snapshot Customer', 'color' => 'Original Snapshot Color', 'cs_no' => '000042']]);

        return [$payment->fresh(), $item->fresh()];
    }

    private function import(UploadedFile $file): void
    {
        $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $file])
            ->assertSessionHasNoErrors()->assertSessionHas('success')->assertSessionMissing('error')
            ->assertSessionMissing('vehicle_import_errors');
    }

    private function completeImportSheet(Worksheet $sheet): void
    {
        for ($row = $sheet->getHighestDataRow() + 1; $row <= 6; $row++) {
            $sheet->fromArray(['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-01',
                'TEMPLATE-IMPORT-'.$row, 'ENGINE-'.$row, 'CHASSIS-'.$row, 'IMPORT CUSTOMER '.$row, 'For Request'], null, 'A'.$row);
        }
    }

    private function xlsx(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'vehicle-template-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function xlsxRows(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'vehicle-rows-');
        try {
            file_put_contents($path, $contents);
            $book = IOFactory::load($path);
            try {
                return $book->getActiveSheet()->toArray();
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            unlink($path);
        }
    }
}
