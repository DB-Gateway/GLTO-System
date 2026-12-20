<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\ExcludedFeeModel;
use App\Models\FeeModelAlias;
use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\FeeTemplateImportExportService;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Services\ThirdPartyFeeSchedule;
use App\Services\VehicleFeeCatalog;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class FeeTemplateImportExportAndSopRfpTest extends TestCase
{
    use RefreshDatabase;

    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    public function test_export_produces_exact_four_sheet_reference_structure_and_filename_format(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $response = $this->get(route('fees.export'));
        $response->assertOk();
        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertMatchesRegularExpression('/GLS-Scheduled-Fees-\d{4}-\d{2}-\d{2}-\d{6}\.xlsx/', $disposition);

        $brandResponse = $this->get(route('fees.export', ['brand' => 'HONDA', 'region' => 'NCR']));
        $brandResponse->assertOk();
        $this->assertMatchesRegularExpression('/GLS-Scheduled-Fees-\d{4}-\d{2}-\d{2}-\d{6}-HONDA-NCR\.xlsx/', (string) $brandResponse->headers->get('content-disposition'));

        $path = $this->exportWorkbookPath();
        $book = IOFactory::load($path);

        try {
            $this->assertSame([
                'LTO FEES', 'PAYEE', 'IH MISC SOP', 'RPH SERV FEE', 'DEALERS ACCESS', 'ACCOUNTS ACCESS',
            ], $book->getSheetNames());

            $ltoSheet = $book->getSheetByName('LTO FEES');
            $this->assertSame(['BRAND', 'VARIANT', 'LTO FEES'], $ltoSheet->rangeToArray('B3:D3')[0]);
            $this->assertSame('B4', $ltoSheet->getFreezePane());
            $this->assertSame(FeeTemplateImportExportService::HEADER_FILL_COLOR, $ltoSheet->getStyle('B3')->getFill()->getStartColor()->getARGB());
            $this->assertSame(Border::BORDER_THIN, $ltoSheet->getStyle('B4')->getBorders()->getTop()->getBorderStyle());
            $this->assertSame('#,##0.00', $ltoSheet->getStyle('D4')->getNumberFormat()->getFormatCode());

            $payeeSheet = $book->getSheetByName('PAYEE');
            $this->assertSame(['PAYEE NAME', 'PAYEE CLASSIFICATION'], $payeeSheet->rangeToArray('B3:C3')[0]);
            $this->assertSame('NCR', $payeeSheet->getCell('D3')->getValue());
            $this->assertSame('CAMSUR', $payeeSheet->getCell('M3')->getValue());
            $this->assertSame(FeeTemplateImportExportService::HEADER_FILL_COLOR, $payeeSheet->getStyle('B3')->getFill()->getStartColor()->getARGB());

            $ihSheet = $book->getSheetByName('IH MISC SOP');
            $this->assertSame(['REGION', 'PNP FEE', 'MISC', 'PNP(SOP)', 'LTO(SOP)', 'CONVENIENCE FEE'], $ihSheet->rangeToArray('B3:G3')[0]);
            $this->assertSame('NCR', $ihSheet->getCell('B4')->getValue());
            // SOUTH LUZON has 0 MISC -> exported blank just like the reference workbook
            $southRow = $this->findRegionRow($ihSheet, 'SOUTH LUZON');
            $this->assertNotNull($southRow);
            $this->assertNull($ihSheet->getCell("D{$southRow}")->getValue());

            $rphSheet = $book->getSheetByName('RPH SERV FEE');
            $this->assertSame(['REGION', 'SERVICE FEE', 'CONVENIENCE FEE'], $rphSheet->rangeToArray('B3:D3')[0]);
            $this->assertNull($rphSheet->getCell('E3')->getValue());
            $this->assertSame('NCR', $rphSheet->getCell('B4')->getValue());
            $this->assertSame(1399.0, (float) $rphSheet->getCell('C4')->getValue());
            $this->assertSame(60.0, (float) $rphSheet->getCell('D4')->getValue());
            $rphSouthRow = $this->findRegionRow($rphSheet, 'SOUTH LUZON');
            $this->assertNotNull($rphSouthRow);
            $this->assertNull($rphSheet->getCell("C{$rphSouthRow}")->getValue());
            $this->assertSame(60.0, (float) $rphSheet->getCell("D{$rphSouthRow}")->getValue());
            $rphNorthRow = $this->findRegionRow($rphSheet, 'NORTH LUZON');
            $this->assertNotNull($rphNorthRow);
            $this->assertSame(1499.0, (float) $rphSheet->getCell("C{$rphNorthRow}")->getValue());
            $this->assertSame(60.0, (float) $rphSheet->getCell("D{$rphNorthRow}")->getValue());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_export_first_requirement_rejects_unexported_or_tampered_workbooks_and_enforces_role_permissions(): void
    {
        RfpRates::ensureModelFeeReferences();

        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($staff)->get(route('fees.export'))->assertForbidden();

        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        // Unsigned workbook with matching sheet names must be rejected
        $unsigned = new Spreadsheet;
        $s0 = $unsigned->getActiveSheet()->setTitle('LTO FEES');
        $s0->fromArray([['BRAND', 'VARIANT', 'LTO FEES']], null, 'B3');
        $s1 = $unsigned->createSheet()->setTitle('PAYEE');
        $s1->fromArray([['PAYEE NAME', 'PAYEE CLASSIFICATION', 'NCR']], null, 'B3');
        $s2 = $unsigned->createSheet()->setTitle('IH MISC SOP');
        $s2->fromArray([FeeTemplateImportExportService::IH_MISC_SOP_HEADERS], null, 'B3');
        $s3 = $unsigned->createSheet()->setTitle('RPH SERV FEE');
        $s3->fromArray([FeeTemplateImportExportService::RPH_SERV_FEE_HEADERS], null, 'B3');

        $unsignedUpload = $this->saveSpreadsheetAsUpload($unsigned, 'unsigned-template.xlsx');
        $this->postJson(route('fees.import.preview'), ['fee_file' => $unsignedUpload])
            ->assertStatus(422)
            ->assertJsonFragment(['ok' => false])
            ->assertSee('Only system-exported Fee Schedule templates are accepted');

        // Export valid template, then tamper with header row on LTO FEES
        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA']);
        $tampered = IOFactory::load($exportPath);
        $tampered->getSheetByName('LTO FEES')->setCellValue('C3', 'TAMPERED_HEADER');
        $tamperedUpload = $this->saveSpreadsheetAsUpload($tampered, 'tampered.xlsx');

        $this->postJson(route('fees.import.preview'), ['fee_file' => $tamperedUpload])
            ->assertStatus(422)
            ->assertJsonFragment(['ok' => false]);
    }

    public function test_cell_level_diff_modal_preview_cancel_confirm_and_lossless_roundtrip(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA']);

        // 1. Re-importing unmodified export reports zero changes.
        $unmodifiedUpload = new UploadedFile($exportPath, 'Fee_Schedule.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->postJson(route('fees.import.preview'), ['fee_file' => $unmodifiedUpload])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'has_changes' => false,
                'counts' => ['adds' => 0, 'edits' => 0, 'deletes' => 0, 'unrecognized' => 0],
            ]);

        // 2. Edit LTO FEES price, add 1 variant inside bordered table, delete 1 variant, edit IH MISC SOP, edit RPH SERV FEE, edit PAYEE
        $workbook = IOFactory::load($exportPath);
        $ltoSheet = $workbook->getSheetByName('LTO FEES');
        $payeeSheet = $workbook->getSheetByName('PAYEE');
        $ihSheet = $workbook->getSheetByName('IH MISC SOP');
        $rphSheet = $workbook->getSheetByName('RPH SERV FEE');

        $cityRow = $this->findVariantRow($ltoSheet, 'HONDA', 'CITY');
        $brioRow = $this->findVariantRow($ltoSheet, 'HONDA', 'BRIO');
        $this->assertNotNull($cityRow);
        $this->assertNotNull($brioRow);

        // Edit CITY LTO fee
        $ltoSheet->setCellValue("D{$cityRow}", 5999.00);

        // Delete BRIO by clearing its row
        $ltoSheet->setCellValue("B{$brioRow}", '');
        $ltoSheet->setCellValue("C{$brioRow}", '');
        $ltoSheet->setCellValue("D{$brioRow}", '');

        // Add a brand-new variant into the first blank bordered buffer row inside LTO FEES
        $appendRow = $this->findFirstBlankRow($ltoSheet, 'B', 4);
        $this->assertNotNull($appendRow);
        $ltoSheet->setCellValue("B{$appendRow}", 'HONDA');
        $ltoSheet->setCellValue("C{$appendRow}", 'CIVIC TYPE R CUSTOM');
        $ltoSheet->setCellValue("D{$appendRow}", 9500.00);

        // Edit IH MISC SOP for NCR: Convenience fee -> 85.00, PNP(SOP) -> 175.00
        $ihNcrRow = $this->findRegionRow($ihSheet, 'NCR');
        $ihSheet->setCellValue("E{$ihNcrRow}", 175.00);
        $ihSheet->setCellValue("G{$ihNcrRow}", 85.00);

        // Edit RPH SERV FEE for NCR: SERVICE FEE -> 1499.00, CONVENIENCE FEE -> 75.00 (no PNP column)
        $rphNcrRow = $this->findRegionRow($rphSheet, 'NCR');
        $rphSheet->setCellValue("C{$rphNcrRow}", 1499.00);
        $rphSheet->setCellValue("D{$rphNcrRow}", 75.00);

        // Edit Payee sheet for NCR Liaison & NCR 3rd-Party
        $ncrLiaisonRow = $this->findPayeeRow($payeeSheet, 'NCR', 'LIAISON');
        $ncrTpRow = $this->findPayeeRow($payeeSheet, 'NCR', '3RD-PARTY');
        $this->assertNotNull($ncrLiaisonRow);
        $this->assertNotNull($ncrTpRow);
        $payeeSheet->setCellValue("B{$ncrLiaisonRow}", 'JUAN DELA CRUZ');
        $payeeSheet->setCellValue("B{$ncrTpRow}", 'ABC PH');

        $editedUpload = $this->saveSpreadsheetAsUpload($workbook, 'edited-fees.xlsx');
        $previewResponse = $this->postJson(route('fees.import.preview'), ['fee_file' => $editedUpload])
            ->assertOk()
            ->assertJson(['ok' => true, 'has_changes' => true]);

        $previewData = $previewResponse->json();
        $this->assertNotEmpty($previewData['token']);
        $this->assertGreaterThanOrEqual(1, $previewData['counts']['adds']);
        $this->assertGreaterThanOrEqual(5, $previewData['counts']['edits']);
        $this->assertGreaterThanOrEqual(1, $previewData['counts']['deletes']);

        $editedBoxes = collect($previewData['edits'])->map(fn ($edit) => $edit['sheet'].'!'.$edit['cell'])->all();
        $this->assertContains("LTO FEES!D{$cityRow}", $editedBoxes);
        $this->assertContains("IH MISC SOP!E{$ihNcrRow}", $editedBoxes);
        $this->assertContains("IH MISC SOP!G{$ihNcrRow}", $editedBoxes);
        $this->assertContains("RPH SERV FEE!C{$rphNcrRow}", $editedBoxes);
        $this->assertContains("RPH SERV FEE!D{$rphNcrRow}", $editedBoxes);

        // Database must NOT be mutated before confirmation!
        $cityRefBefore = ModelFeeReference::where('brand', 'HONDA')->where('region', 'NCR')->where('model', 'CITY')->firstOrFail();
        $this->assertNotSame('5999.00', $cityRefBefore->lto_fee);
        $this->assertDatabaseMissing('model_fee_references', ['brand' => 'HONDA', 'region' => 'NCR', 'model' => 'CIVIC TYPE R CUSTOM']);
        $this->assertSame('AUGUSTO CEASAR CRUZ', FeePayee::where('area', 'NCR')->where('channel', FeePayee::CHANNEL_LTO)->value('payee_name'));

        // Test cancel endpoint leaves DB untouched and invalidates token.
        $cancelToken = $previewData['token'];
        $this->postJson(route('fees.import.cancel'), ['token' => $cancelToken])->assertOk()->assertJson(['ok' => true]);
        $this->postJson(route('fees.import.confirm'), ['token' => $cancelToken])->assertStatus(422);
        $this->assertNotSame('5999.00', $cityRefBefore->fresh()->lto_fee);

        // Preview again and confirm!
        $reupload = $this->saveSpreadsheetAsUpload($workbook, 'edited-fees-confirm.xlsx');
        $confirmToken = $this->postJson(route('fees.import.preview'), ['fee_file' => $reupload])->assertOk()->json('token');

        $this->postJson(route('fees.import.confirm'), ['token' => $confirmToken])
            ->assertOk()
            ->assertJson(['ok' => true]);

        // Verify persisted changes in DB
        $cityRefAfter = $cityRefBefore->fresh();
        $this->assertSame('5999.00', $cityRefAfter->lto_fee);
        $this->assertSame('85.00', $cityRefAfter->lto_convenience_fee);
        $this->assertSame('175.00', AreaFeeRate::where('area', 'NCR')->value('pnp_sop'));
        $this->assertSame('0.00', AreaFeeRate::where('area', 'NCR')->value('third_party_pnp_fee'));
        $this->assertSame('1499.00', AreaFeeRate::where('area', 'NCR')->value('service_fee'));
        $this->assertSame('75.00', AreaFeeRate::where('area', 'NCR')->value('convenience_fee'));

        $customRef = ModelFeeReference::where('brand', 'HONDA')->where('region', 'NCR')->where('model', 'CIVIC TYPE R CUSTOM')->firstOrFail();
        $this->assertSame('9500.00', $customRef->lto_fee);
        $this->assertTrue((bool) $customRef->is_custom_imported);

        $this->assertDatabaseMissing('model_fee_references', ['brand' => 'HONDA', 'region' => 'NCR', 'model' => 'BRIO']);
        $this->assertTrue(ExcludedFeeModel::where('brand', 'HONDA')->where('region', 'NCR')->where('model', 'BRIO')->exists());

        $this->assertSame('JUAN DELA CRUZ', FeePayee::where('area', 'NCR')->where('channel', FeePayee::CHANNEL_LTO)->value('payee_name'));
        $this->assertSame('ABC PH', FeePayee::where('area', 'NCR')->where('channel', FeePayee::CHANNEL_THIRD_PARTY)->value('payee_name'));

        // Re-export and re-import must show 0 changes (lossless round-trip)
        $secondExportPath = $this->exportWorkbookPath(['brand' => 'HONDA']);
        $roundTripUpload = new UploadedFile($secondExportPath, 'RoundTrip.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->postJson(route('fees.import.preview'), ['fee_file' => $roundTripUpload])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'has_changes' => false,
                'counts' => ['adds' => 0, 'edits' => 0, 'deletes' => 0, 'unrecognized' => 0],
            ]);
    }

    public function test_payee_sheet_check_pay_to_in_lto_and_sop_fees_on_rfp_draft_and_printable_area(): void
    {
        RfpRates::ensureModelFeeReferences();

        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        // Import SOP fees on IH MISC SOP and custom Payees on PAYEE
        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA']);
        $workbook = IOFactory::load($exportPath);
        $ihSheet = $workbook->getSheetByName('IH MISC SOP');
        $payeeSheet = $workbook->getSheetByName('PAYEE');

        $ihNcrRow = $this->findRegionRow($ihSheet, 'NCR');
        $ihSheet->setCellValue("E{$ihNcrRow}", 120.50);
        $ihSheet->setCellValue("F{$ihNcrRow}", 80.25);

        $ncrLtoPayeeRow = $this->findPayeeRow($payeeSheet, 'NCR', 'LIAISON');
        $ncrTpPayeeRow = $this->findPayeeRow($payeeSheet, 'NCR', '3RD-PARTY');
        $payeeSheet->setCellValue("B{$ncrLtoPayeeRow}", 'JUAN DELA CRUZ');
        $payeeSheet->setCellValue("B{$ncrTpPayeeRow}", 'ABC PH');

        $token = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($workbook, 'sop-and-payee.xlsx'),
        ])->assertOk()->json('token');
        $this->postJson(route('fees.import.confirm'), ['token' => $token])->assertOk();

        // Switch to LTO Staff in NCR and create an eligible HONDA CITY vehicle
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'NCR',
            'branch' => 'HONDA MAKATI',
        ]);
        $this->actingAs($staff);

        FeeModelAlias::firstOrCreate(
            ['brand' => 'HONDA', 'normalized_description' => VehicleFeeCatalog::canonicalKey('CITY 1.5 RS CVT')],
            ['model' => 'CITY', 'description' => 'CITY 1.5 RS CVT']
        );

        $unit = LtoRecord::create([
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
            'model' => 'CITY 1.5 RS CVT',
            'customer' => 'SOP DRAFT CUSTOMER',
            'cs_no' => 'SOPDRAFT001',
            'engine_no' => 'ENGSOP001',
            'chassis_no' => 'CHASOP001',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        // 1. Verify /lto inline request composer uses Payee sheet & includes SOP in registration amount
        $ltoHtml = $this->get(route('lto.index', [
            'compose_record' => $unit->id,
            'compose_type' => 'registration',
        ]))->assertOk()->getContent();
        $ltoXpath = $this->xpath($ltoHtml);

        $this->assertSame(1, $ltoXpath->query('//select[@id="composerPayee"]/option[@value="ABC PH"]')->length);
        $this->assertSame(1, $ltoXpath->query('//select[@id="composerPayee"]/option[@value="JUAN DELA CRUZ"]')->length);

        // Expected Liaison total: 5817.00 (LTO) + 200.00 (PNP) + 150.00 (MISC) + 120.50 (PNP SOP) + 80.25 (LTO SOP) + 60.00 (convenience) = 6427.75
        $composerRowAmount = (float) $ltoXpath->evaluate('string(//span[@data-composer-unit-row and @data-record-id="'.$unit->id.'"]/@data-registration-amount)');
        $this->assertSame(6427.75, $composerRowAmount);

        // 2. Stage registration draft and submit RFP
        $draftPayload = [
            'request_type' => LtoRequestWorkflow::REGISTRATION,
            'registration_plate_request_composer' => '1',
            'record_ids' => [$unit->id],
            'from_region' => 'NCR',
            'brand' => 'HONDA',
            'payment_mode' => 'Check',
            'requested_date' => '2026-11-07',
            'request_series_code' => 'HON NCR 11 088 26',
            'to_department' => 'Finance Department',
            'from_department' => 'LTO NCR Department',
            'check_pay_to' => 'JUAN DELA CRUZ',
        ];
        $draftRedirect = $this->post(route('rfp.draft.preview'), $draftPayload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        parse_str((string) parse_url($draftRedirect->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->post(route('rfp.store'), [...$draftPayload, 'draft_token' => $query['draft']])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame('6427.75', $rfp->total_amount);
        $this->assertSame('JUAN DELA CRUZ', $rfp->check_pay_to);

        $pdfBytes = $this->get(route('rfp.export', $rfp))->assertOk()->getContent();
        $pdfPages = (new Parser)->parseContent($pdfBytes)->getPages();
        $this->assertCount(2, $pdfPages);
        $page2Text = $pdfPages[1]->getText();
        foreach (['PNP(SOP)', 'LTO(SOP)', '120.50', '80.25', '6,427.75'] as $expectedToken) {
            $this->assertStringContainsString($expectedToken, $page2Text);
        }
    }

    public function test_adding_and_deleting_third_party_payee_creates_and_removes_provider_sheet_without_affecting_in_house(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        // 1. Add a new 3RD-PARTY payee ("EXPRESS 3P") and a new LIAISON ("NEW LIAISON") inside bordered PAYEE rows
        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA', 'region' => 'NCR']);
        $workbook = IOFactory::load($exportPath);
        $payeeSheet = $workbook->getSheetByName('PAYEE');

        $blank1 = $this->findFirstBlankRow($payeeSheet, 'B', 4);
        $payeeSheet->setCellValue("B{$blank1}", 'EXPRESS 3P');
        $payeeSheet->setCellValue("C{$blank1}", '3RD-PARTY');
        $payeeSheet->setCellValue("D{$blank1}", 'Yes');

        $blank2 = $this->findFirstBlankRow($payeeSheet, 'B', $blank1 + 1);
        $payeeSheet->setCellValue("B{$blank2}", 'NEW LIAISON');
        $payeeSheet->setCellValue("C{$blank2}", 'LIAISON');
        $payeeSheet->setCellValue("D{$blank2}", 'Yes');

        $token = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($workbook, 'add-payees.xlsx'),
        ])->assertOk()->json('token');
        $this->postJson(route('fees.import.confirm'), ['token' => $token])->assertOk();

        $this->assertDatabaseHas('fee_payees', ['area' => 'NCR', 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => 'EXPRESS 3P']);
        $this->assertDatabaseHas('fee_payees', ['area' => 'NCR', 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => 'NEW LIAISON']);

        // Next export must automatically include EXPRESS 3P SERV FEE sheet while Liaisons do NOT generate extra sheets/rows
        $secondExportPath = $this->exportWorkbookPath(['brand' => 'HONDA', 'region' => 'NCR']);
        $book2 = IOFactory::load($secondExportPath);
        $this->assertSame([
            'LTO FEES', 'PAYEE', 'IH MISC SOP', 'RPH SERV FEE', 'EXPRESS 3P SERV FEE', 'DEALERS ACCESS', 'ACCOUNTS ACCESS',
        ], $book2->getSheetNames());

        // Edit EXPRESS 3P SERV FEE service fee independently of RPH SERV FEE (Col C = SERVICE FEE)
        $expressSheet = $book2->getSheetByName('EXPRESS 3P SERV FEE');
        $expressSheet->setCellValue('C4', 1850.00);
        $token2 = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($book2, 'edit-express-3p.xlsx'),
        ])->assertOk()->json('token');
        $this->postJson(route('fees.import.confirm'), ['token' => $token2])->assertOk();

        $cityRef = ModelFeeReference::where('brand', 'HONDA')->where('model', 'CITY')->where('region', 'NCR')->firstOrFail();
        $this->assertSame(1850.0, ThirdPartyFeeSchedule::forReference($cityRef, 'EXPRESS 3P')['service_fee']);
        $this->assertSame(1399.0, ThirdPartyFeeSchedule::forReference($cityRef, 'REHISTRO PH')['service_fee']);

        // 2. Delete EXPRESS 3P from PAYEE — must remove payee without deleting In-House CITY variant!
        $book3 = IOFactory::load($this->exportWorkbookPath(['brand' => 'HONDA', 'region' => 'NCR']));
        $payee3 = $book3->getSheetByName('PAYEE');
        $expressRow = $this->findPayeeRowByName($payee3, 'EXPRESS 3P');
        $this->assertNotNull($expressRow);
        $payee3->setCellValue("B{$expressRow}", '');
        $payee3->setCellValue("C{$expressRow}", '');
        $payee3->setCellValue("D{$expressRow}", '');

        $token3 = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($book3, 'delete-express-3p.xlsx'),
        ])->assertOk()->json('token');
        $this->postJson(route('fees.import.confirm'), ['token' => $token3])->assertOk();

        $this->assertDatabaseMissing('fee_payees', ['area' => 'NCR', 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => 'EXPRESS 3P']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR']);
    }

    public function test_unbordered_or_mismatched_border_entries_outside_table_are_not_recognized_and_prompt_user(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA', 'region' => 'NCR']);
        $workbook = IOFactory::load($exportPath);

        $ltoSheet = $workbook->getSheetByName('LTO FEES');
        $payeeSheet = $workbook->getSheetByName('PAYEE');
        $ihSheet = $workbook->getSheetByName('IH MISC SOP');
        $rphSheet = $workbook->getSheetByName('RPH SERV FEE');

        // 1. Add a vehicle BELOW the bordered table (unbordered) on LTO FEES
        $belowLto = $ltoSheet->getHighestRow() + 3;
        $ltoSheet->setCellValue("B{$belowLto}", 'HONDA');
        $ltoSheet->setCellValue("C{$belowLto}", 'UNBORDERED VEHICLE 2026');
        $ltoSheet->setCellValue("D{$belowLto}", 7999.00);

        // 2. Add a vehicle directly below table with MISMATCHED border style (dashed red instead of thin black)
        $mismatchedRow = $ltoSheet->getHighestRow() + 1;
        $ltoSheet->setCellValue("B{$mismatchedRow}", 'HONDA');
        $ltoSheet->setCellValue("C{$mismatchedRow}", 'DASHED BORDER VEHICLE');
        $ltoSheet->setCellValue("D{$mismatchedRow}", 8111.00);
        $ltoSheet->getStyle("B{$mismatchedRow}:D{$mismatchedRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_DASHED,
                    'color' => ['argb' => 'FFFF0000'],
                ],
            ],
        ]);

        // 3. Add a stray unbordered cell outside table on PAYEE, IH MISC SOP, and RPH SERV FEE (like E147=1399)
        $payeeSheet->setCellValue('E147', 1399);
        $ihSheet->setCellValue('E147', 1399);
        $rphSheet->setCellValue('E147', 1399);

        // 4. Add a VALID vehicle inside the bordered table on LTO FEES alongside the unrecognized ones
        $validRow = $this->findFirstBlankRow($ltoSheet, 'B', 4);
        $ltoSheet->setCellValue("B{$validRow}", 'HONDA');
        $ltoSheet->setCellValue("C{$validRow}", 'BORDERED VALID VEHICLE');
        $ltoSheet->setCellValue("D{$validRow}", 8250.00);

        $previewRes = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($workbook, 'unbordered-test.xlsx'),
        ])->assertOk();

        $data = $previewRes->json();
        $this->assertTrue($data['has_changes']);
        $this->assertTrue($data['has_unrecognized']);
        $this->assertGreaterThanOrEqual(5, $data['counts']['unrecognized']);

        $unrecSheets = collect($data['unrecognized_entries'])->pluck('sheet')->all();
        $this->assertContains('LTO FEES', $unrecSheets);
        $this->assertContains('PAYEE', $unrecSheets);
        $this->assertContains('IH MISC SOP', $unrecSheets);
        $this->assertContains('RPH SERV FEE', $unrecSheets);

        // Only BORDERED VALID VEHICLE is in adds; unbordered / dashed vehicles must NOT be in adds
        $addedTargets = collect($data['adds'])->pluck('target')->all();
        $this->assertContains('HONDA / BORDERED VALID VEHICLE', $addedTargets);
        $this->assertNotContains('HONDA / UNBORDERED VEHICLE 2026', $addedTargets);
        $this->assertNotContains('HONDA / DASHED BORDER VEHICLE', $addedTargets);

        // Confirming applies ONLY the bordered vehicle and NEVER imports unbordered ones
        $this->postJson(route('fees.import.confirm'), ['token' => $data['token']])->assertOk();
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'HONDA', 'model' => 'BORDERED VALID VEHICLE', 'region' => 'NCR']);
        $this->assertDatabaseMissing('model_fee_references', ['model' => 'UNBORDERED VEHICLE 2026']);
        $this->assertDatabaseMissing('model_fee_references', ['model' => 'DASHED BORDER VEHICLE']);
    }

    public function test_missing_data_validation_rejects_incomplete_entries_but_allows_blank_misc(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA', 'region' => 'NCR']);

        // 1. Blank MISC on IH MISC SOP is ALLOWED (treated as 0.00)
        $bookMiscBlank = IOFactory::load($exportPath);
        $bookMiscBlank->getSheetByName('IH MISC SOP')->setCellValue('D4', '');
        $resMisc = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookMiscBlank, 'blank-misc-ok.xlsx'),
        ])->assertOk()->assertJson(['ok' => true, 'has_changes' => true]);
        $this->postJson(route('fees.import.confirm'), ['token' => $resMisc->json('token')])->assertOk();
        $this->assertSame('0.00', AreaFeeRate::where('area', 'NCR')->value('misc_fee'));

        // 2. Missing LTO FEES amount on LTO FEES is REJECTED (422)
        $bookMissingLto = IOFactory::load($exportPath);
        $bookMissingLto->getSheetByName('LTO FEES')->setCellValue('D4', '');
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookMissingLto, 'missing-lto.xlsx'),
        ])->assertStatus(422)->assertSee('Missing or invalid LTO FEES');

        // 3. Missing PNP FEE on IH MISC SOP is REJECTED (422)
        $bookMissingPnp = IOFactory::load($exportPath);
        $bookMissingPnp->getSheetByName('IH MISC SOP')->setCellValue('C4', '');
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookMissingPnp, 'missing-pnp.xlsx'),
        ])->assertStatus(422)->assertSee('Missing or invalid PNP FEE');

        // 4. Blank SERVICE FEE on RPH SERV FEE is ALLOWED (treated as 0.00), while invalid SERVICE FEE and missing CONVENIENCE FEE are REJECTED (422)
        $bookBlankServ = IOFactory::load($exportPath);
        $bookBlankServ->getSheetByName('RPH SERV FEE')->setCellValue('C4', '');
        $resServBlank = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookBlankServ, 'blank-serv-ok.xlsx'),
        ])->assertOk()->assertJson(['ok' => true, 'has_changes' => true]);
        $this->postJson(route('fees.import.confirm'), ['token' => $resServBlank->json('token')])->assertOk();
        $this->assertSame('0.00', AreaFeeRate::where('area', 'NCR')->value('service_fee'));

        $bookInvalidServ = IOFactory::load($exportPath);
        $bookInvalidServ->getSheetByName('RPH SERV FEE')->setCellValue('C4', 'not-a-number');
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookInvalidServ, 'invalid-serv.xlsx'),
        ])->assertStatus(422)->assertSee('Invalid SERVICE FEE');

        $bookMissingConv = IOFactory::load($exportPath);
        $bookMissingConv->getSheetByName('RPH SERV FEE')->setCellValue('D4', '');
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookMissingConv, 'missing-conv.xlsx'),
        ])->assertStatus(422)->assertSee('Missing or invalid CONVENIENCE FEE');

        // Legacy 4-column RPH SERV FEE containing PNP FEE must be REJECTED (422)
        $bookLegacyPnp = IOFactory::load($exportPath);
        $legacyRph = $bookLegacyPnp->getSheetByName('RPH SERV FEE');
        $legacyRph->fromArray([['REGION', 'PNP FEE', 'SERVICE FEE', 'CONVENIENCE FEE']], null, 'B3');
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookLegacyPnp, 'legacy-rph-pnp.xlsx'),
        ])->assertStatus(422)->assertSee('must be REGION, SERVICE FEE, and CONVENIENCE FEE');

        // 5. Payee without any "Yes" region mark on PAYEE is REJECTED (422)
        $bookMissingArea = IOFactory::load($exportPath);
        $payeeSheet = $bookMissingArea->getSheetByName('PAYEE');
        $blankPayee = $this->findFirstBlankRow($payeeSheet, 'B', 4);
        $payeeSheet->setCellValue("B{$blankPayee}", 'ORPHAN PAYEE');
        $payeeSheet->setCellValue("C{$blankPayee}", 'LIAISON');
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($bookMissingArea, 'missing-payee-area.xlsx'),
        ])->assertStatus(422)->assertSee('has no area marked');
    }

    public function test_new_brand_in_lto_fees_prompts_user_supports_decline_and_approve_and_reexports(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA']);
        $workbook = IOFactory::load($exportPath);
        $ltoSheet = $workbook->getSheetByName('LTO FEES');

        $row1 = $this->findFirstBlankRow($ltoSheet, 'B', 4);
        $ltoSheet->setCellValue("B{$row1}", 'TESLA');
        $ltoSheet->setCellValue("C{$row1}", 'MODEL 3 HIGHLAND');
        $ltoSheet->setCellValue("D{$row1}", 6500.00);

        $row2 = $row1 + 1;
        $ltoSheet->setCellValue("B{$row2}", 'LEXUS');
        $ltoSheet->setCellValue("C{$row2}", 'NX 350H HYBRID');
        $ltoSheet->setCellValue("D{$row2}", 9800.00);

        $upload = $this->saveSpreadsheetAsUpload($workbook, 'new-brands.xlsx');
        $preview = $this->postJson(route('fees.import.preview'), ['fee_file' => $upload])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'has_changes' => true,
                'requires_brand_confirmation' => true,
                'counts' => ['new_brands' => 2],
            ]);

        $token = $preview->json('token');

        // Confirming without brand_decisions / approved_new_brands must fail with 422
        $this->postJson(route('fees.import.confirm'), ['token' => $token])
            ->assertStatus(422)
            ->assertSee('Please confirm whether you want to add');

        // Full-page review renders the Yes/No prompt for LTO FEES
        $this->get(route('fees.import.review', ['token' => $token]))
            ->assertOk()
            ->assertSee('New Brand(s) Detected in LTO FEES (2)')
            ->assertSee('TESLA')
            ->assertSee('LEXUS');

        // Approve TESLA, decline LEXUS
        $this->postJson(route('fees.import.confirm'), [
            'token' => $token,
            'brand_decisions' => [
                'TESLA' => 'yes',
                'LEXUS' => 'no',
            ],
        ])->assertOk()->assertJsonFragment([
            'applied_new_brands' => ['TESLA'],
            'skipped_new_brands' => ['LEXUS'],
        ]);

        // TESLA provisioned across all 10 active areas; LEXUS NOT created
        $this->assertSame(10, ModelFeeReference::where('brand', 'TESLA')->where('model', 'MODEL 3 HIGHLAND')->count());
        $this->assertDatabaseMissing('model_fee_references', ['brand' => 'LEXUS']);

        // Next full export includes TESLA / MODEL 3 HIGHLAND in LTO FEES and roundtrips cleanly with 0 changes!
        $reexportPath = $this->exportWorkbookPath();
        $rebook = IOFactory::load($reexportPath);
        $this->assertNotNull($this->findVariantRow($rebook->getSheetByName('LTO FEES'), 'TESLA', 'MODEL 3 HIGHLAND'));
        $rebook->disconnectWorksheets();

        $this->postJson(route('fees.import.preview'), [
            'fee_file' => new UploadedFile($reexportPath, 'Reexport.xlsx', null, null, true),
        ])->assertOk()->assertJson(['ok' => true, 'has_changes' => false]);
    }

    public function test_adding_new_area_validates_cross_sheet_completeness_and_persists_when_complete_with_matching_borders(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA']);

        // 1. Adding BOHOL only on PAYEE (missing IH MISC SOP & RPH SERV FEE) must fail with 422
        $incomplete = IOFactory::load($exportPath);
        $this->addBorderedAreaColumnToPayee($incomplete->getSheetByName('PAYEE'), 'BOHOL', true, true);
        $incompleteRes = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($incomplete, 'incomplete-area.xlsx'),
        ])->assertStatus(422);
        $this->assertStringContainsString('New area "BOHOL" is incomplete', (string) $incompleteRes->json('message'));

        // 2. Adding BOHOL across PAYEE (Liaison + 3rd-Party), IH MISC SOP, and RPH SERV FEE with matching thin black borders succeeds!
        $complete = IOFactory::load($exportPath);
        $this->addBorderedAreaColumnToPayee($complete->getSheetByName('PAYEE'), 'BOHOL', true, true);

        $ihSheet = $complete->getSheetByName('IH MISC SOP');
        $ihBlank = $this->findFirstBlankRow($ihSheet, 'B', 4);
        $ihSheet->setCellValue("B{$ihBlank}", 'BOHOL');
        $ihSheet->setCellValue("C{$ihBlank}", 200);
        $ihSheet->setCellValue("D{$ihBlank}", 120);
        $ihSheet->setCellValue("E{$ihBlank}", 250);
        $ihSheet->setCellValue("F{$ihBlank}", 350);
        $ihSheet->setCellValue("G{$ihBlank}", 60);

        $rphSheet = $complete->getSheetByName('RPH SERV FEE');
        $rphBlank = $this->findFirstBlankRow($rphSheet, 'B', 4);
        $rphSheet->setCellValue("B{$rphBlank}", 'BOHOL');
        $rphSheet->setCellValue("C{$rphBlank}", 1450);
        $rphSheet->setCellValue("D{$rphBlank}", 60);

        $preview = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($complete, 'complete-area.xlsx'),
        ])->assertOk()->assertJson([
            'ok' => true,
            'has_changes' => true,
            'counts' => ['new_areas' => 1],
        ]);

        $this->postJson(route('fees.import.confirm'), ['token' => $preview->json('token')])->assertOk();

        $this->assertDatabaseHas('area_fee_rates', [
            'area' => 'BOHOL',
            'pnp_fee' => '200.00',
            'misc_fee' => '120.00',
            'pnp_sop' => '250.00',
            'lto_sop' => '350.00',
            'third_party_pnp_fee' => '0.00',
            'service_fee' => '1450.00',
            'convenience_fee' => '60.00',
        ]);
        $this->assertDatabaseHas('fee_payees', ['area' => 'BOHOL', 'channel' => FeePayee::CHANNEL_LTO]);
        $this->assertDatabaseHas('fee_payees', ['area' => 'BOHOL', 'channel' => FeePayee::CHANNEL_THIRD_PARTY]);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'BOHOL']);
    }

    public function test_ongoing_registration_rfp_vehicle_preserves_previous_fee_when_scheduled_fees_update(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $ongoingRecord = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'customer' => 'TEST CUSTOMER',
            'cs_no' => 'ONGOING01', 'status' => 'Under Registration', 'yana_status' => 'For Request',
            'lto_fee' => 1200.00, 'pnp_fee' => 200.00, 'misc_fee' => 150.00, 'pnp_sop' => 50.00,
            'lto_sop' => 50.00, 'convenience_fee' => 60.00, 'service_fee' => 0.00, 'total_fee' => 1710.00,
        ]);
        $openRecord = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'customer' => 'TEST CUSTOMER',
            'cs_no' => 'OPENREC01', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'lto_fee' => 1200.00, 'pnp_fee' => 200.00, 'misc_fee' => 150.00, 'pnp_sop' => 50.00,
            'lto_sop' => 50.00, 'convenience_fee' => 60.00, 'service_fee' => 0.00, 'total_fee' => 1710.00,
        ]);

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-TEST-001', 'request_type' => LtoRequestWorkflow::REGISTRATION,
            'request_series_code' => 'REQ-TEST-001', 'status' => 'For Approval', 'from_region' => 'NCR',
            'brand' => 'HONDA', 'payment_mode' => 'Check', 'check_pay_to' => 'LTO',
            'requested_by' => $admin->id, 'requested_date' => now()->toDateString(), 'total_amount' => 1710.00,
        ]);
        $rfp->items()->create([
            'lto_record_id' => $ongoingRecord->id, 'item_description' => 'Registration: CITY', 'amount' => 1710.00,
            'unit_snapshot' => ['cs_no' => 'ONGOING01', 'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 1200.00],
        ]);
        $ongoingRecord->update(['request_series_code' => 'REQ-TEST-001']);

        // Import updated LTO FEES for CITY via 4-sheet workbook
        $exportPath = $this->exportWorkbookPath(['brand' => 'HONDA', 'region' => 'NCR']);
        $book = IOFactory::load($exportPath);
        $ltoSheet = $book->getSheetByName('LTO FEES');
        $cityRow = $this->findVariantRow($ltoSheet, 'HONDA', 'CITY');
        $ltoSheet->setCellValue("D{$cityRow}", 6450.00);

        $token = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($book, 'update-city.xlsx'),
        ])->assertOk()->json('token');
        $this->postJson(route('fees.import.confirm'), ['token' => $token])->assertOk();

        // Ongoing RFP vehicle preserves old fees; open vehicle updates to 6450.00
        $this->assertEquals(1200.00, (float) $ongoingRecord->fresh()->lto_fee);
        $this->assertEquals(1710.00, (float) $ongoingRecord->fresh()->total_fee);
        $this->assertEquals(6450.00, (float) $openRecord->fresh()->lto_fee);
    }

    public function test_admin_creator_reference_workbook_normalizes_brands_flags_stray_cells_and_roundtrips_cleanly(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        // Build a Creator=ADMIN reference workbook mirroring LTO_Fees_All_Brands.xlsx
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('ADMIN');

        $ltoSheet = $book->getActiveSheet()->setTitle('LTO FEES');
        $ltoSheet->fromArray([['BRAND', 'VARIANT', 'LTO FEES']], null, 'B3');
        $sampleVariants = [
            ['OMODA I JAECOO', 'JAECOO EJ6 AWD PREMIUM', 5340],
            ['MERCEDEZ', 'Mercedes Benz GLC 350 e 4M', 6375],
            ['LYNK & CO.', '900 ULTRA', 6690],
            ['FUSO', 'FUSO CANTER FE71 C/C 3.0D MT 4 CYL', 8550],
            ['VINFAST', 'Vinfast VF3', 3870],
            ['HONDA', 'CITY 1.5 RS CVT', 5817],
        ];
        $r = 4;
        foreach ($sampleVariants as [$b, $v, $f]) {
            $ltoSheet->setCellValue("B{$r}", $b);
            $ltoSheet->setCellValue("C{$r}", $v);
            $ltoSheet->setCellValue("D{$r}", $f);
            $r++;
        }
        $this->applyThinBlackBorders($ltoSheet, 'B3:D'.($r - 1));

        $areas = ['NCR', 'SOUTH LUZON', 'NORTH LUZON', 'PALAWAN', 'NEGROS', 'ISABELA', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMSUR'];

        $payeeSheet = $book->createSheet()->setTitle('PAYEE');
        $payeeSheet->fromArray([['PAYEE NAME', 'PAYEE CLASSIFICATION', ...$areas]], null, 'B3');
        $payeeSheet->setCellValue('B4', 'AUGUSTO CEASAR CRUZ');
        $payeeSheet->setCellValue('C4', 'LIAISON');
        $payeeSheet->setCellValue('B5', 'REHISTRO PH');
        $payeeSheet->setCellValue('C5', '3RD-PARTY');
        foreach ($areas as $idx => $lbl) {
            $col = Coordinate::stringFromColumnIndex($idx + 4);
            $payeeSheet->setCellValue("{$col}4", 'Yes');
            $payeeSheet->setCellValue("{$col}5", 'Yes');
        }
        $lastPayeeCol = Coordinate::stringFromColumnIndex(count($areas) + 3);
        $this->applyThinBlackBorders($payeeSheet, "B3:{$lastPayeeCol}5");
        $payeeSheet->setCellValue('E147', 1399); // stray cell like reference file

        $ihSheet = $book->createSheet()->setTitle('IH MISC SOP');
        $ihSheet->fromArray([FeeTemplateImportExportService::IH_MISC_SOP_HEADERS], null, 'B3');
        foreach ($areas as $idx => $lbl) {
            $row = $idx + 4;
            $ihSheet->setCellValue("B{$row}", $lbl);
            $ihSheet->setCellValue("C{$row}", 200);
            if ($lbl === 'NCR') {
                $ihSheet->setCellValue("D{$row}", 150);
            }
            $ihSheet->setCellValue("E{$row}", 150);
            $ihSheet->setCellValue("F{$row}", 450);
            $ihSheet->setCellValue("G{$row}", 60);
        }
        $this->applyThinBlackBorders($ihSheet, 'B3:G'.(count($areas) + 3));
        $ihSheet->setCellValue('E147', 1399);

        $rphSheet = $book->createSheet()->setTitle('RPH SERV FEE');
        $rphSheet->fromArray([FeeTemplateImportExportService::RPH_SERV_FEE_HEADERS], null, 'B3');
        foreach ($areas as $idx => $lbl) {
            $row = $idx + 4;
            $rphSheet->setCellValue("B{$row}", $lbl);
            if ($lbl === 'NCR') {
                $rphSheet->setCellValue("C{$row}", 1399);
            } elseif ($lbl === 'NORTH LUZON') {
                $rphSheet->setCellValue("C{$row}", 1499);
            }
            $rphSheet->setCellValue("D{$row}", 60);
        }
        $this->applyThinBlackBorders($rphSheet, 'B3:D'.(count($areas) + 3));
        $rphSheet->setCellValue('D147', 1399);

        $preview = $this->postJson(route('fees.import.preview'), [
            'fee_file' => $this->saveSpreadsheetAsUpload($book, 'LTO_Fees_All_Brands.xlsx'),
        ])->assertOk()->json();

        // OMODA I JAECOO maps to existing OMODA & JAECOO; only 4 truly new brands prompt confirmation
        $newBrandNames = array_column($preview['new_brands'], 'brand');
        $this->assertEqualsCanonicalizing(['FUSO', 'MERCEDES-BENZ', 'VINFAST', 'LYNK & CO'], $newBrandNames);
        $this->assertSame(3, $preview['counts']['unrecognized']);

        $this->postJson(route('fees.import.confirm'), [
            'token' => $preview['token'],
            'approved_new_brands' => ['FUSO', 'MERCEDES-BENZ', 'VINFAST', 'LYNK & CO'],
        ])->assertOk();

        $this->assertDatabaseHas('model_fee_references', ['brand' => 'OMODA & JAECOO', 'model' => 'JAECOO EJ6 AWD PREMIUM', 'region' => 'NCR', 'lto_fee' => '5340.00']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'MERCEDES-BENZ', 'model' => 'Mercedes Benz GLC 350 e 4M', 'region' => 'NCR', 'lto_fee' => '6375.00']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'LYNK & CO', 'model' => '900 ULTRA', 'region' => 'NCR', 'lto_fee' => '6690.00']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'HONDA', 'model' => 'CITY 1.5 RS CVT', 'region' => 'NCR', 'lto_fee' => '5817.00']);
        $this->assertSame('0.00', AreaFeeRate::where('area', 'NCR')->value('third_party_pnp_fee'));
        $this->assertSame('1399.00', AreaFeeRate::where('area', 'NCR')->value('service_fee'));
        $this->assertSame('1499.00', AreaFeeRate::where('area', 'NORTH LUZON')->value('service_fee'));
        $this->assertSame('0.00', AreaFeeRate::where('area', 'SOUTH LUZON')->value('service_fee'));

        // Re-exporting produces a clean 4-sheet workbook that roundtrips with 0 changes and 0 unrecognized entries
        $cleanExport = $this->exportWorkbookPath();
        $this->postJson(route('fees.import.preview'), [
            'fee_file' => new UploadedFile($cleanExport, 'Clean.xlsx', null, null, true),
        ])->assertOk()->assertJson([
            'ok' => true,
            'has_changes' => false,
            'counts' => ['adds' => 0, 'edits' => 0, 'deletes' => 0, 'unrecognized' => 0],
        ]);
    }

    public function test_scheduled_fees_seeder_populates_exact_2026_dataset_displays_without_third_party_pnp_and_roundtrips(): void
    {
        $this->seed(\Database\Seeders\ScheduledFeesSeeder::class);

        $this->assertSame(2660, ModelFeeReference::count());
        $this->assertSame(16, ModelFeeReference::query()->distinct()->count('brand'));
        $this->assertSame(20, FeePayee::count());
        $this->assertSame('AUGUSTO CEASAR CRUZ', FeePayee::where('area', 'NCR')->where('channel', FeePayee::CHANNEL_LTO)->value('payee_name'));
        $this->assertSame('YSMAEL GUERRERO', FeePayee::where('area', 'SOUTH LUZON')->where('channel', FeePayee::CHANNEL_LTO)->value('payee_name'));
        $this->assertSame('MARIA ANGELA LUZ', FeePayee::where('area', 'CAMARINES SUR')->where('channel', FeePayee::CHANNEL_LTO)->value('payee_name'));
        $this->assertSame(10, FeePayee::where('channel', FeePayee::CHANNEL_THIRD_PARTY)->where('payee_name', 'REHISTRO PH')->count());

        $this->assertSame('1399.00', AreaFeeRate::where('area', 'NCR')->value('service_fee'));
        $this->assertSame('1499.00', AreaFeeRate::where('area', 'NORTH LUZON')->value('service_fee'));
        foreach (['SOUTH LUZON', 'PALAWAN', 'NEGROS', 'ISABELA', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMARINES SUR'] as $zeroSvcArea) {
            $this->assertSame('0.00', AreaFeeRate::where('area', $zeroSvcArea)->value('service_fee'), $zeroSvcArea);
            $this->assertSame('0.00', AreaFeeRate::where('area', $zeroSvcArea)->value('third_party_pnp_fee'), $zeroSvcArea);
            $this->assertSame('60.00', AreaFeeRate::where('area', $zeroSvcArea)->value('convenience_fee'), $zeroSvcArea);
        }

        // Re-running ensureModelFeeReferences must not add back legacy generic models or delete any of the 273 variants
        RfpRates::ensureModelFeeReferences(force: true);
        $this->assertSame(2660, ModelFeeReference::count());
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'XPENG', 'model' => 'X9 EV Long Range (Zero Gravity Seat)', 'region' => 'NCR', 'lto_fee' => '5130.00']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'FUSO', 'model' => 'FUSO CANTER FE71 C/C 3.0D MT 4 CYL', 'region' => 'CEBU', 'lto_fee' => '8550.00']);
        $this->assertDatabaseHas('model_fee_references', ['brand' => 'MERCEDES-BENZ', 'model' => 'G 580', 'region' => 'NCR', 'lto_fee' => '5823.00']);

        // Verify /fees displays XPENG and 3rd-Party (REHISTRO PH) cleanly without any PNP column
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $this->actingAs($admin);

        $tpHtml = $this->get(route('fees.index', [
            'brand' => 'XPENG',
            'payee' => FeePayee::CHANNEL_THIRD_PARTY.'|REHISTRO PH',
        ]))->assertOk()->getContent();
        $xpath = $this->xpath($tpHtml);

        $this->assertSame(0, $xpath->query('//th[@data-col-channel="third_party" and contains(.,"PNP")]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-preset-tp-pnp]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="editHiddenTpPnpFee"]')->length);
        $this->assertStringContainsString('X9 EV Long Range (Zero Gravity Seat)', $tpHtml);
        $this->assertStringContainsString('1,399.00', $tpHtml);
        $this->assertStringContainsString('1,499.00', $tpHtml);

        // Full export contains all 266 normalized variants across 16 brands and 3-column RPH SERV FEE, and roundtrips with 0 changes
        $exportPath = $this->exportWorkbookPath();
        $book = IOFactory::load($exportPath);
        try {
            $ltoSheet = $book->getSheetByName('LTO FEES');
            $dataRows = 0;
            for ($r = 4; $r <= $ltoSheet->getHighestRow(); $r++) {
                if (trim((string) $ltoSheet->getCell("B{$r}")->getValue()) !== '') {
                    $dataRows++;
                }
            }
            $this->assertSame(266, $dataRows);

            $rphSheet = $book->getSheetByName('RPH SERV FEE');
            $this->assertSame(['REGION', 'SERVICE FEE', 'CONVENIENCE FEE'], $rphSheet->rangeToArray('B3:D3')[0]);
            $this->assertNull($rphSheet->getCell('E3')->getValue());
        } finally {
            $book->disconnectWorksheets();
        }

        $this->postJson(route('fees.import.preview'), [
            'fee_file' => new UploadedFile($exportPath, 'ScheduledFees2026.xlsx', null, null, true),
        ])->assertOk()->assertJson([
            'ok' => true,
            'has_changes' => false,
            'counts' => ['adds' => 0, 'edits' => 0, 'deletes' => 0, 'unrecognized' => 0],
        ]);
    }

    private function exportWorkbookPath(array $query = []): string
    {
        $response = $this->get(route('fees.export', $query));
        $response->assertOk();
        $content = $response->streamedContent();
        $tmp = tempnam(sys_get_temp_dir(), 'fee_exp_').'.xlsx';
        file_put_contents($tmp, $content);
        $this->tempFiles[] = $tmp;

        return $tmp;
    }

    private function saveSpreadsheetAsUpload(Spreadsheet $spreadsheet, string $filename): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fee_imp_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmp);
        $this->tempFiles[] = $tmp;

        return new UploadedFile($tmp, $filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function applyThinBlackBorders($sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FF000000'],
                ],
            ],
        ]);
    }

    private function addBorderedAreaColumnToPayee($payeeSheet, string $areaName, bool $markLiaison, bool $markThirdParty): void
    {
        $nextCol = 4;
        while (trim((string) $payeeSheet->getCell(Coordinate::stringFromColumnIndex($nextCol).'3')->getValue()) !== '') {
            $nextCol++;
        }
        $colLetter = Coordinate::stringFromColumnIndex($nextCol);
        $lastRow = $payeeSheet->getHighestRow();
        $payeeSheet->setCellValue("{$colLetter}3", $areaName);
        if ($markLiaison) {
            $payeeSheet->setCellValue("{$colLetter}4", 'Yes');
        }
        if ($markThirdParty) {
            for ($r = 4; $r <= $lastRow; $r++) {
                if (strtoupper(trim((string) $payeeSheet->getCell("C{$r}")->getValue())) === '3RD-PARTY') {
                    $payeeSheet->setCellValue("{$colLetter}{$r}", 'Yes');
                    break;
                }
            }
        }
        $this->applyThinBlackBorders($payeeSheet, "{$colLetter}3:{$colLetter}{$lastRow}");
    }

    private function findVariantRow($sheet, string $brand, string $variant): ?int
    {
        for ($r = 4; $r <= $sheet->getHighestRow(); $r++) {
            $b = strtoupper(trim((string) $sheet->getCell("B{$r}")->getValue()));
            $v = strtoupper(trim((string) $sheet->getCell("C{$r}")->getValue()));
            if ($b === strtoupper($brand) && $v === strtoupper($variant)) {
                return $r;
            }
        }

        return null;
    }

    private function findRegionRow($sheet, string $region): ?int
    {
        $target = RfpRates::canonicalArea($region);
        for ($r = 4; $r <= $sheet->getHighestRow(); $r++) {
            $val = trim((string) $sheet->getCell("B{$r}")->getValue());
            if ($val !== '' && RfpRates::canonicalArea($val) === $target) {
                return $r;
            }
        }

        return null;
    }

    private function findPayeeRow($payeeSheet, string $area, string $classification): ?int
    {
        $targetArea = RfpRates::canonicalArea($area);
        $areaCol = null;
        for ($c = 4; $c <= Coordinate::columnIndexFromString($payeeSheet->getHighestColumn()); $c++) {
            $h = trim((string) $payeeSheet->getCell(Coordinate::stringFromColumnIndex($c).'3')->getValue());
            if ($h !== '' && RfpRates::canonicalArea($h) === $targetArea) {
                $areaCol = Coordinate::stringFromColumnIndex($c);
                break;
            }
        }
        if (! $areaCol) {
            return null;
        }
        for ($r = 4; $r <= $payeeSheet->getHighestRow(); $r++) {
            $cls = strtoupper(trim((string) $payeeSheet->getCell("C{$r}")->getValue()));
            $mark = strtoupper(trim((string) $payeeSheet->getCell("{$areaCol}{$r}")->getValue()));
            if ($cls === strtoupper($classification) && $mark === 'YES') {
                return $r;
            }
        }

        return null;
    }

    private function findPayeeRowByName($payeeSheet, string $payeeName): ?int
    {
        for ($r = 4; $r <= $payeeSheet->getHighestRow(); $r++) {
            if (strcasecmp(trim((string) $payeeSheet->getCell("B{$r}")->getValue()), $payeeName) === 0) {
                return $r;
            }
        }

        return null;
    }

    private function findFirstBlankRow($sheet, string $col, int $startRow = 4): ?int
    {
        for ($r = $startRow; $r <= $sheet->getHighestRow(); $r++) {
            if (trim((string) $sheet->getCell("{$col}{$r}")->getValue()) === '') {
                return $r;
            }
        }

        return null;
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($html);

        return new DOMXPath($dom);
    }
}
