<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use App\Support\VehicleFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class YanaExportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RfpRates::ensureModelFeeReferences();
    }

    public function test_exported_yana_report_can_be_reviewed_and_reimported_without_documents(): void
    {
        $staff = $this->staff();
        for ($i = 1; $i <= 5; $i++) {
            $this->record($staff, '000'.$i, [
                'bu' => 'MGOT01',
                'outstanding_balance' => $i === 1 ? '1.00' : '0.00',
            ]);
        }
        $this->actingAs($staff);
        $export = $this->get(route('lto.export', ['sort_by' => 'id', 'sort_order' => 'asc']))->assertOk();
        $bytes = $export->streamedContent();
        $path = tempnam(sys_get_temp_dir(), 'yana-export-');
        try {
            file_put_contents($path, $bytes);
            $book = IOFactory::load($path);
            try {
                $sheet = $book->getActiveSheet();
                $this->assertSame('Released Report LTO View', $sheet->getTitle());
                $this->assertSame('O', $sheet->getHighestDataColumn());
                $this->assertSame(array_column(VehicleFields::exportDefinitions($staff), 'label'), $sheet->rangeToArray('A1:O1')[0]);
                $this->assertSame('0001', $sheet->getCell('F2')->getValue());
                $this->assertSame('s', $sheet->getCell('F2')->getDataType());
                $this->assertSame('n', $sheet->getCell('O2')->getDataType());
                $this->assertEquals(1, $sheet->getCell('O2')->getValue());
                $this->assertSame(1, $book->getSheetCount());
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            @unlink($path);
        }
        $review = $this->post(route('lto.import'), [
            'file' => UploadedFile::fake()->createWithContent('YANA Released Report.xlsx', $bytes),
        ])->assertOk()->assertViewIs('lto.import-review');
        $review->assertDontSee('name="closed_documents[', false)
            ->assertDontSee('name="transmittal_type"', false)
            ->assertDontSee('import_without_documents', false);
        $token = $review->viewData('token');
        $confirmed = $this->post(route('lto.import.confirm'), ['token' => $token, 'confirmed' => '1']);
        $this->assertNull(session('vehicle_import_errors'), json_encode(session('vehicle_import_errors')));
        $confirmed->assertRedirect(route('lto.index'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('lto_records', 5);
        $this->assertDatabaseHas('lto_records', ['cs_no' => '0001', 'transmittal_type' => 'Financing']);
        $this->assertDatabaseHas('lto_records', ['cs_no' => '0002', 'transmittal_type' => 'Cash']);
        $this->assertDatabaseEmpty('imported_registration_documents');
        $this->assertDatabaseEmpty('vehicle_import_drafts');
    }

    public function test_export_honors_area_delivery_month_search_and_staff_visibility(): void
    {
        $staff = $this->staff();
        $foreign = $this->staff();
        $this->record($staff, 'MATCH-0001');
        $this->record($staff, 'OTHER-MONTH', ['release_date' => '2026-10-01']);
        $this->record($staff, 'OTHER-SEARCH', ['customer' => 'ANOTHER CUSTOMER']);
        $this->record($foreign, 'FOREIGN-OWNER');
        $response = $this->actingAs($staff)->get(route('lto.export', [
            'area' => 'NCR', 'release_month' => '2026-11', 'search' => 'YANA CUSTOMER',
        ]))->assertOk();
        $this->assertSame(['MATCH-0001'], $this->exportedCsNumbers($response));
        $this->assertSame([], $this->exportedCsNumbers($this->get(route('lto.export', ['area' => 'CEBU']))->assertOk()));
    }

    public function test_obsolete_template_and_import_document_submission_routes_are_removed(): void
    {
        $this->actingAs($this->staff());
        $this->assertFalse(Route::has('lto.template'));
        $this->assertFalse(Route::has('lto.import.documents'));
        $this->assertFalse(Route::has('lto.import.documents.undo'));
        $this->get(route('lto.index'))->assertOk()->assertSee('YANA')
            ->assertDontSee('Proposed template')->assertDontSee('data-export-table', false);
    }

    public function test_export_keeps_zero_search_terms_instead_of_exporting_every_vehicle(): void
    {
        $staff = $this->staff();
        $overrides = ['bu' => 'BU', 'site' => 'SITE', 'release_date' => null, 'outstanding_balance' => '11.11'];
        $this->record($staff, 'MATCH0', $overrides);
        $this->record($staff, 'LETTERS', $overrides);
        $this->actingAs($staff);
        foreach (['search', 'unit_search', 'request_search'] as $filter) {
            $index = $this->get(route('lto.index', [$filter => '0']))->assertOk();
            $this->assertSame(['MATCH0'], $index->viewData('rows')->getCollection()->pluck('record.cs_no')->all());
            $this->assertSame(['MATCH0'], $this->exportedCsNumbers($this->get(route('lto.export', [$filter => '0']))->assertOk()));
        }
    }

    public function test_payment_request_keeps_the_authoritative_yana_data_and_hidden_transmittal_type(): void
    {
        $staff = $this->staff();
        $vehicle = $this->record($staff, 'SNAPSHOT-001', ['outstanding_balance' => '1.00', 'transmittal_type' => 'Financing']);
        $this->actingAs($staff)->post(route('rfp.store'), [
            'request_type' => 'LTO Registration Fees', 'brand' => 'MG', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$vehicle->id], 'transmittal_type' => 'Cash',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $snapshot = PaymentRequest::sole()->items()->sole()->unit_snapshot;
        $this->assertSame('MG01', $snapshot['bu']);
        $this->assertSame('MG01-Vehicle', $snapshot['site']);
        $this->assertSame('2026-11-13', $snapshot['release_date']);
        $this->assertSame('WHITE', $snapshot['color']);
        $this->assertSame('1.00', $snapshot['outstanding_balance']);
        $this->assertSame('Financing', $snapshot['transmittal_type']);
        $vehicle->update(['outstanding_balance' => '0.00', 'business_unit' => 'Changed after request']);
        $this->assertSame('1.00', PaymentRequest::sole()->items()->sole()->unit_snapshot['outstanding_balance']);
        $this->assertSame('MG OTIS', PaymentRequest::sole()->items()->sole()->unit_snapshot['business_unit']);
    }

    private function exportedCsNumbers(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'yana-filters-');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            try {
                $sheet = $book->getActiveSheet();

                return $sheet->getHighestDataRow() < 2 ? [] : array_column($sheet->rangeToArray('F2:F'.$sheet->getHighestDataRow()), 0);
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            @unlink($path);
        }
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR', 'branch' => 'MG OTIS']);
    }

    private function record(User $owner, string $cs, array $overrides = []): LtoRecord
    {
        return LtoRecord::create([
            'brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'MG 5',
            'customer' => 'YANA CUSTOMER', 'color' => 'WHITE', 'release_date' => '2026-11-13',
            'cs_no' => $cs, 'engine_no' => 'ENGINE-'.$cs, 'chassis_no' => 'CHASSIS-'.$cs,
            'bu' => 'MG01', 'site' => 'MG01-Vehicle', 'business_unit' => 'MG OTIS',
            'financing_company' => 'N/A', 'outstanding_balance' => '0.00',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $owner->id,
            ...$overrides,
        ]);
    }
}
