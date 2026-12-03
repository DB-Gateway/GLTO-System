<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\VehicleSpreadsheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class YanaImportProgressModalTest extends TestCase
{
    use RefreshDatabase;

    private function samplePreview(): array
    {
        $rows = [];
        foreach (range(1, 5) as $number) {
            $rows[] = ['row' => $number + 1, 'values' => [
                'bu' => '108', 'site' => '108-HONDA MAKATI', 'release_date' => '2026-11-13',
                'model' => 'CITY RS', 'color' => 'WHITE', 'cs_no' => 'YANA-PROG-'.$number,
                'engine_no' => 'ENGINE-'.$number, 'chassis_no' => 'CHASSIS-'.$number,
                'financing_company' => null,
                'customer' => 'SAMPLE CUSTOMER '.$number, 'business_unit' => 'HONDA MAKATI',
                'outstanding_balance' => '0.00',
                'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
                'transmittal_type' => 'Cash',
                'yana_status' => 'For Request',
            ]];
        }

        return [
            '_format' => 'yana-released-report-v1',
            '_filename' => 'YANA released report.xlsx',
            'rows' => $rows,
            'warnings' => [],
            'rejected' => [],
            'errors' => [],
            'skipped' => 0,
            'unrecognized' => [],
            'row_count' => 5,
        ];
    }

    public function test_lto_index_does_not_render_start_import_loading_progress_modal(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);

        $this->actingAs($staff)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertDontSee('id="vehicleImportUploadProgress"', false)
            ->assertDontSee('Uploading YANA report');
    }

    public function test_import_review_renders_centered_rfp_upload_progress_modal_starting_at_one_percent(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);

        $this->mock(VehicleSpreadsheet::class)
            ->shouldReceive('preview')
            ->once()
            ->andReturn($this->samplePreview());

        $response = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => UploadedFile::fake()->create('YANA released report.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'save_as_draft' => true,
        ])->assertOk()->assertViewIs('lto.import-review');

        $response->assertSee('id="confirm-import-loading-modal"', false)
            ->assertSee('class="confirm-import-loading-modal rfp-upload-progress-modal"', false)
            ->assertSee('class="closed-import-upload-card"', false)
            ->assertSee('class="closed-import-upload-spinner"', false)
            ->assertSee('id="confirmImportProgressBar"', false)
            ->assertSee('class="rfp-upload-file-progress"', false)
            ->assertSee('value="1"', false)
            ->assertSee('id="confirmImportProgressPercent"', false)
            ->assertSee('>1%<', false)
            ->assertSee('YANA released report.xlsx')
            ->assertDontSee('Review the vehicle information from your YANA report before importing. Other report columns are ignored. New records start as For Request.');
    }

    public function test_confirm_import_json_returns_redirect_and_preserves_success_flash(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $preview = $this->samplePreview();

        $mock = $this->mock(VehicleSpreadsheet::class);
        $mock->shouldReceive('preview')->once()->andReturn($preview);
        $mock->shouldReceive('applyModelSelections')->once()->andReturn($preview);
        $mock->shouldReceive('persist')->once()->andReturn([
            'imported' => 5,
            'skipped' => 0,
            'duplicatePrompts' => [],
        ]);

        $review = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => UploadedFile::fake()->create('YANA released report.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'save_as_draft' => true,
        ])->assertOk();

        $token = $review->viewData('token');

        $confirm = $this->actingAs($staff)->postJson(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => 1,
            'skip_duplicates' => 1,
        ]);

        $confirm->assertOk()
            ->assertJson([
                'ok' => true,
                'redirect' => route('lto.index'),
                'imported' => 5,
                'skipped' => 0,
            ])
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, '5 vehicle(s)'));
    }

    public function test_confirm_import_json_validation_error_preserves_errors_and_redirects(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $preview = $this->samplePreview();

        $mock = $this->mock(VehicleSpreadsheet::class);
        $mock->shouldReceive('preview')->once()->andReturn($preview);
        $mock->shouldReceive('applyModelSelections')->once()->andReturn($preview);
        $mock->shouldReceive('persist')->once()->andThrow(
            ValidationException::withMessages(['models.2' => 'Select a valid model from Fees.'])
        );

        $review = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => UploadedFile::fake()->create('YANA released report.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'save_as_draft' => true,
        ])->assertOk();

        $token = $review->viewData('token');

        $confirm = $this->actingAs($staff)->postJson(route('lto.import.confirm'), [
            'token' => $token,
            'confirmed' => 1,
            'skip_duplicates' => 1,
        ]);

        $confirm->assertStatus(422)
            ->assertJson([
                'ok' => false,
                'redirect' => route('lto.import.review', ['token' => $token]),
                'message' => 'Select a valid model from Fees.',
            ])
            ->assertSessionHasErrors('models.2');
    }
}
