<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\VehicleSpreadsheet;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class YanaImportUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_yana_review_displays_every_vehicle_without_closed_document_requirements(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $rows = [];
        foreach (range(1, 5) as $number) {
            $rows[] = ['row' => $number + 1, 'values' => [
                'bu' => '108', 'site' => '108-HONDA MAKATI', 'release_date' => '2026-11-13',
                'model' => 'CITY RS', 'color' => 'WHITE', 'cs_no' => 'YANA-REVIEW-'.$number,
                'engine_no' => 'ENGINE-'.$number, 'chassis_no' => 'CHASSIS-'.$number,
                'financing_company' => $number === 1 ? 'SAMPLE BANK' : null,
                'customer' => 'SAMPLE CUSTOMER '.$number, 'business_unit' => 'HONDA MAKATI',
                'outstanding_balance' => $number === 1 ? '1.00' : '0.00',
                'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
                'transmittal_type' => $number === 1 ? 'Financing' : 'Cash',
                'yana_status' => 'For Request',
            ]];
        }
        $preview = [
            '_format' => 'yana-released-report-v1', 'rows' => $rows,
            'warnings' => [[
                'row' => 2, 'cs_no' => 'YANA-REVIEW-1', 'model' => 'CITY RS', 'color' => 'WHITE',
                'brand' => 'HONDA', 'status' => 'CLOSED', 'duplicate_prompt' => 'CS number already exists.',
            ]],
            'rejected' => [], 'errors' => [], 'skipped' => 0, 'unrecognized' => [], 'row_count' => 5,
        ];
        $this->mock(VehicleSpreadsheet::class)->shouldReceive('preview')->once()->andReturn($preview);
        $response = $this->actingAs($staff)->post(route('lto.import'), [
            'file' => UploadedFile::fake()->create('YANA released report.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
            'save_as_draft' => true,
        ])->assertOk();
        $html = $response->getContent();
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $table = '//table[@data-table-key="vehicle-import-yana-review"]';
        $this->assertSame(5, $xpath->query($table.'/tbody/tr')->length);
        $this->assertSame(14, $xpath->query($table.'/thead/tr/th')->length);
        $this->assertSame(5, $xpath->query('//form[starts-with(@id,"removeImportRecord-")]')->length);
        foreach (['BU', 'Site', 'Delivery Date', 'Product Description', 'Exterior Color', 'CS Number', 'Engine No.', 'Chassis No.', 'Financing Company', 'Customer Name', 'Description (BU) (Business Unit)', 'Outstanding Balance'] as $label) {
            $response->assertSee($label);
        }
        $this->assertSame(0, $xpath->query('//input[@type="file"] | //input[contains(@name,"closed_documents")] | //input[contains(@name,"closed_physical_plates")] | //input[@name="transmittal_type"] | //select[@name="transmittal_type"]')->length);
        $response->assertDontSee('Source Status')->assertDontSee('Status to Save')
            ->assertDontSee('Registration documents for')->assertDontSee('Physical Plate Available')
            ->assertDontSee('CLOSED')->assertDontSee('Financing</td>', false);
        $this->assertDatabaseEmpty('lto_records');

        if ($captureDirectory = getenv('YANA_UI_CAPTURE_DIR')) {
            if (! is_dir($captureDirectory)) {
                mkdir($captureDirectory, 0777, true);
            }
            file_put_contents($captureDirectory.'/import.html', str_replace(
                ['http://localhost/css/', 'http://localhost/js/', 'http://localhost/images/'],
                ['/css/', '/js/', '/images/'],
                $html,
            ));
        }
    }

    public function test_lto_export_action_uses_yana_with_current_filters_and_no_template_download(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR',
        ]);
        $response = $this->actingAs($staff)->get(route('lto.index', ['search' => 'YANA-UNIT', 'brand' => 'HONDA']))
            ->assertOk()->assertSee('Export YANA')->assertSee('Import YANA')
            ->assertDontSee('Proposed template')->assertDontSee('lto/template', false);
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $exportUrl = $xpath->evaluate('string(//a[starts-with(@href,"'.route('lto.export').'") and @data-loading-skip]/@href)');
        parse_str(parse_url($exportUrl, PHP_URL_QUERY), $filters);
        $this->assertSame('YANA-UNIT', $filters['search']);
        $this->assertSame('HONDA', $filters['brand']);
        $this->assertSame(0, $xpath->query('//button[@data-export-table]')->length);
    }
}
