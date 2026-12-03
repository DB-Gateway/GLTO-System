<?php

namespace Tests\Feature;

use App\Models\FeeModelAlias;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Services\FeeTemplateImportExportService;
use App\Services\LtoRequestWorkflow;
use App\Services\VehicleFeeCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class FeeYanaAliasWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        ModelFeeReference::updateOrCreate(['brand' => 'HONDA', 'model' => 'BR-V 1.5 S CVT', 'region' => 'NCR'], [
            'lto_fee' => 8000, 'pnp_fee' => 200, 'misc_fee' => 150, 'lto_convenience_fee' => 60,
            'convenience_fee' => 60, 'use_model_fees' => true, 'has_row_pnp_misc_override' => true,
            'is_custom_imported' => true,
        ]);
        ModelFeeReference::updateOrCreate(['brand' => 'MG', 'model' => 'MG5 1.5L AT Core Gas', 'region' => 'NCR'], [
            'lto_fee' => 11817.18, 'pnp_fee' => 200, 'misc_fee' => 150, 'lto_convenience_fee' => 60,
            'convenience_fee' => 60, 'use_model_fees' => true, 'is_custom_imported' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function test_signed_export_roundtrips_variant_edits_without_changing_other_brands(): void
    {
        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $this->assertSame('LTO FEES', $book->getSheet(0)->getTitle());
        $this->assertSame('PAYEE', $book->getSheet(1)->getTitle());
        $this->assertSame('IH MISC SOP', $book->getSheet(2)->getTitle());
        $this->assertSame('RPH SERV FEE', $book->getSheet(3)->getTitle());

        $sheet = $book->getSheetByName(FeeTemplateImportExportService::LTO_FEES_SHEET);
        $this->assertNotNull($sheet);
        $this->assertSame(FeeTemplateImportExportService::LTO_FEES_HEADERS, $sheet->rangeToArray('B3:D3')[0]);

        $row = $this->variantRow($sheet, 'BR-V 1.5 S CVT');
        $this->assertSame('HONDA', $sheet->getCell('B'.$row)->getValue());
        $this->assertSame('s', $sheet->getCell('C'.$row)->getDataType());
        $this->assertSame(8000.0, (float) $sheet->getCell('D'.$row)->getValue());

        // Unmodified export reports 0 changes
        $this->assertSame([], $service->verifyAndPreview($this->upload($book))['changes']);

        // Edit LTO FEES amount and verify only HONDA variant changes while MG stays intact
        $sheet->setCellValue('D'.$row, 8450.50);
        $preview = $service->verifyAndPreview($this->upload($book));
        $this->assertCount(1, $preview['changes']);
        $this->assertSame('LTO FEES', $preview['changes'][0]['sheet']);
        $this->assertSame('D'.$row, $preview['changes'][0]['cell']);
        $this->assertSame('8,000.00', $preview['changes'][0]['old_value']);
        $this->assertSame('8,450.50', $preview['changes'][0]['new_value']);

        $service->applyChanges($preview['changes']);

        $this->assertSame('8450.50', ModelFeeReference::where('brand', 'HONDA')->where('model', 'BR-V 1.5 S CVT')->where('region', 'NCR')->firstOrFail()->lto_fee);
        $this->assertSame('11817.18', ModelFeeReference::where('brand', 'MG')->where('model', 'MG5 1.5L AT Core Gas')->where('region', 'NCR')->firstOrFail()->lto_fee);
        $book->disconnectWorksheets();
    }

    public function test_clearing_a_variant_cell_is_rejected_while_clearing_full_variant_row_removes_only_that_variant(): void
    {
        ModelFeeReference::updateOrCreate(['brand' => 'HONDA', 'model' => 'CITY 1.5 RS CVT', 'region' => 'NCR'], [
            'lto_fee' => 5817, 'pnp_fee' => 200, 'misc_fee' => 150, 'is_custom_imported' => true,
        ]);
        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $sheet = $book->getSheetByName(FeeTemplateImportExportService::LTO_FEES_SHEET);

        $rowCity = $this->variantRow($sheet, 'CITY 1.5 RS CVT');

        // Leaving VARIANT blank while BRAND/LTO FEES remain is rejected as missing data
        $sheet->setCellValue('C'.$rowCity, '');
        try {
            $service->verifyAndPreview($this->upload($book));
            $this->fail('Blank VARIANT in LTO FEES must be rejected as missing data.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Missing VARIANT', $e->getMessage());
        }

        // Clearing the entire row removes only that variant and preserves others
        $sheet->setCellValue('B'.$rowCity, '');
        $sheet->setCellValue('C'.$rowCity, '');
        $sheet->setCellValue('D'.$rowCity, '');

        $preview = $service->verifyAndPreview($this->upload($book));
        $deletes = array_values(array_filter($preview['changes'], fn ($c) => $c['action'] === 'delete' && $c['kind'] === 'lto_fee'));
        $this->assertCount(1, $deletes);
        $this->assertSame('CITY 1.5 RS CVT', $deletes[0]['payload']['variant']);

        $service->applyChanges($preview['changes']);
        $this->assertDatabaseMissing('model_fee_references', ['brand' => 'HONDA', 'model' => 'CITY 1.5 RS CVT', 'region' => 'NCR']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'HONDA', 'model' => 'BR-V 1.5 S CVT', 'region' => 'NCR']);
        $book->disconnectWorksheets();
    }

    public function test_single_brand_workbook_rejects_other_existing_brands_and_wrong_brand_variants(): void
    {
        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $sheet = $book->getSheetByName(FeeTemplateImportExportService::LTO_FEES_SHEET);
        $row = $this->variantRow($sheet, 'BR-V 1.5 S CVT');

        // Putting another existing brand into a single-brand HONDA export must be rejected
        $sheet->setCellValue('B'.$row, 'MG');
        try {
            $service->verifyAndPreview($this->upload($book));
            $this->fail('A single-brand export must reject another existing brand.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('outside this single-brand export', $exception->getMessage());
        }

        // Putting a variant belonging to MG under HONDA must be rejected
        $sheet->setCellValue('B'.$row, 'HONDA');
        $sheet->setCellValue('C'.$row, 'MG 5 1.5L AT Core Gas');
        try {
            $service->verifyAndPreview($this->upload($book));
            $this->fail('A wrong-brand variant must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('belongs to MG, not HONDA', $exception->getMessage());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_duplicate_variant_with_conflicting_fee_is_rejected(): void
    {
        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $sheet = $book->getSheetByName(FeeTemplateImportExportService::LTO_FEES_SHEET);

        $blankRow = $this->firstBlankRow($sheet);
        $sheet->setCellValue('B'.$blankRow, 'HONDA');
        $sheet->setCellValue('C'.$blankRow, 'BR-V 1.5 S CVT');
        $sheet->setCellValue('D'.$blankRow, 9999);

        try {
            $service->verifyAndPreview($this->upload($book));
            $this->fail('Duplicate variant with conflicting LTO FEES must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('conflicting LTO FEES', $exception->getMessage());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_workbook_price_edits_refresh_open_vehicles_and_preserve_ongoing_request_rates(): void
    {
        FeeModelAlias::create([
            'brand' => 'HONDA',
            'model' => 'BR-V 1.5 S CVT',
            'description' => 'BR-V S APPROVED YANA DESCRIPTION',
            'normalized_description' => VehicleFeeCatalog::canonicalKey('BR-V S APPROVED YANA DESCRIPTION'),
        ]);
        $pending = LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'BR-V S APPROVED YANA DESCRIPTION', 'customer' => 'YANA CUSTOMER', 'cs_no' => 'ALIASPENDING', 'lto_fee' => 8000,
        ]);
        $ongoing = $pending->replicate();
        $ongoing->cs_no = 'ALIASONGOING';
        $ongoing->save();
        $request = PaymentRequest::create([
            'rfp_number' => 'ALIAS-PRICE-001', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'brand' => 'HONDA', 'from_region' => 'NCR', 'status' => 'Processing', 'total_amount' => 8000,
        ]);
        $request->items()->create(['lto_record_id' => $ongoing->id, 'item_description' => 'Registration', 'amount' => 8000]);

        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $sheet = $book->getSheetByName(FeeTemplateImportExportService::LTO_FEES_SHEET);
        $row = $this->variantRow($sheet, 'BR-V 1.5 S CVT');
        $sheet->setCellValue('D'.$row, 9500);

        $preview = $service->verifyAndPreview($this->upload($book));
        $service->applyChanges($preview['changes']);

        $this->assertSame('9500.00', $pending->fresh()->lto_fee);
        $this->assertSame('8000.00', $ongoing->fresh()->lto_fee);
        $this->assertSame('8000.00', $request->items()->sole()->amount);
        $book->disconnectWorksheets();
    }

    private function upload(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'fee-yana-');
        $this->files[] = $path;
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'Fee Schedule.xlsx', null, null, true);
    }

    private function variantRow($sheet, string $variant): int
    {
        for ($row = 4; $row <= $sheet->getHighestDataRow(); $row++) {
            if ($sheet->getCell('C'.$row)->getValue() === $variant) {
                return $row;
            }
        }
        throw new \RuntimeException('Expected exported variant row was not found: '.$variant);
    }

    private function firstBlankRow($sheet): int
    {
        for ($row = 4; $row <= $sheet->getHighestRow(); $row++) {
            if (trim((string) $sheet->getCell('B'.$row)->getValue()) === ''
                && trim((string) $sheet->getCell('C'.$row)->getValue()) === '') {
                return $row;
            }
        }
        throw new \RuntimeException('No blank bordered row found.');
    }
}
