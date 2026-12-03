<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\LtoReferenceOption;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\VehicleSpreadsheet;
use App\Services\VehicleTemplate;
use App\Support\VehicleBranches;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class VehicleBranchImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS'];

    public function test_template_has_separate_branch_and_region_and_correct_column_formats(): void
    {
        $book = (new VehicleTemplate)->create();
        try {
            $sheet = $book->getActiveSheet();
            $this->assertSame(self::HEADERS, $sheet->rangeToArray('A1:J1')[0]);
            $this->assertSame('yyyy-mm-dd', $sheet->getStyle('E2')->getNumberFormat()->getFormatCode());
            foreach (['F2', 'G2', 'H2'] as $cell) {
                $this->assertSame('@', $sheet->getStyle($cell)->getNumberFormat()->getFormatCode());
            }
            $this->assertSame([], $sheet->getDataValidationCollection());
            $this->assertSame([], $sheet->getComments());
            $this->assertSame([
                'customer', 'cs_no', 'model', 'color', 'branch', 'region', 'release_date', 'engine_no', 'chassis_no', 'yana_status',
            ], array_keys(VehicleFields::tableDefinitions()));
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function test_confirmed_roster_branches_are_recognized_with_their_canonical_names(): void
    {
        $branches = [
            'HONDA MAKATI', 'HYUNDAI MAKATI', 'SUZUKI PASONG TAMO', 'KIA SAN PABLO', 'HONDA FAIRVIEW QC',
            'MITSUBISHI FAIRVIEW QC', 'MITSUBISHI QUEZON AVENUE', 'HONDA MARCOS HIGHWAY', 'HONDA CAINTA',
            'GEELY CAINTA', 'MITSUBISHI PASIG', 'MITSUBISHI SUCAT', 'HONDA ALABANG', 'MG LAS PIÑAS',
            'CHANGAN BACOOR', 'MG MARILAO', 'MG ANGELES', 'GEELY ANGELES', 'GEELY TARLAC',
            'HONDA ISABELA', 'SUZUKI STA. ROSA', 'GEELY LIPA', 'SUZUKI PALAWAN',
            'MG SAN PABLO', 'GEELY NAGA', 'MITSUBISHI GREENHILLS', 'HONDA MANILA BAY',
            'BAIC BGC', 'OMODA & JAECOO CARMONA',
        ];
        $rows = [self::HEADERS];
        foreach ($branches as $index => $branch) {
            $rows[] = $this->row('BRANCH-'.$index, $branch, VehicleBranches::find($branch)['region']);
        }

        $preview = $this->preview($rows);

        $this->assertCount(count($branches), $preview['rows']);
        $this->assertSame([], $preview['rejected']);
        $this->assertSame([], $preview['errors']);
        $this->assertSame(array_map(fn ($branch) => VehicleBranches::find($branch)['branch'], $branches),
            array_column(array_column($preview['rows'], 'values'), 'branch'));
        $this->assertContains('MG LAS PIÑAS', array_column(array_column($preview['rows'], 'values'), 'branch'));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_new_localities_and_obsolete_shared_branch_names_are_rejected(): void
    {
        $branches = [
            'KIA OTIS', 'KIA DASMARINAS', 'MG/GEELY ANGELES', 'MITSUBISHI CALAMBA',
            'SUZUKI ALAMINOS', 'MITSUBISHI PILI', 'MITSUBISHI LEGAZPI', 'HONDA NEW LOCALITY',
            'MERCEDES-BENZ GREENHILLS', 'OMODA & JAECOO ALABANG',
        ];
        $rows = [self::HEADERS];
        foreach ($branches as $index => $branch) {
            $rows[] = $this->row('UNLISTED-'.$index, $branch);
        }

        $preview = $this->preview($rows);

        $this->assertSame([], $preview['rows']);
        $this->assertCount(count($branches), $preview['rejected']);
        foreach ($preview['rejected'] as $rejected) {
            $this->assertStringContainsString('available dealership list', implode(' ', $rejected['reasons']));
        }
    }

    public function test_import_normalizes_location_and_accepts_region_and_chassis_heading_aliases(): void
    {
        $headers = self::HEADERS;
        $headers[1] = 'REGION';
        $headers[7] = 'CHASSIS NO.';
        $preview = $this->preview([$headers, $this->row('000007', '  hyundai   makati ', ' ncr ')]);
        $values = $preview['rows'][0]['values'];

        $this->assertSame([], $preview['rejected']);
        $this->assertSame('HYUNDAI MAKATI', $values['branch']);
        $this->assertSame('NCR', $values['region']);
        $this->assertSame('HYUNDAI', $values['brand']);
        $this->assertSame('000007', $values['cs_no']);
        $this->assertSame('0000123', $values['engine_no']);
        $this->assertSame('0000VIN', $values['chassis_no']);
    }

    public function test_configured_or_former_brands_cannot_add_unlisted_dealerships_to_the_import_roster(): void
    {
        LtoReferenceOption::query()->insert([
            ['field' => 'brand', 'value' => 'TOYOTA'],
            ['field' => 'brand', 'value' => 'ARCHIVED BRAND'],
        ]);
        $user = $this->user(User::ROLE_IT_ADMIN);
        $preview = $this->preview([
            self::HEADERS,
            $this->row('CONFIGURED-TOYOTA', ' toyota  makati '),
            $this->row('CONFIGURED-ARCHIVED', 'ARCHIVED BRAND ALABANG'),
            $this->row('FORMER-BRP', 'BRP GATEWAY NCR'),
            $this->row('UNKNOWN-BRAND', 'FORGED BRAND MAKATI'),
            $this->row('VALID-CHANGAN', 'CHANGAN BATANGAS', 'SOUTH LUZON'),
        ], $user);

        $this->assertCount(1, $preview['rows']);
        $this->assertSame('CHANGAN', $preview['rows'][0]['values']['brand']);
        $this->assertCount(4, $preview['rejected']);
        $this->assertSame(['CONFIGURED-TOYOTA', 'CONFIGURED-ARCHIVED', 'FORMER-BRP', 'UNKNOWN-BRAND'], array_column($preview['rejected'], 'cs_no'));
        $this->assertSame([], VehicleFields::branchBrands('ARCHIVED BRAND ALABANG'));

        try {
            app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
            $this->fail('A workbook containing rejected entries must not import its valid entries.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Import failed', implode(' ', $exception->errors()['file']));
        }
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_malformed_branches_and_regions_are_rejected_with_physical_rows_and_reasons(): void
    {
        $preview = $this->preview([
            ['Vehicle releases'],
            self::HEADERS,
            $this->row('REGION-AS-BRANCH', 'NCR'),
            [],
            $this->row('AREA-ONLY', 'MAKATI'),
            $this->row('BRAND-ONLY', 'HONDA'),
            $this->row('UNKNOWN-BRAND', 'UNKNOWN MAKATI'),
            $this->row('MISSING-BRANCH', ''),
            $this->row('MISSING-REGION', 'HONDA MAKATI', ''),
            $this->row('BRANCH-AS-REGION', 'HONDA MAKATI', 'HONDA MAKATI'),
            $this->row('REGION-ABBREVIATION', 'HONDA MAKATI', 'NL'),
        ]);

        $this->assertSame([], $preview['rows']);
        $this->assertSame([3, 5, 6, 7, 8, 9, 10, 11], array_column($preview['rejected'], 'row'));
        $this->assertSame(8, $preview['skipped']);
        foreach ($preview['rejected'] as $rejected) {
            $this->assertSame(['row', 'cs_no', 'branch', 'region', 'brand', 'status', 'reasons', 'hints'], array_keys($rejected));
            $this->assertNotEmpty($rejected['reasons']);
        }
        $this->assertStringContainsString('BRAND + AREA', implode(' ', $preview['rejected'][0]['reasons']));
        $this->assertStringContainsString('REGION', implode(' ', $preview['rejected'][5]['reasons']));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_missing_region_column_and_other_invalid_fields_have_explicit_rejection_reasons(): void
    {
        $preview = $this->preview([
            ['BRANCH', 'MODEL', 'CS NO', 'CUSTOMER NAME', 'RELEASE DATE'],
            ['MG OTIS', 'MG 5', 'MISSING-REGION', 'Customer', '2026-02-31'],
            ['MG OTIS', '', 'MISSING-MODEL', '', 'not-a-date'],
        ]);

        $this->assertSame([], $preview['rows']);
        $this->assertCount(2, $preview['rejected']);
        $this->assertStringContainsString('REGION is required', implode(' ', $preview['rejected'][0]['reasons']));
        $this->assertStringContainsString('RELEASE DATE', implode(' ', $preview['rejected'][0]['reasons']));
        $this->assertStringContainsString('MODEL', implode(' ', $preview['rejected'][1]['reasons']));
        $this->assertStringContainsString('CUSTOMER NAME', implode(' ', $preview['rejected'][1]['reasons']));
    }

    public function test_confirm_persists_a_valid_five_entry_workbook_with_its_explicit_regions(): void
    {
        $user = $this->user(User::ROLE_IT_ADMIN, 'NCR');
        $valid = $this->row('GEELY-ANGELES', ' geely   angeles ', ' north   luzon ');
        $valid[2] = 'Geely Coolray 1.5T SE DCT';
        $preview = $this->preview([
            self::HEADERS, $valid,
            ...$this->validRows('CONFIRM', 4),
        ], $user);

        $result = app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query(), [3 => 'For Request']);

        $this->assertSame(5, $result['imported']);
        $this->assertSame(0, $result['skipped']);
        $this->assertDatabaseHas('lto_records', [
            'cs_no' => 'GEELY-ANGELES', 'brand' => 'GEELY', 'branch' => 'GEELY ANGELES', 'region' => 'NORTH LUZON',
        ]);
        $this->assertStringContainsString('NL', LtoRecord::where('cs_no', 'GEELY-ANGELES')->sole()->request_series_code);
    }

    public function test_an_all_rejected_preview_cannot_be_confirmed(): void
    {
        $preview = $this->preview([self::HEADERS, $this->row('REJECTED', 'NCR')]);
        try {
            app(VehicleSpreadsheet::class)->persist($preview, $this->user(), LtoRecord::query());
            $this->fail('An all-rejected preview must not be saved.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Import failed', implode(' ', $exception->errors()['file']));
        }
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_persistence_revalidates_branch_format_and_rejects_any_reinserted_rejected_row(): void
    {
        $user = $this->user();
        $preview = $this->preview([self::HEADERS, $this->row('READY'), ...$this->validRows('REVALIDATE', 4)], $user);
        $preview['rows'][0]['values']['branch'] = 'MAKATI';
        try {
            app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
            $this->fail('Invalid reviewed values must not be saved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('rows.2', $exception->errors());
        }
        $preview['rows'][0]['values']['branch'] = 'MG NEW LOCALITY';
        try {
            app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
            $this->fail('A well-formatted unlisted branch must not become importable.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('available dealership list', $exception->errors()['rows.2'][0]);
        }
        $preview['rows'][0]['values']['branch'] = 'MG OTIS';
        $preview['rejected'][] = ['row' => 7, 'cs_no' => 'REJECTED', 'reasons' => ['Invalid branch.']];
        try {
            app(VehicleSpreadsheet::class)->persist($preview, $user, LtoRecord::query());
            $this->fail('A reinserted rejected entry must block the entire upload.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Import failed', implode(' ', $exception->errors()['file']));
        }
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public function test_area_scoped_import_rejects_unassigned_region_without_silently_replacing_it(): void
    {
        $user = $this->user();
        $preview = $this->preview([self::HEADERS, $this->row('OUTSIDE', 'HONDA CAINTA', 'SOUTH LUZON')], $user);

        $this->assertSame([], $preview['rows']);
        $this->assertSame('SOUTH LUZON', $preview['rejected'][0]['region']);
        $this->assertStringContainsString('assigned area: NCR', implode(' ', $preview['rejected'][0]['reasons']));
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_assigned_branch_and_existing_record_cannot_bypass_the_staff_area(): void
    {
        $user = $this->user();
        $user->update(['branch' => 'MG BATANGAS']);
        $record = LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG BATANGAS', 'region' => 'SOUTH LUZON',
            'model' => 'MG 5', 'cs_no' => 'EXISTING-VISIBLE', 'customer' => 'Customer',
            'created_by' => $user->id,
        ]);
        $preview = $this->preview([
            self::HEADERS,
            $this->row('ASSIGNED-BRANCH', 'MG BATANGAS', 'SOUTH LUZON'),
            $this->row($record->cs_no, 'MG SAN PABLO', 'SOUTH LUZON'),
            ...array_map(fn ($index) => $this->row('ASSIGNED-PADDING-'.$index, 'MG BATANGAS', 'SOUTH LUZON'), range(1, 3)),
        ], $user);

        $this->assertSame([], $preview['rows']);
        $this->assertCount(5, $preview['rejected']);
        foreach ($preview['rejected'] as $rejected) {
            $this->assertStringContainsString('assigned area: NCR', implode(' ', $rejected['reasons']));
        }
        try {
            app(VehicleSpreadsheet::class)->persist($preview, $user, app(LtoRequestWorkflow::class)->visibleRecords($user));
            $this->fail('An assigned branch cannot bypass the staff area.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('file', $exception->errors());
        }
        $this->assertDatabaseCount('lto_records', 1);
        $this->assertSame('SOUTH LUZON', $record->fresh()->region);
        $this->assertSame('MG BATANGAS', $record->fresh()->branch);
    }

    private function row(string $csNo, string $branch = 'MG OTIS', string $region = 'NCR'): array
    {
        return [$branch, $region, 'MG 5', 'White', '2026-10-01', $csNo, '0000123', '0000VIN', 'Vehicle Customer', 'For Request'];
    }

    private function validRows(string $prefix, int $count): array
    {
        return array_map(fn ($index) => $this->row($prefix.'-'.$index), range(1, $count));
    }

    private function user(string $role = User::ROLE_LTO_STAFF, string $region = 'NCR'): User
    {
        return User::factory()->create([
            'role' => $role, 'status' => 'active', 'region' => $region, 'brand' => 'MG', 'branch' => 'MG OTIS',
        ]);
    }

    private function preview(array $rows, ?User $user = null): array
    {
        return app(VehicleSpreadsheet::class)->preview($this->file($rows), $user);
    }

    private function file(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'vehicle-branch-import-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
