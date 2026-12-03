<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class LtoImportRejectionReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'LTO NCR Department',
        ]));
    }

    public function test_mixed_upload_fails_atomically_and_shows_rejection_reasons_in_the_lto_modal(): void
    {
        $this->upload([
            ['BRANCH', 'AREA REGION', 'MODEL', 'CS NO', 'CUSTOMER NAME', 'STATUS'],
            ['MG OTIS', 'NCR', 'MG 5', 'VALID-ROW', 'Valid Customer', 'For Request'],
            ['NCR', 'NCR', 'MG 5', 'REJECTED-ROW', 'Rejected Customer', 'For Request'],
            ['MG OTIS', 'NCR', 'MG 5', 'VALID-ROW-2', 'Valid Customer 2', 'For Request'],
            ['MG OTIS', 'NCR', 'MG 5', 'VALID-ROW-3', 'Valid Customer 3', 'For Request'],
            ['MG OTIS', 'NCR', 'MG 5', 'VALID-ROW-4', 'Valid Customer 4', 'For Request'],
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) {
                $this->assertCount(1, $errors['rows']);
                $this->assertSame(3, $errors['rows'][0]['row']);
                $this->assertSame('REJECTED-ROW', $errors['rows'][0]['cs_no']);

                return true;
            })->assertSessionMissing('lto_import');

        $this->get(route('lto.index'))->assertOk()->assertSee('id="importErrorsModal"', false)
            ->assertSee('Import failed')->assertSee('No records were saved.')
            ->assertSee('Worksheet row 3')->assertSee('REJECTED-ROW')->assertSee('BRAND + AREA')
            ->assertDontSee('Continue and Import');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'VALID-ROW']);
        $this->assertDatabaseMissing('lto_records', ['cs_no' => 'REJECTED-ROW']);
    }

    public function test_one_bad_row_reports_both_the_minimum_and_format_errors_without_staging_an_import(): void
    {
        $this->upload([
            ['BRANCH', 'AREA REGION', 'MODEL', 'CS NO', 'CUSTOMER NAME', 'STATUS'],
            ['MAKATI', 'NCR', 'MG 5', 'ALL-REJECTED', 'Customer', 'Closed'],
        ])->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) {
                $this->assertStringContainsString('Minimum 5', implode(' ', $errors['messages']));
                $this->assertSame('ALL-REJECTED', $errors['rows'][0]['cs_no']);

                return true;
            })->assertSessionMissing('lto_import');

        $this->get(route('lto.index'))->assertOk()->assertSee('id="importErrorsModal"', false)
            ->assertSee('Minimum 5')->assertSee('ALL-REJECTED')->assertSee('BRAND + AREA')
            ->assertDontSee('Continue and Import');
        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
        $this->assertSame([], Storage::disk('local')->allFiles('vehicle-imports'));
    }

    public function test_missing_region_column_is_reported_for_every_row_in_the_error_modal(): void
    {
        $rows = [['BRANCH', 'MODEL', 'CS NO', 'CUSTOMER NAME', 'STATUS']];
        for ($index = 1; $index <= 5; $index++) {
            $rows[] = ['MG OTIS', 'MG 5', 'NO-REGION-'.$index, 'Customer '.$index, 'For Request'];
        }

        $this->upload($rows)->assertRedirect(route('lto.index'))
            ->assertSessionHas('vehicle_import_errors', function ($errors) {
                $this->assertCount(5, $errors['rows']);
                foreach ($errors['rows'] as $row) {
                    $this->assertContains('REGION is required in its own AREA REGION or REGION column.', $row['reasons']);
                }

                return true;
            })->assertSessionMissing('lto_import');

        $this->get(route('lto.index'))->assertOk()->assertSee('id="importErrorsModal"', false)
            ->assertSee('NO-REGION-1')->assertSee('NO-REGION-5')
            ->assertSee('REGION is required in its own AREA REGION or REGION column.');
        $this->assertDatabaseEmpty('lto_records');
    }

    private function upload(array $rows): TestResponse
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'lto-review-');
        try {
            (new Xlsx($book))->save($path);

            return $this->post(route('lto.import'), [
                'file' => new UploadedFile($path, 'releases.xlsx', null, null, true),
            ]);
        } finally {
            $book->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
