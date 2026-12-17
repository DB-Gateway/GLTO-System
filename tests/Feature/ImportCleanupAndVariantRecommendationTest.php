<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\User;
use App\Services\VehicleFeeCatalog;
use App\Support\VehicleFields;
use Database\Seeders\ScheduledFeesSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImportCleanupAndVariantRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        (new ScheduledFeesSeeder)->run();
        $this->staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
        ]);
        $this->actingAs($this->staff);
    }

    public function test_scheduled_fees_variants_have_clean_spacing_and_still_match_unspaced_inputs(): void
    {
        $catalog = app(VehicleFeeCatalog::class);

        $expectedNormalized = [
            ['HONDA', 'BR-V 1.5 VX CVT', 'BR-V 1.5VX CVT'],
            ['HONDA', 'BR-V 1.5 S MT', 'BR-V 1.5S MT'],
            ['HONDA', 'BR-V 1.5 V CVT', 'BR-V 1.5V CVT'],
            ['HONDA', 'BRIO 1.2 RS BLACK TOP CVT', 'BRIO 1.2RS BLACK TOP CVT'],
            ['HONDA', 'CITY HATCHBACK 1.5 RS CVT', 'CITY HATCHBACK 1.5RS CVT'],
            ['HONDA', 'CR-V 1.6 S DIE 9AT', 'CR-V1.6 S DIE 9AT'],
            ['HONDA', 'CR-V 2.0 VX e:HEV E-CVT', 'CRV 2.0 VX e:HEV E-CVT'],
            ['HONDA', 'HR-V 1.5 RS e:HEV', 'HR-V 1.5RS e:HEV'],
            ['MG', 'MG ZS 1.5 NA 4AT Style Gas', 'MGZS 1.5NA 4AT Style Gas'],
            ['MG', 'MG 5 1.5L AT Core Gas', 'MG5 1.5L AT Core Gas'],
            ['MG', 'MG 4 URBAN AT LUXURY', 'MG4 URBAN AT LUXURY'],
            ['SUZUKI', 'SUZUKI XL7 1.5 GLX AT', 'SUZUKI XL7 1.5-GLX-AT'],
            ['HYUNDAI', 'Staria 2.2 GLS+ 8AT 11 seats', 'Staria 2.2 GLS+ 8AT 11seats'],
        ];

        foreach ($expectedNormalized as [$brand, $spacedModel, $legacyUnspaced]) {
            $this->assertTrue(
                ModelFeeReference::where('brand', $brand)->where('region', 'NCR')->where('model', $spacedModel)->exists(),
                "Expected normalized model {$brand} / {$spacedModel} in Fees database."
            );
            $this->assertSame($spacedModel, $catalog->resolve($brand, $spacedModel, 'NCR')?->model);
            $this->assertSame($spacedModel, $catalog->resolve($brand, $legacyUnspaced, 'NCR')?->model);
        }
    }

    public function test_yana_stock_code_and_model_year_suffixes_use_the_current_fees_variant(): void
    {
        $catalog = app(VehicleFeeCatalog::class);
        $cases = [
            ['L300 C/C 2.2D MT 2026 (L65NYT-000)', 'L300 C/C 2.2D MT 2026'],
            ['XFORCE GT 1.5G 2WD CVT 2025 (GR2FRS-065)', 'XFORCE GT 1.5G 2WD CVT 2027'],
            ['Xpander Cross 1.5G 2WD AT 2026 (NC1XRT-080)', 'Xpander Cross 1.5G 2WD AT 2027'],
            ['Montero Spt GLS 2.4D 2WD AT 2026 (KR1AHT-074)', 'Montero Spt GLS 2.4D 2WD AT 2026'],
            ['Xpander GLS 1.5G 2WD AT 2026 (NC1RHT-080)', 'Xpander GLS 1.5G 2WD AT 2026'],
        ];

        foreach ($cases as [$source, $expectedModel]) {
            $this->assertSame(
                $expectedModel,
                $catalog->resolve('MITSUBISHI', $source, 'NCR')?->model,
                $source
            );
        }
    }

    public function test_optional_numbers_with_exact_letters_match_directly_and_proceed_normally_on_import(): void
    {
        $catalog = app(VehicleFeeCatalog::class);

        $directMatchCases = [
            ['HONDA', 'BR-V 1.5 VX CVT', 'BR-V 1.5 VX CVT'],
            ['HONDA', 'BR-V VX CVT', 'BR-V 1.5 VX CVT'],
            ['HONDA', 'BR-V S CVT', 'BR-V 1.5 S CVT'],
            ['HONDA', 'BR-V S MT', 'BR-V 1.5 S MT'],
            ['HONDA', 'BR-V V CVT', 'BR-V 1.5 V CVT'],
            ['HONDA', 'CITY RS CVT', 'CITY 1.5 RS CVT'],
            ['HONDA', 'CITY HATCHBACK RS CVT', 'CITY HATCHBACK 1.5 RS CVT'],
            ['HONDA', 'BRIO V CVT', 'BRIO 1.2 V CVT'],
            ['HONDA', 'CIVIC 2 RS e:HEV CVT', 'CIVIC 2.0 RS e:HEV CVT'],
            ['HYUNDAI', 'Creta GL IVT', 'Creta 1.5 GL IVT'],
            ['HYUNDAI', 'Venue GL MT', 'Venue 1.6 GL 6MT'],
            ['KIA', 'SONET LX MT', 'SONET 1.5 LX MT'],
            ['SUZUKI', 'SUZUKI ERTIGA GLX AT', 'SUZUKI ERTIGA 1.5 GLX AT'],
            ['MITSUBISHI', 'Xpander GLX 1.5G 2WD MT', 'Xpander GLX 1.5G 2WD MT 2026'],
        ];

        foreach ($directMatchCases as [$brand, $input, $expectedModel]) {
            $analysis = $catalog->analyzeForImport($brand, $input, 'NCR');
            $this->assertNotNull($analysis['reference'], "{$brand} / {$input} should match directly without a prompt.");
            $this->assertSame($expectedModel, $analysis['reference']->model, "Wrong matched variant for {$brand} / {$input}.");
        }

        // Conflicting numbers or non-exact letters must NOT match directly
        foreach ([
            ['HONDA', 'BR-V 2.0 VX CVT'],
            ['HONDA', 'BR-V VX'],
            ['HONDA', 'BR-V VXX CVT'],
            ['GEELY', 'GEELY EX3 MAX'],
            ['VINFAST', 'VF8 Plus'],
        ] as [$brand, $input]) {
            $this->assertNull($catalog->resolve($brand, $input, 'NCR'), "{$brand} / {$input} must remain unmatched.");
        }

        // Omitting a number that differentiates multiple variants (even if fees are identical) must prompt as ambiguous
        $ambiguousCases = [
            ['GEELY', 'GEELY EX MAX', ['GEELY EX2 MAX', 'Geely EX5 Max']],
            ['VINFAST', 'VF Plus', ['VF3 Plus', 'VF5 Plus', 'VF6 Plus', 'VF7 Plus', 'VF9 Plus']],
            ['CHANGAN', 'LUMIN LEVEL', ['LUMIN LEVEL 1', 'LUMIN LEVEL 2']],
            ['LYNK & CO', 'HALO', ['02 HALO', '08 HALO']],
            ['MITSUBISHI', 'Xpander GLS 1.5G 2WD AT', ['Xpander GLS 1.5G 2WD AT 2025', 'Xpander GLS 1.5G 2WD AT 2026', 'Xpander GLS 1.5G 2WD AT 2027']],
            ['BAIC', 'BAIC B30e DUNE 4X', ['BAIC B30e DUNE 4X2', 'BAIC B30e DUNE 4X4']],
            ['JETOUR', 'JETOUR T LIGHTNING i-DM', ['JETOUR T1 LIGHTNING i-DM', 'JETOUR T2 LIGHTNING i-DM']],
        ];
        foreach ($ambiguousCases as [$brand, $input, $expectedModels]) {
            $analysis = $catalog->analyzeForImport($brand, $input, 'NCR');
            $this->assertNull($analysis['reference'], "{$brand} / {$input} must prompt when numbers differentiate multiple variants.");
            $this->assertSame('ambiguous', $analysis['reason'], "{$brand} / {$input} should be flagged as ambiguous.");
            $this->assertSame($expectedModels, $analysis['models'], "Unexpected competing variants for {$brand} / {$input}.");
        }

        // End-to-end import with variants omitting non-differentiating numbers ("1.5") proceeds directly without any prompt
        $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V VX CVT',
            'BR-V S CVT',
            'BR-V S MT',
            'CITY RS CVT',
            'BR-V 1.5 VX CVT',
        ], 'OPTNUM')])
            ->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame('7917.00', LtoRecord::where('cs_no', 'OPTNUM1')->sole()->lto_fee);
        $this->assertSame('5817.00', LtoRecord::where('cs_no', 'OPTNUM4')->sole()->lto_fee);

        // End-to-end import with an omitted differentiating number prompts the user and lists the matching variants
        $ambiguousReview = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V VX CVT',
            'BR-V S CVT',
            'BR-V S MT',
            'CITY RS CVT',
            'BR-V 1.5 VX CVT',
        ], 'AMBCHK', 'YANA-ambiguous.xlsx')]);
        $ambiguousReview->assertRedirect(route('lto.index')); // All 5 unique variants still proceed directly

        // Add a second HONDA variant differing only by number to verify differentiating-number prompt in import review
        ModelFeeReference::create([
            'brand' => 'HONDA',
            'model' => 'BR-V 2.0 VX CVT',
            'region' => 'NCR',
            'lto_fee' => 7917.00,
            'pnp_fee' => 200.00,
            'misc_fee' => 150.00,
            'use_model_fees' => true,
        ]);
        VehicleFeeCatalog::flushCache();

        $promptReview = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V VX CVT',
            'BR-V S CVT',
            'BR-V S MT',
            'CITY RS CVT',
            'BR-V 1.5 VX CVT',
        ], 'AMBPROMPT', 'YANA-ambiguous-prompt.xlsx')])
            ->assertOk()
            ->assertViewIs('lto.import-review');

        $promptHtml = $promptReview->getContent();
        $this->assertStringContainsString('Matches multiple HONDA variants (BR-V 1.5 VX CVT, BR-V 2.0 VX CVT). Specify the exact variant.', $promptHtml);
        $this->assertStringContainsString('View Unmatched Vehicle (1)', $promptHtml);
        $this->assertStringContainsString('Yes, upload 4 matching vehicles', $promptHtml);
    }

    public function test_closest_variant_recommendations_match_new_lto_fees_variants_accurately(): void
    {
        $catalog = app(VehicleFeeCatalog::class);

        $cases = [
            ['HONDA', 'BR-V VX', 'BR-V 1.5 VX CVT'],
            ['HONDA', 'BR-V 2.0 VX CVT', 'BR-V 1.5 VX CVT'],
            ['HONDA', 'CITY HATCHBACK RS', 'CITY HATCHBACK 1.5 RS CVT'],
            ['HONDA', 'CITY S SE', 'CITY 1.5 S CVT SE'],
            ['HONDA', 'CR-V 1.5 VX AWD', 'CR-V 1.5 VX Turbo CVT AWD'],
            ['HONDA', 'CR-V 1.6 S', 'CR-V 1.6 S DIE 9AT'],
            ['HONDA', 'CR-V 2.0 RS AWD', 'CR-V 2.0 RS e:HEV AWD E-CVT'],
            ['HONDA', 'HR-V RS', 'HR-V 1.5 RS e:HEV'],
            ['HONDA', 'HR-V V', 'HR-V 1.5 V CVT'],
            ['MITSUBISHI', 'XPANDER GLX MT', 'Xpander GLX 1.5G 2WD MT 2026'],
            ['MITSUBISHI', 'XPANDER GLS 2026', 'Xpander GLS 1.5G 2WD AT 2026'],
            ['MITSUBISHI', 'EXPANDER GLX MT', 'Xpander GLX 1.5G 2WD MT 2026'],
            ['MITSUBISHI', 'MIRAGE G4 GLX MT', 'MIRAGE G4 GLX 1.2G MT 2026'],
            ['MITSUBISHI', 'TRITON GLX MT', 'TRITON GLX 2WD MT 2026'],
            ['HYUNDAI', 'STARGAZER X PREMIUM', 'Stargazer X 1.5 Premium IVT'],
            ['GEELY', 'EMGRAND COMFORT', 'GEELY EMGRAND COMPORT'],
            ['GEELY', 'GX3 PRO MT', 'GEELY GX3 PRO S MT'],
            ['MG', 'MG 5 CORE MT', 'MG 5 1.5L MT Core Gas'],
            ['MG', 'MG TRQ MT', 'MG TRQ L Comfort 4x2 MT'],
        ];

        foreach ($cases as [$brand, $input, $expectedSuggestion]) {
            $analysis = $catalog->analyzeForImport($brand, $input, 'NCR');
            $this->assertNull($analysis['reference'], "{$brand} / {$input} should be unmatched.");
            $this->assertSame($expectedSuggestion, $analysis['suggestion'], "Wrong suggestion for {$brand} / {$input}.");
        }
    }

    public function test_blocked_unmatched_review_removes_redundant_banner_button_and_shortens_reason_text(): void
    {
        $response = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V VX',
            'Geely Coolray 1.5T SE DCT',
            'UNKNOWN MODEL A',
            'UNKNOWN MODEL B',
            'UNKNOWN MODEL C',
        ])])->assertOk()->assertViewIs('lto.import-review');

        $xpath = $this->xpath($response->getContent());

        // Blocked banner must NOT contain the redundant View Unmatched button
        $this->assertSame(0, $xpath->query('//*[contains(@class,"yana-import-prompt--blocked")]//button')->length);
        $this->assertSame(0, $xpath->query('//*[contains(@class,"yana-import-unmatched-btn")]')->length);

        // Exactly one View Unmatched button exists on the page (in the footer)
        $this->assertSame(1, $xpath->query('//button[@data-open-unmatched-modal]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(@class,"yana-import-footer")]//button[@id="openUnmatchedVariantsModal" and @data-open-unmatched-modal]')->length);

        // Concise Reason / Fix Needed messages with accurate closest recommendation
        $modalText = $xpath->evaluate('string(//div[@id="unmatchedVariantsModal"])');
        $this->assertStringContainsString('Not in HONDA Fees. Closest: BR-V 1.5 VX CVT.', $modalText);
        $this->assertStringContainsString('Belongs to GEELY, not HONDA. Fix brand/variant.', $modalText);
        $this->assertStringContainsString('Not in HONDA Fees. Fix in file or add in Fees.', $modalText);
        $this->assertStringNotContainsString('does not exist under HONDA in Fees (LTO FEES) and cannot be uploaded', $modalText);
    }

    public function test_duplicate_review_removes_redundant_row_and_single_duplicate_toggle_buttons(): void
    {
        LtoRecord::create([
            'cs_no' => 'DUPCLEAN1',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'BR-V 1.5 VX CVT',
            'color' => 'WHITE',
            'customer' => 'EXISTING CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ]);

        $singleDupResponse = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
        ], 'DUPCLEAN')])->assertOk()->assertViewIs('lto.import-review');

        $xpathSingle = $this->xpath($singleDupResponse->getContent());
        // No redundant per-row View Duplicate button in main table
        $this->assertSame(0, $xpathSingle->query('//*[contains(@class,"yana-import-row-view-dup")]')->length);
        // Single banner trigger
        $this->assertSame(1, $xpathSingle->query('//button[@data-review-duplicates]')->length);
        // No redundant Toggle All button inside modal when there is only 1 duplicate
        $this->assertSame(0, $xpathSingle->query('//button[@id="toggleAllDuplicateCopies"]')->length);
        $this->assertSame(1, $xpathSingle->query('//div[@id="duplicateImportModal"]//button[@data-view-duplicate-row]')->length);

        // Add a second existing record and verify Toggle All appears when duplicateCount > 1
        LtoRecord::create([
            'cs_no' => 'DUPCLEAN2',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'BR-V 1.5 VX CVT',
            'color' => 'WHITE',
            'customer' => 'EXISTING CUSTOMER 2',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ]);

        $multiDupResponse = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
            'BR-V 1.5 VX CVT',
        ], 'DUPCLEAN', 'YANA-multi-dup.xlsx')])->assertOk()->assertViewIs('lto.import-review');

        $xpathMulti = $this->xpath($multiDupResponse->getContent());
        $this->assertSame(0, $xpathMulti->query('//*[contains(@class,"yana-import-row-view-dup")]')->length);
        $this->assertSame(1, $xpathMulti->query('//button[@data-review-duplicates]')->length);
        $this->assertSame(1, $xpathMulti->query('//button[@id="toggleAllDuplicateCopies"]')->length);
        $this->assertSame(2, $xpathMulti->query('//div[@id="duplicateImportModal"]//button[@data-view-duplicate-row]')->length);
    }

    public function test_pending_import_error_modal_has_no_redundant_close_button_and_composer_heading_omits_review_badge(): void
    {
        // Trigger pending import error modal on import-review by confirming an all-unmatched upload
        $review = $this->post(route('lto.import'), ['file' => $this->workbook([
            'BR-V VX',
            'BR-V VX',
            'BR-V VX',
            'BR-V VX',
            'BR-V VX',
        ], 'ERRMOD')])->assertOk();

        $token = $review->viewData('token');
        $errorPage = $this->followingRedirects()->post(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => '1',
            'skip_unmatched' => '1',
        ])->assertOk();

        $errXpath = $this->xpath($errorPage->getContent());
        $footerButtons = $errXpath->query('//div[@id="importErrorsModal"]//div[contains(@class,"modal-footer")]//button');
        $this->assertSame(1, $footerButtons->length);
        $this->assertSame('Return to pending import', trim($footerButtons->item(0)->textContent));

        // Verify composer header no longer renders the "Review in progress" pill badge
        $record = LtoRecord::create([
            'cs_no' => 'COMPHEAD1',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'BR-V 1.5 VX CVT',
            'color' => 'WHITE',
            'customer' => 'COMPOSER CUSTOMER',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $this->staff->id,
        ]);

        $composerResponse = $this->get(route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']))
            ->assertOk()
            ->assertDontSee('unified-composer-review-badge', false)
            ->assertDontSee('Review in progress');

        $composerXpath = $this->xpath($composerResponse->getContent());
        $this->assertSame(1, $composerXpath->query('//div[contains(@class,"unified-composer-review-heading")]//h2[normalize-space()="RFP Registration"]')->length);
        $this->assertSame(0, $composerXpath->query('//div[contains(@class,"unified-composer-review-heading")]//*[contains(@class,"unified-composer-review-badge")]')->length);
    }

    private function workbook(array $models, string $csPrefix = 'IMPTEST', string $filename = 'YANA.xlsx'): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Released Report LTO View');
        $rows = [VehicleFields::headers()];
        for ($i = 0; $i < 5; $i++) {
            $rows[] = [
                'H001',
                'H001-Vehicle',
                '2026-11-14',
                $models[$i] ?? 'BR-V 1.5 VX CVT',
                'WHITE',
                $csPrefix.($i + 1),
                'ENG'.$i,
                'CHS'.$i,
                'N/A',
                'CUSTOMER '.$i,
                'HONDA MAKATI',
                0,
            ];
        }
        $sheet->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'yana-rec-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent($filename, file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);

        return new DOMXPath($document);
    }
}
