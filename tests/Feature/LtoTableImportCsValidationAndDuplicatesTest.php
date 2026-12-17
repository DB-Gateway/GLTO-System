<?php

namespace Tests\Feature;

use App\Models\FeeModelAlias;
use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\EmergencyUploadBackup;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleFields;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LtoTableImportCsValidationAndDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        RfpRates::ensureModelFeeReferences();
        FeeModelAlias::firstOrCreate(
            ['brand' => 'MITSUBISHI', 'normalized_description' => VehicleFeeCatalog::canonicalKey('L300 C/C 2.2D MT 2026')],
            ['model' => 'L300', 'description' => 'L300 C/C 2.2D MT 2026']
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_valid_import_keeps_a_private_copy_of_the_original_workbook(): void
    {
        $rows = $this->yanaRows();
        foreach (range(1, 5) as $row) {
            $rows[$row][5] = sprintf('YANA%03d', $row);
        }
        $file = $this->workbook($rows);

        $this->actingAs($this->staff('CAMARINES SUR', 'Maria Santos'))->post(route('lto.import'), [
            'file' => $file,
            'save_as_draft' => 1,
        ])->assertOk()->assertViewIs('lto.import-review');

        $disk = Storage::disk('recovery_backups');
        $copies = iterator_to_array(app(EmergencyUploadBackup::class)->pending($disk));
        $this->assertCount(1, $copies);
        $directory = array_key_first($copies);
        $this->assertSame('vehicle-imports', $copies[$directory]['area']);
        $this->assertSame($file->getClientOriginalName(), $copies[$directory]['original_name']);
        $this->assertSame($file->getContent(), $disk->get($directory.'/file'));
    }

    public static function csNumbersWithSpaces(): array
    {
        return [
            'internal space' => ['YANA 001', 'YANA001'],
            'leading space' => [' YANA-001', 'YANA-001'],
            'trailing space' => ['YANA-001 ', 'YANA-001'],
            'non-breaking space' => ["YANA\u{00A0}001", 'YANA001'],
        ];
    }

    #[DataProvider('csNumbersWithSpaces')]
    public function test_upload_is_blocked_whenever_any_cs_no_contains_a_space(string $csWithSpace, string $expectedCleanedHint): void
    {
        $staff = $this->staff('CAMARINES SUR', 'Maria Santos');
        $rows = $this->yanaRows();
        $rows[1][5] = $csWithSpace;

        $response = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => $this->workbook($rows),
            'save_as_draft' => 1,
        ]);

        $response->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) use ($csWithSpace, $expectedCleanedHint) {
                $summary = implode(' ', $errors['messages'] ?? []);
                $this->assertStringContainsString('1 of 5 uploaded row(s) have a space in CS No.', $summary);
                $this->assertCount(1, $errors['rows']);
                $this->assertSame(2, $errors['rows'][0]['row']);
                $this->assertSame($csWithSpace, $errors['rows'][0]['cs_no']);
                $this->assertTrue($errors['rows'][0]['cs_has_space']);
                $this->assertStringContainsString('CS No. contains spaces', implode(' ', $errors['rows'][0]['reasons']));
                $this->assertStringContainsString($expectedCleanedHint, implode(' ', $errors['rows'][0]['hints']));

                return true;
            });

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('vehicle_import_drafts');

        $this->actingAs($staff)->get(route('lto.index'))
            ->assertOk()
            ->assertSee('id="importErrorsModal"', false)
            ->assertSee('1 of 5 uploaded row(s) have a space in CS No.')
            ->assertSee('class="unified-import-cs-space"', false);
    }

    public function test_persist_also_blocks_cs_no_containing_spaces_as_defense_in_depth(): void
    {
        $staff = $this->staff('CAMARINES SUR', 'Maria Santos');
        $preview = app(VehicleSpreadsheet::class)->preview($this->workbook($this->yanaRows()), $staff);
        $preview['rows'][0]['values']['cs_no'] = 'YANA 001';

        try {
            app(VehicleSpreadsheet::class)->persist($preview, $staff, LtoRecord::query(), skipDuplicates: true);
            $this->fail('Persist must reject any CS No. containing spaces.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('CS No. contains spaces', implode(' ', collect($exception->errors())->flatten()->all()));
        }

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_existing_cs_no_shows_count_processor_processed_time_duplicate_copy_and_uploads_only_remaining_on_yes(): void
    {
        $staffA = $this->staff('CAMARINES SUR', 'Juan Dela Cruz');
        $staffB = $this->staff('CAMARINES SUR', 'Ana Reyes');

        $ownUploadedAt = Carbon::create(2026, 11, 20, 10, 15, 0, 'Asia/Manila')->utc();
        $existingOwn = new LtoRecord([
            'bu' => 'CM01',
            'site' => 'CM01-Vehicle',
            'release_date' => '2026-11-10',
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI PILI',
            'business_unit' => 'Mitsubishi CamSur',
            'region' => 'CAMARINES SUR',
            'model' => 'L300 C/C 2.2D MT 2026',
            'color' => 'Silver Metallic',
            'cs_no' => 'YANA-001',
            'engine_no' => 'PREV-ENG-001',
            'chassis_no' => 'PREV-CHS-001',
            'financing_company' => 'PREV BANK',
            'outstanding_balance' => '500000.00',
            'customer' => 'PREVIOUS OWNER ONE',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'created_by' => $staffA->id,
        ]);
        $existingOwn->created_at = $ownUploadedAt;
        $existingOwn->updated_at = $ownUploadedAt;
        $existingOwn->save();

        $colleagueProcessedAt = Carbon::create(2026, 11, 22, 15, 45, 0, 'Asia/Manila')->utc();
        $existingColleague = new LtoRecord([
            'bu' => 'CM01',
            'site' => 'CM01-Vehicle',
            'release_date' => '2026-11-11',
            'brand' => 'MITSUBISHI',
            'branch' => 'MITSUBISHI PILI',
            'business_unit' => 'Mitsubishi CamSur',
            'region' => 'CAMARINES SUR',
            'model' => 'L300 C/C 2.2D MT 2026',
            'color' => 'Jet Black',
            'cs_no' => 'YANA-002',
            'engine_no' => 'PREV-ENG-002',
            'chassis_no' => 'PREV-CHS-002',
            'financing_company' => null,
            'outstanding_balance' => '0.00',
            'customer' => 'PREVIOUS OWNER TWO',
            'status' => 'Processing',
            'yana_status' => 'For Request',
            'created_by' => $staffB->id,
        ]);
        $existingColleague->created_at = Carbon::create(2026, 11, 21, 9, 0, 0, 'Asia/Manila')->utc();
        $existingColleague->updated_at = $colleagueProcessedAt;
        $existingColleague->save();

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-DUP-001',
            'request_type' => 'LTO Registration Fees',
            'from_region' => 'CAMARINES SUR',
            'brand' => 'MITSUBISHI',
            'total_amount' => 1200,
            'status' => 'Processing',
            'requested_by' => $staffB->id,
        ]);
        $rfp->forceFill(['created_at' => $colleagueProcessedAt, 'updated_at' => $colleagueProcessedAt])->save();
        $rfp->items()->create([
            'lto_record_id' => $existingColleague->id,
            'amount' => 1200,
            'item_description' => 'Registration',
        ]);

        $response = $this->actingAs($staffA)->post(route('lto.import'), [
            'file' => $this->workbook($this->yanaRows()),
            'save_as_draft' => 1,
        ]);

        $response->assertOk()
            ->assertViewIs('lto.import-review')
            ->assertSee('id="duplicateImportModal"', false)
            ->assertSee('2 of 5')
            ->assertSee('with existing CS no.')
            ->assertSee('View Duplicate')
            ->assertSee('Juan Dela Cruz ('.$staffA->staff_code.')')
            ->assertSee('Nov 20, 2026 · 10:15 AM')
            ->assertSee('Ana Reyes ('.$staffB->staff_code.')')
            ->assertSee('Nov 22, 2026 · 3:45 PM')
            ->assertSee('PREVIOUS OWNER ONE')
            ->assertSee('PREV-ENG-001')
            ->assertSee('Silver Metallic')
            ->assertSee('PREVIOUS OWNER TWO')
            ->assertSee('PREV-ENG-002')
            ->assertSee('Jet Black')
            ->assertSee('Would you like to upload the remaining 3 records?')
            ->assertSee('No, cancel import')
            ->assertSee('Yes, upload 3 remaining records');

        $token = $response->viewData('token');
        $this->assertDatabaseCount('lto_records', 2);

        // Choosing Yes imports only the 3 remaining new records and leaves both existing records untouched.
        $this->actingAs($staffA)->post(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => 1,
            'skip_duplicates' => 1,
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, '3 vehicle(s)') && str_contains($msg, '2 skipped'));

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame('PREVIOUS OWNER ONE', $existingOwn->fresh()->customer);
        $this->assertSame('Silver Metallic', $existingOwn->fresh()->color);
        $this->assertSame('PREVIOUS OWNER TWO', $existingColleague->fresh()->customer);
        $this->assertSame($staffB->id, $existingColleague->fresh()->created_by);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'YANA-003', 'created_by' => $staffA->id]);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'YANA-004', 'created_by' => $staffA->id]);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'YANA-005', 'created_by' => $staffA->id]);
    }

    public function test_choosing_no_cancels_the_import_without_saving_any_new_records(): void
    {
        $staff = $this->staff('CAMARINES SUR', 'Juan Dela Cruz');
        LtoRecord::create([
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR',
            'model' => 'L300 C/C 2.2D MT 2026', 'color' => 'Polar White', 'cs_no' => 'YANA-001',
            'customer' => 'EXISTING OWNER', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $review = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => $this->workbook($this->yanaRows()),
            'save_as_draft' => 1,
        ])->assertOk()->assertSee('1 of 5')->assertSee('Would you like to upload the remaining 4 records?');

        $token = $review->viewData('token');

        $this->actingAs($staff)->post(route('lto.import.cancel'), ['token' => $token])
            ->assertRedirect(route('lto.index'))
            ->assertSessionHas('success', 'Import cancelled. No records were changed.');

        $this->assertDatabaseCount('lto_records', 1);
        $this->assertDatabaseEmpty('vehicle_import_drafts');
    }

    public function test_all_existing_cs_numbers_show_duplicate_details_without_a_yes_upload_button(): void
    {
        $staff = $this->staff('CAMARINES SUR', 'Juan Dela Cruz');
        foreach (range(1, 5) as $number) {
            LtoRecord::create([
                'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR',
                'model' => 'L300 C/C 2.2D MT 2026', 'color' => 'Polar White', 'cs_no' => sprintf('YANA-%03d', $number),
                'customer' => 'EXISTING '.$number, 'status' => 'Encoded', 'yana_status' => 'For Request',
                'created_by' => $staff->id,
            ]);
        }

        $this->actingAs($staff)->post(route('lto.import'), [
            'file' => $this->workbook($this->yanaRows()),
            'save_as_draft' => 1,
        ])->assertOk()
            ->assertSee('5 of 5')
            ->assertSee('with existing CS no.')
            ->assertSee('All 5 uploaded records already exist.')
            ->assertDontSee('id="continueNonDuplicateImport"', false)
            ->assertDontSee('id="confirmYanaImportButton"', false);
    }

    public function test_reopening_saved_draft_refreshes_newly_created_duplicate_processor_info(): void
    {
        $staffA = $this->staff('CAMARINES SUR', 'Juan Dela Cruz');
        $staffB = $this->staff('CAMARINES SUR', 'Carlo Mendoza');

        $review = $this->actingAs($staffA)->post(route('lto.import'), [
            'file' => $this->workbook($this->yanaRows()),
            'save_as_draft' => 1,
        ])->assertOk()->assertDontSee('id="duplicateImportModal"', false);

        $token = $review->viewData('token');

        $claimedAt = Carbon::create(2026, 11, 25, 14, 30, 0, 'Asia/Manila')->utc();
        $claimed = new LtoRecord([
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR',
            'model' => 'L300 C/C 2.2D MT 2026', 'color' => 'Polar White', 'cs_no' => 'YANA-003',
            'customer' => 'CLAIMED BY COLLEAGUE', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staffB->id,
        ]);
        $claimed->created_at = $claimedAt;
        $claimed->updated_at = $claimedAt;
        $claimed->save();

        $this->actingAs($staffA)->get(route('lto.import.review', ['token' => $token]))
            ->assertOk()
            ->assertSee('id="duplicateImportModal"', false)
            ->assertSee('1 of 5')
            ->assertSee('Carlo Mendoza ('.$staffB->staff_code.')')
            ->assertSee('Nov 25, 2026 · 2:30 PM')
            ->assertSee('CLAIMED BY COLLEAGUE');
    }

    public function test_unskipped_persist_still_prevents_overwriting_another_staff_processors_record(): void
    {
        $staffA = $this->staff('CAMARINES SUR', 'Juan Dela Cruz');
        $staffB = $this->staff('CAMARINES SUR', 'Ana Reyes');

        $foreign = LtoRecord::create([
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR',
            'model' => 'L300 C/C 2.2D MT 2026', 'color' => 'Polar White', 'cs_no' => 'YANA-001',
            'customer' => 'ORIGINAL COLLEAGUE OWNER', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staffB->id,
        ]);

        $importer = app(VehicleSpreadsheet::class);
        $preview = $importer->preview($this->workbook($this->yanaRows()), $staffA);
        $this->assertCount(1, $preview['warnings']);
        $this->assertTrue($preview['warnings'][0]['owned_by_other_staff']);

        try {
            $importer->persist($preview, $staffA, LtoRecord::query(), skipDuplicates: false);
            $this->fail('Unskipped persist must never overwrite another LTO Staff account record.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rows.2', $exception->errors());
        }

        $this->assertSame('ORIGINAL COLLEAGUE OWNER', $foreign->fresh()->customer);
        $this->assertSame($staffB->id, $foreign->fresh()->created_by);
    }

    public function test_skipped_duplicate_with_unmatched_model_does_not_block_uploading_valid_remaining_rows(): void
    {
        $staff = $this->staff('CAMARINES SUR', 'Juan Dela Cruz');
        LtoRecord::create([
            'brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR',
            'model' => 'L300', 'color' => 'Polar White', 'cs_no' => 'YANA-001',
            'customer' => 'EXISTING OWNER', 'status' => 'Encoded', 'yana_status' => 'For Request',
            'created_by' => $staff->id,
        ]);

        $rows = $this->yanaRows();
        $rows[1][3] = 'UNLISTED LEGACY MITSUBISHI VARIANT';

        $review = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => $this->workbook($rows),
            'save_as_draft' => 1,
        ])->assertOk()->assertSee('1 of 5');

        $token = $review->viewData('token');

        $this->actingAs($staff)->post(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => 1,
            'skip_duplicates' => 1,
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, '4 vehicle(s)') && str_contains($msg, '1 skipped'));

        $this->assertDatabaseCount('lto_records', 5);
    }

    private function staff(string $region, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => $region,
            'branch' => 'LTO '.$region.' Department',
        ]);
    }

    private function yanaRows(): array
    {
        $rows = [VehicleFields::headers()];
        foreach (range(1, 5) as $index) {
            $rows[] = [
                'CM01',
                'CM01-Vehicle',
                '2026-11-12',
                'L300 C/C 2.2D MT 2026',
                'Polar White',
                sprintf('YANA-%03d', $index),
                sprintf('ENG-%03d', $index),
                sprintf('CHS-%03d', $index),
                $index === 1 ? 'TEST BANK' : null,
                'CUSTOMER '.$index,
                'Mitsubishi CamSur',
                $index === 1 ? '100000.00' : '0.00',
            ];
        }

        return $rows;
    }

    private function workbook(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'lto-cs-dup-');
        $this->tempFiles[] = $path;
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Released Report LTO View');
        $sheet->fromArray($rows, null, 'A1', true);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, 'YANA Released Report.xlsx', null, null, true);
    }
}
