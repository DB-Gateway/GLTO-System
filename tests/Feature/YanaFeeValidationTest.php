<?php

namespace Tests\Feature;

use App\Models\FeeModelAlias;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\FeeTemplateImportExportService;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleFields;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class YanaFeeValidationTest extends TestCase
{
    use RefreshDatabase;

    private const REMOVED_INTRO = 'Review the vehicle information from your YANA report before importing. Other report columns are ignored. New records start as For Request.';

    protected function setUp(): void
    {
        parent::setUp();
        ModelFeeReference::updateOrCreate(['brand' => 'HONDA', 'model' => 'BR-V S', 'region' => 'NCR'], [
            'lto_fee' => 8000, 'pnp_fee' => 200, 'misc_fee' => 25, 'use_model_fees' => true,
            'has_row_pnp_misc_override' => true, 'use_sop_model_fees' => true, 'pnp_sop' => 0, 'lto_sop' => 0,
        ]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']));
    }

    public function test_aliased_yana_descriptions_keep_their_description_and_use_the_approved_registration_fee(): void
    {
        FeeModelAlias::firstOrCreate(
            ['brand' => 'HONDA', 'normalized_description' => VehicleFeeCatalog::canonicalKey('BR-V S CVT')],
            ['model' => 'BR-V S', 'description' => 'BR-V S CVT']
        );

        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook(), auth()->user());
        $this->assertSame([], $preview['rejected']);
        $this->assertSame('BR-V S CVT', $preview['rows'][0]['values']['model']);
        $this->assertSame('BR-V S', $preview['rows'][0]['matched_fee_model']);
        $this->assertTrue($preview['rows'][0]['variant_matched']);
        $this->assertFalse($preview['rows'][0]['variant_unmatched']);

        app(VehicleSpreadsheet::class)->persist($preview, auth()->user(), LtoRecord::query());
        $record = LtoRecord::where('cs_no', 'FEEYANA1')->sole();
        $this->assertSame('8000.00', $record->lto_fee);
        $this->post(route('rfp.store'), $this->rfpPayload($record))->assertSessionHasNoErrors()->assertRedirect();
        $snapshot = PaymentRequest::sole()->items()->sole()->unit_snapshot;
        $this->assertSame('BR-V S CVT', $snapshot['model']);
        $this->assertEquals(8000, $snapshot['lto_fee']);
        $this->assertEquals(200, $snapshot['pnp_fee']);
        $this->assertEquals(25, $snapshot['misc_fee']);
    }

    public function test_unmatched_variant_cannot_be_uploaded_and_prompts_user_to_upload_only_matching_vehicles(): void
    {
        $response = $this->post(route('lto.import'), ['file' => $this->workbook([
            0 => 'BR-V VX CVT', // Does NOT exist in Fees (LTO FEES)
            1 => 'BR-V S',
            2 => 'BR-V S',
            3 => 'BR-V S',
            4 => 'BR-V S',
        ])]);

        $response->assertOk()
            ->assertViewIs('lto.import-review')
            ->assertDontSee(self::REMOVED_INTRO)
            ->assertDontSee('name="models[2]"', false)
            ->assertDontSee('Closest match to preset')
            ->assertDontSee('yana-import-prompt--partial', false)
            ->assertDontSee('yana-import-model-badge', false)
            ->assertDontSee('Matched in Fees (LTO FEES)')
            ->assertSee('View Unmatched Vehicle (1)')
            ->assertSee('Yes, upload 4 matching vehicles');

        // Verify DOM separation: ONLY matching vehicles remain in the main table, while the unmatched vehicle lives inside the modal!
        $xpath = $this->xpath($response->getContent());
        $mainRows = $xpath->query('//table[@data-table-key="vehicle-import-yana-review"]/tbody/tr[@data-table-row-key]');
        $this->assertSame(4, $mainRows->length);
        $mainTableText = $xpath->evaluate('string(//table[@data-table-key="vehicle-import-yana-review"]/tbody)');
        $this->assertStringNotContainsString('FEEYANA1', $mainTableText);
        $this->assertStringNotContainsString('BR-V VX CVT', $mainTableText);
        $this->assertStringContainsString('FEEYANA2', $mainTableText);

        $this->assertGreaterThanOrEqual(1, $xpath->query('//button[@data-open-unmatched-modal and @aria-controls="unmatchedVariantsModal"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="unmatchedVariantsModal" and @hidden]')->length);
        $unmatchedModalRows = $xpath->query('//div[@id="unmatchedVariantsModal"]//table[@data-table-key="vehicle-import-unmatched"]/tbody/tr[@data-unmatched-row-key]');
        $this->assertSame(1, $unmatchedModalRows->length);
        $unmatchedModalText = $xpath->evaluate('string(//div[@id="unmatchedVariantsModal"])');
        $this->assertStringContainsString('FEEYANA1', $unmatchedModalText);
        $this->assertStringContainsString('BR-V VX CVT', $unmatchedModalText);
        $this->assertStringContainsString('Please fix', $unmatchedModalText);

        $token = $response->viewData('token');

        // Even if a tampered models override is submitted, unmatched vehicle MUST NOT be uploaded!
        $confirm = $this->post(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => '1',
            'skip_duplicates' => '1',
            'skip_unmatched' => '1',
            'models' => [2 => 'BR-V S'],
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $confirm->assertSessionHas('success', fn ($msg) => str_contains($msg, '4 vehicle(s)'));
        $confirm->assertSessionHas('warning', fn ($msg) => str_contains($msg, '1 vehicle(s) were not uploaded') && str_contains($msg, 'FEEYANA1'));

        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'FEEYANA1']);
        foreach (['FEEYANA2', 'FEEYANA3', 'FEEYANA4', 'FEEYANA5'] as $csNo) {
            $this->assertDatabaseHas('lto_records', ['cs_no' => $csNo, 'model' => 'BR-V S']);
        }
        $this->assertDatabaseCount('lto_records', 4);
    }

    public function test_all_unmatched_vehicles_including_wrong_brand_block_upload_and_ask_user_to_fix(): void
    {
        $response = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V VX CVT',
            'Geely Coolray 1.5T SE DCT',
            'UNKNOWN VARIANT A',
            'UNKNOWN VARIANT B',
            'UNKNOWN VARIANT C',
        ])])->assertOk()->assertViewIs('lto.import-review');

        $response->assertDontSee(self::REMOVED_INTRO)
            ->assertDontSee('id="confirmYanaImportButton"', false)
            ->assertSee('None of the 5 vehicles match any variant in Fees (LTO FEES) and cannot be uploaded.')
            ->assertSee('View Unmatched Vehicles (5)')
            ->assertSee('Geely Coolray 1.5T SE DCT')
            ->assertSee('Please fix');

        $xpath = $this->xpath($response->getContent());
        $this->assertSame(0, $xpath->query('//table[@data-table-key="vehicle-import-yana-review"]/tbody/tr[@data-table-row-key]')->length);
        $this->assertSame(1, $xpath->query('//table[@data-table-key="vehicle-import-yana-review"]/tbody/tr[@data-main-table-empty]')->length);
        $this->assertSame(5, $xpath->query('//div[@id="unmatchedVariantsModal"]//table[@data-table-key="vehicle-import-unmatched"]/tbody/tr[@data-unmatched-row-key]')->length);

        $token = $response->viewData('token');
        $this->post(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => '1',
            'skip_unmatched' => '1',
        ])->assertRedirect(route('lto.import.review', ['token' => $token]))
            ->assertSessionHasErrors('file');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_lto_import_matches_exact_variants_imported_via_fees_lto_fees_sheet(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $service = app(FeeTemplateImportExportService::class);
        $book = $service->exportWorkbook('HONDA', 'NCR');
        $ltoSheet = $book->getSheetByName(FeeTemplateImportExportService::LTO_FEES_SHEET);

        // Add CITY 1.5 RS CVT inside the bordered LTO FEES table
        $blankRow = 4;
        while (trim((string) $ltoSheet->getCell('B'.$blankRow)->getValue()) !== '') {
            $blankRow++;
        }
        $ltoSheet->setCellValue('B'.$blankRow, 'HONDA');
        $ltoSheet->setCellValue('C'.$blankRow, 'CITY 1.5 RS CVT');
        $ltoSheet->setCellValue('D'.$blankRow, 5817);

        $tmp = tempnam(sys_get_temp_dir(), 'fees-lto-');
        try {
            (new Xlsx($book))->save($tmp);
            $preview = $service->verifyAndPreview(new UploadedFile($tmp, 'Fees.xlsx', null, null, true));
            $service->applyChanges($preview['changes'], $admin->id);
        } finally {
            @unlink($tmp);
            $book->disconnectWorksheets();
        }

        // Upload a YANA report with 4 matching CITY 1.5 RS CVT and 1 unmatched CITY UNLISTED TRIM
        $response = $this->post(route('lto.import'), ['file' => $this->workbook([
            0 => 'CITY 1.5 RS CVT',
            1 => 'CITY 1.5 RS CVT',
            2 => 'CITY 1.5 RS CVT',
            3 => 'CITY 1.5 RS CVT',
            4 => 'CITY UNLISTED TRIM',
        ])])->assertOk()->assertViewIs('lto.import-review');

        $response->assertDontSee(self::REMOVED_INTRO)
            ->assertDontSee('yana-import-prompt--partial', false)
            ->assertDontSee('yana-import-model-badge', false)
            ->assertSee('View Unmatched Vehicle (1)')
            ->assertSee('CITY UNLISTED TRIM')
            ->assertSee('Not in Fees (LTO FEES)');

        $token = $response->viewData('token');
        $this->post(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => '1',
            'skip_duplicates' => '1',
            'skip_unmatched' => '1',
        ])->assertRedirect(route('lto.index'));

        $this->assertDatabaseCount('lto_records', 4);
        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'FEEYANA5']);
        $this->assertSame('5817.00', LtoRecord::where('cs_no', 'FEEYANA1')->sole()->lto_fee);
    }

    public function test_confirmation_rechecks_the_current_fees_catalog_before_saving(): void
    {
        FeeModelAlias::firstOrCreate(
            ['brand' => 'HONDA', 'normalized_description' => VehicleFeeCatalog::canonicalKey('BR-V S CVT')],
            ['model' => 'BR-V S', 'description' => 'BR-V S CVT']
        );
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook(), auth()->user());
        ModelFeeReference::where('brand', 'HONDA')->where('model', 'BR-V S')->delete();
        VehicleFeeCatalog::flushCache();
        try {
            app(VehicleSpreadsheet::class)->persist($preview, auth()->user(), LtoRecord::query());
            $this->fail('Removed fee models must not remain accepted in a pending import.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('BR-V S CVT', implode(' ', Arr::flatten($exception->errors())));
            $this->assertDatabaseEmpty('lto_records');
        }
    }

    public function test_an_existing_unconfigured_vehicle_cannot_create_an_rfp_with_guessed_fees(): void
    {
        $record = $this->record('BR-V VX CVT', ['lto_fee' => 9999.00]);
        $this->post(route('rfp.store'), $this->rfpPayload($record))->assertSessionHasErrors('record_ids');
        $this->assertDatabaseEmpty('payment_requests');
        $this->assertSame('Encoded', $record->fresh()->status);

        $this->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']))
            ->assertOk()
            ->assertSee('Configure the vehicle models in Fees')
            ->assertSee('Did you mean? BR-V S')
            ->assertSee('data-model-unconfigured="1"', false)
            ->assertSee('data-registration-amount="0"', false);

        $this->get(route('rfp.create', [
            'type' => 'LTO Registration Fees',
            'brand' => 'HONDA',
            'region' => 'NCR',
            'record_ids' => [$record->id],
        ]))
            ->assertOk()
            ->assertSee('Configure the vehicle models in Fees')
            ->assertSee('Did you mean? BR-V S')
            ->assertSee('data-fee-configured="0"', false);
    }

    public function test_fees_bu_column_filter_update_and_lookup_work_cleanly(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active']);
        $this->actingAs($admin);

        $fee = ModelFeeReference::where('brand', 'HONDA')->where('model', 'BR-V S')->firstOrFail();

        $this->get(route('fees.index', ['brand' => 'HONDA', 'bu' => 'H411']))
            ->assertOk()
            ->assertSee('<th data-column-key="bu"', false)
            ->assertSee('H411')
            ->assertSee('BR-V S');

        $this->get(route('fees.index', ['search' => 'H411']))
            ->assertOk()
            ->assertSee('BR-V S');

        $this->patch(route('fees.update', $fee), [
            'lto_fee' => 8100,
            'bu' => 'h411',
        ])->assertSessionHasNoErrors();

        $this->assertSame('H411', $fee->fresh()->bu);

        $this->getJson(route('fees.lookup', ['bu' => 'H411', 'model' => 'BR-V S']))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'area' => 'NCR',
                'bu' => 'H411',
                'lto_fee' => 8100.0,
            ]);
    }

    private function workbook(array $firstModels = []): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Released Report LTO View');
        $rows = [VehicleFields::headers()];
        for ($i = 0; $i < 5; $i++) {
            $rows[] = ['H001', 'H001-Vehicle', '2026-11-14', $firstModels[$i] ?? 'BR-V S CVT', 'WHITE', 'FEEYANA'.($i + 1),
                'ENGINE'.$i, 'CHASSIS'.$i, 'N/A', 'CUSTOMER '.$i, 'HONDA MAKATI', 0];
        }
        $sheet->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'yana-fee-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('YANA.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }

    private function record(string $model, array $overrides = []): LtoRecord
    {
        return LtoRecord::create(['brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => $model,
            'customer' => 'FEE CUSTOMER', 'cs_no' => 'OLDFEE001', 'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => auth()->id(), ...$overrides]);
    }

    private function rfpPayload(LtoRecord $record): array
    {
        return ['request_type' => 'LTO Registration Fees', 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'], 'record_ids' => [$record->id]];
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($html);

        return new DOMXPath($dom);
    }
}
