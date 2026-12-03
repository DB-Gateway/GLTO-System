<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\User;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleCatalog;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class VehicleReferenceGuidesTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'brand' => 'MG',
            'region' => 'NCR',
            'branch' => 'MG OTIS',
        ]));
    }

    public function test_template_download_has_one_branch_guide_and_no_vehicle_guide(): void
    {
        $book = $this->download();
        try {
            $this->assertSame(['Proposed template', 'Branch - Guide'], $book->getSheetNames());
            $this->assertSame('Proposed template', $book->getActiveSheet()->getTitle());
            $this->assertSame(VehicleFields::headers(), $book->getActiveSheet()->rangeToArray('A1:M1')[0]);
            $this->assertSame(array_fill(0, 13, null), $book->getActiveSheet()->rangeToArray('A2:M2')[0]);
            $this->assertSame([], $book->getActiveSheet()->getDataValidationCollection());
            $this->assertSame(['BRAND', 'BRANCH', 'AREA'], $book->getSheetByName('Branch - Guide')->rangeToArray('A4:C4')[0]);
            $this->assertNull($book->getSheetByName('Vehicle - Guide'));
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_branch_guide_contains_all_88_canonical_branches_and_their_areas(): void
    {
        $book = $this->download();
        try {
            $sheet = $book->getSheetByName('Branch - Guide');
            $rows = $sheet->rangeToArray('A5:C'.$sheet->getHighestDataRow());
            $this->assertCount(88, $rows);
            $this->assertCount(88, array_unique(array_column($rows, 1)));
            $expected = array_map(fn ($entry) => [
                VehicleBranches::brandLabel($entry['brand']), $entry['label'], $entry['region'],
            ], VehicleBranches::entries());
            $this->assertEqualsCanonicalizing($expected, $rows);
            $this->assertContains(['iCAR', 'iCAR MAKATI', 'NCR'], $rows);
            $this->assertContains(['iCAR', 'iCAR CEBU', 'CEBU'], $rows);
            $this->assertContains(['iCAR', 'iCAR DAVAO', 'DAVAO'], $rows);
            $this->assertContains(['MG', 'MG BOHOL', 'CEBU'], $rows);
            $this->assertContains(['MG', 'MG BUTUAN', 'CAGAYAN DE ORO'], $rows);
            $this->assertContains(['GEELY', 'GEELY TALISAY', 'CEBU'], $rows);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_guides_freeze_the_headers_and_identifiers_and_support_filtering_and_readable_wrapped_text(): void
    {
        $book = $this->download();
        try {
            $sheet = $book->getSheetByName('Branch - Guide');
            $this->assertSame('B5', $sheet->getFreezePane());
            $this->assertSame('A4:C'.$sheet->getHighestDataRow(), $sheet->getAutoFilter()->getRange());
            $this->assertFalse($sheet->getShowGridlines());
            $this->assertTrue($sheet->getStyle('A4')->getFont()->getBold());
            $this->assertGreaterThan(0, $sheet->getColumnDimension('B')->getWidth());

            $entry = $book->getSheetByName('Proposed template');
            foreach (['F2', 'G2', 'H2', 'F10000', 'G10000', 'H10000'] as $cell) {
                $this->assertSame('@', $entry->getStyle($cell)->getNumberFormat()->getFormatCode());
            }
            $this->assertSame('yyyy-mm-dd', $entry->getStyle('E2')->getNumberFormat()->getFormatCode());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_official_icar_palettes_replace_generic_colors_and_fuso_unpublished_colors_remain_empty(): void
    {
        $this->assertSame('ICAR', VehicleBrands::detectBrand('V23'));
        $this->assertSame('ICAR', VehicleBrands::detectBrand('iCAUR V27'));
        $this->assertSame('iCAR V23', VehicleCatalog::find('iCAR', 'V23')['name']);
        $this->assertSame('iCAR V23', VehicleCatalog::find('ICAR', 'iCAUR V23')['name']);
        $this->assertContains('Green', VehicleBrands::colorsForModel('ICAR', 'V23'));
        $this->assertNotContains('Pearl White', VehicleBrands::colorsForModel('ICAR', 'V23'));
        $this->assertContains('Auric Gold Yellow', VehicleBrands::colorsForModel('ICAR', 'iCAR V27'));
        $this->assertSame([], VehicleBrands::colorsForModel('FUSO', 'FUSO Canter FE71'));
        $this->assertSame([], VehicleBrands::colorsForModel('FUSO', 'Unknown FUSO truck'));
        $this->assertStringContainsString('cab/body color', VehicleCatalog::find('FUSO', 'Canter FE71')['notes']);
        $this->assertStringContainsString('dealer', VehicleCatalog::find('FUSO', 'Canter FE71')['notes']);

        $models = VehicleBrands::modelsByBrand(VehicleBranches::brands());
        foreach (VehicleBranches::brands() as $brand) {
            $this->assertNotEmpty($models[$brand], $brand.' must have a vehicle reference.');
        }
        $fe71 = collect($models['FUSO'])->firstWhere('name', 'FUSO Canter FE71');
        $this->assertSame([], $fe71['colors']);
    }

    public function test_supplemental_research_records_have_checked_dates_and_source_links_without_creating_fee_presets(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', VehicleCatalog::checkedAt());
        $models = VehicleCatalog::models();
        $this->assertNotEmpty($models);
        $seen = [];
        foreach ($models as $entry) {
            $this->assertSame(VehicleCatalog::checkedAt(), $entry['checked_at']);
            $this->assertContains($entry['brand'], VehicleBranches::brands());
            $this->assertNotEmpty($entry['name']);
            $this->assertNotEmpty($entry['notes']);
            $this->assertNotEmpty($entry['sources']);
            $identity = $entry['brand'].'|'.$entry['name'];
            $this->assertNotContains($identity, $seen);
            $seen[] = $identity;
            foreach ($entry['sources'] as $source) {
                $this->assertSame('https', parse_url($source, PHP_URL_SCHEME));
                $this->assertNotEmpty(parse_url($source, PHP_URL_HOST));
            }
        }

        $feeCount = ModelFeeReference::count();
        $book = $this->download();
        $book->disconnectWorksheets();
        $this->assertSame($feeCount, ModelFeeReference::count(), 'A reference download must not create fee presets.');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_downloaded_workbook_can_import_five_rows_and_ignores_both_reference_sheets(): void
    {
        $book = $this->download();
        $sheet = $book->getSheetByName('Proposed template');
        for ($index = 1; $index <= 5; $index++) {
            $row = $index + 1;
            $sheet->fromArray(['MG OTIS', 'NCR', 'MG 5', 'White', null, null, null, null, 'Guide Import Customer '.$index, 'For Request'], null, 'A'.$row);
            $sheet->setCellValueExplicit('E'.$row, Date::PHPToExcel(new \DateTime('2026-10-01')), DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit('F'.$row, str_pad((string) $index, 6, '0', STR_PAD_LEFT), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('G'.$row, '00000ENGINE'.$index, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('H'.$row, '00000VIN'.$index, DataType::TYPE_STRING);
        }
        $book->setActiveSheetIndex(1);
        $file = $this->file($book);

        $copy = IOFactory::load($file->getRealPath());
        try {
            $entry = $copy->getSheetByName('Proposed template');
            $this->assertSame('000001', $entry->getCell('F2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $entry->getCell('F2')->getDataType());
            $this->assertSame('00000ENGINE1', $entry->getCell('G2')->getValue());
            $this->assertSame('00000VIN1', $entry->getCell('H2')->getValue());
        } finally {
            $copy->disconnectWorksheets();
        }

        $this->from(route('lto.index'))->post(route('lto.import'), ['file' => $file])
            ->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('vehicle_import_errors')
            ->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', [
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR',
            'cs_no' => '000001', 'engine_no' => '00000ENGINE1', 'chassis_no' => '00000VIN1',
            'customer' => 'Guide Import Customer 1',
        ]);
        $this->assertSame('2026-10-01', LtoRecord::where('cs_no', '000001')->firstOrFail()->release_date->format('Y-m-d'));
        $this->assertDatabaseEmpty('payment_requests');
    }

    private function modelRow(Worksheet $sheet, string $brand, string $name): ?int
    {
        for ($row = 5; $row <= $sheet->getHighestDataRow(); $row++) {
            if (VehicleBrands::normalize($sheet->getCell('A'.$row)->getValue()) === $brand && $sheet->getCell('B'.$row)->getValue() === $name) {
                return $row;
            }
        }

        return null;
    }

    private function download(): Spreadsheet
    {
        $response = $this->get(route('lto.template'))->assertOk()->assertDownload('GLS_Proposed_Template.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'vehicle-reference-guide-');
        $this->temporaryFiles[] = $path;
        file_put_contents($path, $response->streamedContent());

        return IOFactory::load($path);
    }

    private function file(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'vehicle-reference-import-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
