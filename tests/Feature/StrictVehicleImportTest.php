<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\VehicleSpreadsheet;
use App\Services\VehicleTemplate;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StrictVehicleImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS'];

    private User $uploader;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('registration_documents');
        $this->uploader = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'LTO NCR Department',
        ]);
        $this->actingAs($this->uploader);
    }

    public function test_five_valid_requests_import_with_brand_derived_from_the_preset_branch(): void
    {
        $rows = $this->rows();
        $rows[1][0] = '  mg   otis  ';
        $rows[1][1] = ' ncr ';
        $rows[1][9] = ' For Request ';

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertSessionMissing('vehicle_import_errors')->assertSessionMissing('lto_import');

        $this->assertDatabaseCount('lto_records', 5);
        foreach (LtoRecord::all() as $record) {
            $this->assertSame('MG', $record->brand);
            $this->assertSame('MG OTIS', $record->branch);
            $this->assertSame('NCR', $record->region);
            $this->assertSame('For Request', $record->yana_status);
        }
    }

    public function test_custom_model_and_color_have_no_preset_restriction_and_import_directly(): void
    {
        $rows = $this->rows();
        $rows[1][2] = 'CUSTOM UNLISTED MODEL 2026';
        $rows[1][3] = 'NEON GLOW PURPLE';

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertSessionMissing('vehicle_import_errors')->assertSessionMissing('lto_import');

        $this->assertDatabaseCount('lto_records', 5);
        $record = LtoRecord::where('cs_no', 'STRICT-001')->sole();
        $this->assertSame('CUSTOM UNLISTED MODEL 2026', $record->model);
        $this->assertSame('NEON GLOW PURPLE', $record->color);
    }

    public function test_review_view_does_not_contain_unrecognized_modal_for_custom_model_and_color(): void
    {
        $rows = $this->rows();
        $rows[1][2] = 'CUSTOM MODEL';
        $rows[1][3] = 'CUSTOM COLOR';
        $rows[1][9] = 'Closed';

        $response = $this->upload($rows)->assertOk()->assertViewIs('lto.import-review');
        $response->assertDontSee('Model or color not found')
            ->assertDontSee('id="unrecognizedModal"', false)
            ->assertDontSee('The following model/color combinations do not exist');
    }

    public function test_four_requests_fail_and_blank_rows_and_heading_rows_do_not_reach_the_minimum(): void
    {
        $rows = $this->rows(4);
        array_unshift($rows, ['Daily releases']);
        $rows[] = [];
        $rows[] = ['', '', '', '', '', '', '', '', '', ''];

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), 'Minimum 5'))
            ->assertSessionMissing('lto_import');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public static function invalidStatuses(): array
    {
        return [
            'missing' => [null],
            'lower case' => ['for request'],
            'upper case' => ['FOR REQUEST'],
            'misspelling' => ['For Reqeust'],
            'legacy status' => ['Encoded'],
            'closed case' => ['CLOSED'],
            'repeated whitespace' => ['For  Request'],
        ];
    }

    #[DataProvider('invalidStatuses')]
    public function test_status_presets_are_mandatory_and_cannot_be_normalized_or_corrected_at_confirmation(?string $status): void
    {
        $rows = $this->rows();
        $rows[3][9] = $status;
        $preview = $this->preview($rows);

        $this->assertCount(1, $preview['rejected']);
        $this->assertSame(4, $preview['rejected'][0]['row']);
        $reasons = implode(' ', $preview['rejected'][0]['reasons']);
        $this->assertStringContainsString('For Request', $reasons);
        $this->assertStringContainsString('Closed', $reasons);

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => count($errors['rows']) === 1)
            ->assertSessionMissing('lto_import');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_one_invalid_branch_aborts_the_whole_upload_and_the_modal_explains_the_typo_with_its_worksheet_row(): void
    {
        $rows = $this->rows();
        $rows[2][0] = 'HONDA MAKTI';
        $rows[2][2] = 'Honda City';

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) {
                $this->assertSame(3, $errors['rows'][0]['row']);
                $this->assertSame('STRICT-002', $errors['rows'][0]['cs_no']);
                $this->assertStringContainsString('HONDA MAKATI', implode(' ', $errors['rows'][0]['hints']));

                return true;
            })->assertSessionMissing('lto_import');

        $this->get(route('lto.index'))->assertOk()
            ->assertSee('HONDA MAKTI')->assertSee('HONDA MAKATI')->assertSee('STRICT-002')
            ->assertSee('role="dialog"', false);
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_unknown_area_and_a_known_but_wrong_branch_area_both_explain_the_expected_preset(): void
    {
        $rows = $this->rows();
        $rows[1][0] = 'HONDA CAINTA';
        $rows[1][1] = 'SOUTH LUZN';
        $rows[2][0] = 'HONDA CAINTA';
        $rows[2][1] = 'NCR';
        $preview = $this->preview($rows);

        $this->assertCount(2, $preview['rejected']);
        foreach ($preview['rejected'] as $row) {
            $this->assertStringContainsString('SOUTH LUZON', implode(' ', $row['reasons']));
        }
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_optional_brand_column_must_match_the_branch_and_typo_hints_offer_a_preset_brand(): void
    {
        $rows = $this->rows();
        $rows[0][] = 'BRAND';
        foreach (array_keys($rows) as $index) {
            if ($index > 0) {
                $rows[$index][] = 'MG';
            }
        }
        $rows[1][0] = 'HYUNDAI MAKATI';
        $rows[1][10] = 'HYUNDI';
        $rows[2][10] = 'HONDA';
        $rows[3][10] = '';
        $preview = $this->preview($rows);

        $this->assertCount(3, $preview['rejected']);
        $this->assertStringContainsString('HYUNDAI', implode(' ', $preview['rejected'][0]['hints']));
        $this->assertStringContainsString('MG', implode(' ', $preview['rejected'][1]['reasons']));
        $this->assertStringContainsString('BRAND', implode(' ', $preview['rejected'][2]['reasons']));
        $this->assertCount(2, $preview['rows']);
        $this->assertSame('MG', $preview['rows'][0]['values']['brand']);
    }

    public function test_old_aliases_are_rejected_in_the_workbook_with_the_required_canonical_branch(): void
    {
        $rows = $this->rows();
        $rows[1][0] = 'HONDA FAIRVIEW';
        $preview = $this->preview($rows);

        $this->assertCount(1, $preview['rejected']);
        $this->assertStringContainsString('HONDA FAIRVIEW QC', implode(' ', $preview['rejected'][0]['hints']));
    }

    public function test_omitting_the_status_column_does_not_default_requests_to_a_valid_status(): void
    {
        $rows = array_map(function ($row) {
            array_pop($row);

            return $row;
        }, $this->rows());

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(strtoupper(json_encode($errors)), 'STATUS'))
            ->assertSessionMissing('lto_import');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_duplicate_cs_numbers_in_the_same_workbook_do_not_satisfy_five_distinct_requests(): void
    {
        $rows = $this->rows();
        $rows[5][5] = ' strict-001 ';

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) {
                $text = json_encode($errors);
                $this->assertStringContainsString('STRICT-001', strtoupper($text));
                $this->assertStringContainsString('Minimum 5', $text);

                return true;
            })->assertSessionMissing('lto_import');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_valid_closed_status_retains_the_review_step_and_imports_after_confirmation(): void
    {
        $rows = $this->rows();
        $rows[4][9] = 'Closed';
        $response = $this->upload($rows)->assertOk()->assertViewIs('lto.import-review');

        $this->assertDatabaseEmpty('lto_records');
        $this->post(route('lto.import.confirm'), [
            'token' => $response->viewData('token'), 'confirmed' => 1,
            'closed_documents' => [5 => [
                'official_receipt' => UploadedFile::fake()->createWithContent('strict-or.pdf', "%PDF-1.4\nOfficial Receipt"),
                'certificate_of_registration' => UploadedFile::fake()->createWithContent('strict-cr.pdf', "%PDF-1.4\nCertificate of Registration"),
            ]],
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => 'STRICT-004', 'status' => 'Closed', 'yana_status' => 'Closed']);
        $record = LtoRecord::where('cs_no', 'STRICT-004')->sole();
        $this->assertTrue($record->wasImportedClosed());
        $this->assertTrue($record->importedRegistrationDocumentsComplete());
        $this->assertDatabaseCount('imported_registration_documents', 2);
        $this->assertDatabaseEmpty('payment_requests');
    }

    public function test_matching_vehicle_requires_review_even_in_the_same_area_and_ignores_other_fields(): void
    {
        $existing = $this->existingVehicle([
            'cs_no' => ' strict-001 ', 'model' => ' mg   5 ', 'color' => ' white ',
            'customer' => 'Original Customer', 'engine_no' => 'OLD-ENGINE', 'chassis_no' => 'OLD-CHASSIS',
        ]);
        $response = $this->upload($this->rows())->assertOk()->assertViewIs('lto.import-review')
            ->assertSee('Existing Vehicles Detected')->assertSee('same brand, model and color')
            ->assertSee('MG 5')->assertSee('White');
        $warnings = $response->viewData('preview')['warnings'];
        $this->assertCount(1, $warnings);
        $this->assertSame(2, $warnings[0]['row']);
        $this->assertSame('NCR', $warnings[0]['duplicate_area']);
        $this->assertSame('Original Customer', $existing->fresh()->customer);
        $this->assertDatabaseCount('lto_records', 1);

        $this->post(route('lto.import.confirm'), ['token' => $response->viewData('token'), 'confirmed' => 1, 'skip_duplicates' => 1])
            ->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('lto_records', 5);
        $this->assertSame('Original Customer', $existing->fresh()->customer);
        $this->assertSame('OLD-ENGINE', $existing->fresh()->engine_no);
        $this->assertSame('OLD-CHASSIS', $existing->fresh()->chassis_no);
    }

    public static function conflictingVehicleFields(): array
    {
        return [
            'brand' => ['brand', 'HONDA'],
            'model' => ['model', 'MG ZS'],
            'color' => ['color', 'Black'],
            'missing color' => ['color', null],
        ];
    }

    #[DataProvider('conflictingVehicleFields')]
    public function test_existing_cs_with_conflicting_details_can_be_skipped_to_import_other_rows(string $field, ?string $value): void
    {
        $existing = $this->existingVehicle([$field => $value]);
        $before = $existing->getRawOriginal();
        $response = $this->upload($this->rows())->assertOk()->assertViewIs('lto.import-review')
            ->assertSee('id="duplicateImportModal"', false)->assertSee('Continue with 4 Non-Duplicate Record(s)')
            ->assertSee(strtoupper($field))->assertSee('does not match the existing vehicle');
        $this->assertDatabaseCount('lto_records', 1);
        $this->post(route('lto.import.confirm'), [
            'token' => $response->viewData('token'), 'confirmed' => 1, 'skip_duplicates' => 1,
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, '4 vehicle(s)') && str_contains($message, '1 skipped'));
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertDatabaseCount('lto_records', 5);
    }

    public function test_all_duplicate_rows_show_a_modal_without_an_import_action(): void
    {
        foreach (range(1, 5) as $number) {
            $this->existingVehicle(['cs_no' => sprintf('STRICT-%03d', $number)]);
        }
        $response = $this->upload($this->rows())->assertOk()
            ->assertSee('All records already exist')->assertSee('Cancel Import')
            ->assertDontSee('id="continueNonDuplicateImport"', false)
            ->assertDontSee('id="confirmYanaImportButton"', false);
        $this->post(route('lto.import.cancel'), ['token' => $response->viewData('token')])->assertRedirect(route('lto.index'));
        $this->assertDatabaseCount('lto_records', 5);
    }

    public function test_skipped_closed_duplicate_does_not_require_documents_or_change_existing_status(): void
    {
        $existing = $this->existingVehicle();
        $rows = $this->rows();
        $rows[1][9] = 'Closed';
        $response = $this->upload($rows)->assertOk()->assertDontSee('data-closed-import-row="2"', false);
        $this->post(route('lto.import.confirm'), [
            'token' => $response->viewData('token'), 'confirmed' => 1, 'skip_duplicates' => 1,
        ])->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $this->assertSame('For Request', $existing->fresh()->yana_status);
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseEmpty('imported_registration_documents');
    }

    public function test_skip_duplicates_rechecks_cs_numbers_claimed_after_preview(): void
    {
        $preview = $this->preview($this->rows());
        $existing = $this->existingVehicle(['color' => 'Black']);
        $result = app(VehicleSpreadsheet::class)->persist($preview, $this->uploader, LtoRecord::query(), skipDuplicates: true);
        $this->assertSame(4, $result['imported']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame('Black', $existing->fresh()->color);
        $this->assertDatabaseCount('lto_records', 5);
    }

    #[DataProvider('conflictingVehicleFields')]
    public function test_confirmation_rechecks_vehicle_details_if_the_database_changes_after_preview(string $field, ?string $value): void
    {
        $preview = $this->preview($this->rows());
        // A conflicting CS may be inserted while an otherwise new upload is pending.
        $existing = $this->existingVehicle([$field => $value]);
        $before = $existing->getRawOriginal();
        $this->assertPersistFails($preview);
        $this->assertSame($before, $existing->fresh()->getRawOriginal());
        $this->assertDatabaseCount('lto_records', 1);
    }

    public function test_same_brand_model_and_color_with_a_different_cs_number_is_a_new_vehicle(): void
    {
        $this->existingVehicle(['cs_no' => 'OTHER-CS']);
        $this->upload($this->rows())->assertRedirect(route('lto.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('lto_records', 6);
    }

    public function test_a_conflict_found_during_saving_rolls_back_earlier_rows_in_the_batch(): void
    {
        $existing = $this->existingVehicle(['cs_no' => 'STRICT-004']);
        $preview = $this->preview($this->rows());
        $dispatcher = LtoRecord::getEventDispatcher();
        LtoRecord::setEventDispatcher(clone $dispatcher);
        try {
            LtoRecord::creating(function (LtoRecord $record) use ($existing) {
                if ($record->cs_no === 'STRICT-001') {
                    LtoRecord::whereKey($existing->id)->update(['color' => 'Black']);
                }
            });
            $this->assertPersistFails($preview);
        } finally {
            LtoRecord::setEventDispatcher($dispatcher);
        }
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertSame('White', $existing->fresh()->color);
    }

    private function existingVehicle(array $overrides = []): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'MG', 'model' => 'MG 5', 'color' => 'White', 'cs_no' => 'STRICT-001',
            'branch' => 'MG OTIS', 'region' => 'NCR', 'customer' => 'Existing Customer',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $this->uploader->id,
            ...$overrides,
        ])->fresh();
    }

    public function test_a_stale_or_forged_preview_cannot_bypass_the_minimum_or_strict_status_rules(): void
    {
        $preview = $this->preview($this->rows());
        $preview['rows'][0]['values']['yana_status'] = null;
        $this->assertPersistFails($preview, [2 => 'For Request']);

        $preview = $this->preview($this->rows());
        array_pop($preview['rows']);
        $this->assertPersistFails($preview);

        $preview = $this->preview($this->rows());
        $preview['rejected'] = [[
            'row' => 99, 'cs_no' => 'INVALID-EXTRA', 'branch' => 'MG OTTIS',
            'region' => 'NCR', 'reasons' => ['BRANCH must match a preset.'],
        ]];
        $this->assertPersistFails($preview);

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_invalid_headers_and_file_types_return_the_same_upload_error_modal(): void
    {
        $this->upload([['WRONG HEADERS'], ['Anything']])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => ! empty($errors['messages']))
            ->assertSessionMissing('lto_import');

        $this->post(route('lto.import'), [
            'file' => UploadedFile::fake()->createWithContent('requests.csv', 'BRANCH,AREA REGION'),
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', fn ($errors) => str_contains(implode(' ', $errors['messages']), '.xlsx'))
            ->assertSessionMissing('lto_import');
        $this->get(route('lto.index'))->assertOk()->assertSee('.xlsx')->assertSee('role="dialog"', false);
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_preset_instructions_are_on_the_website_and_not_embedded_in_the_workbook(): void
    {
        $this->get(route('lto.index'))->assertOk()
            ->assertSee('Minimum 5')->assertSee('For Request')->assertSee('Closed')
            ->assertSee('HONDA MAKATI')->assertSee('SOUTH LUZON');

        $book = (new VehicleTemplate)->create();
        try {
            $sheet = $book->getActiveSheet();
            $this->assertSame(self::HEADERS, $sheet->rangeToArray('A1:J1')[0]);
            $this->assertNotContains('Guide - Branches', $book->getSheetNames());
            $this->assertSame([], $sheet->getDataValidationCollection());
            $this->assertNull($book->getNamedRange('VehicleBranchOptions'));
            $this->assertSame(VehicleFields::headers(), $sheet->rangeToArray('A1:M1')[0]);
            foreach ($sheet->rangeToArray('A1:J26') as $row) {
                $this->assertStringNotContainsString('Minimum 5', implode(' ', array_filter($row, 'is_scalar')));
            }
            $this->assertSame(['Proposed template', 'Branch - Guide'], $book->getSheetNames());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function assertPersistFails(array $preview, array $statuses = []): void
    {
        try {
            app(VehicleSpreadsheet::class)->persist($preview, $this->uploader, LtoRecord::query(), $statuses);
            $this->fail('Invalid or undersized staged imports must be revalidated before saving.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    private function rows(int $count = 5): array
    {
        $rows = [self::HEADERS];
        for ($index = 1; $index <= $count; $index++) {
            $identity = sprintf('%03d', $index);
            $rows[] = ['MG OTIS', 'NCR', 'MG 5', 'White', '2026-10-20', 'STRICT-'.$identity,
                'ENGINE-'.$identity, 'CHASSIS-'.$identity, 'CUSTOMER '.$identity, 'For Request'];
        }

        return $rows;
    }

    private function preview(array $rows): array
    {
        return $this->withWorkbook($rows, fn ($file) => app(VehicleSpreadsheet::class)->preview($file, $this->uploader));
    }

    private function upload(array $rows): TestResponse
    {
        return $this->withWorkbook($rows, fn ($file) => $this->post(route('lto.import'), ['file' => $file]));
    }

    private function withWorkbook(array $rows, callable $callback): mixed
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'strict-import-');
        try {
            (new Xlsx($book))->save($path);

            return $callback(new UploadedFile($path, 'requests.xlsx', null, null, true));
        } finally {
            $book->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
