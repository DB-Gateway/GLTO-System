<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\User;
use App\Services\VehicleSpreadsheet;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleFields;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VehicleBranchCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const BRANDS = [
        'MITSUBISHI', 'HONDA', 'KIA', 'SUZUKI', 'HYUNDAI',
        'GEELY', 'OMODA & JAECOO', 'MG', 'CHANGAN', 'JETOUR', 'BAIC',
    ];

    private const HEADERS = ['BRANCH', 'AREA REGION', 'MODEL', 'COLOR', 'RELEASE DATE', 'CS NO', 'ENGINE NO', 'CHASIS NO', 'CUSTOMER NAME', 'STATUS'];

    public function test_roster_contains_all_88_unique_branches_and_the_exact_17_requested_brands(): void
    {
        $entries = VehicleBranches::entries();

        $this->assertSame(self::BRANDS, VehicleBranches::brands());
        $this->assertCount(88, VehicleBranches::AREAS);
        $this->assertCount(75, $entries);
        $this->assertCount(75, array_unique(array_column($entries, 'branch')));
        $this->assertEqualsCanonicalizing(self::BRANDS, array_unique(array_column($entries, 'brand')));

        foreach ($entries as $entry) {
            $this->assertContains($entry['region'], VehicleFields::AREA_BRANCHES);
            $this->assertSame([], VehicleBranches::locationErrors($entry['branch'], $entry['region'], $entry['brand']), $entry['branch']);
        }
    }

    public function test_roster_uses_verified_locations_and_confirmed_service_area_assignments(): void
    {
        foreach ([
            'HONDA MARCOS HIGHWAY' => 'NCR',
            'HONDA CAINTA' => 'SOUTH LUZON',
            'SUZUKI STA. ROSA' => 'SOUTH LUZON',
            'GEELY NAGA' => 'CAMARINES SUR',
            'HONDA ISABELA' => 'ISABELA',
            'MITSUBISHI VALENCIA' => 'CAGAYAN DE ORO',
            'MITSUBISHI TALISAY NEGROS' => 'NEGROS',
            'HONDA TALISAY CEBU' => 'CEBU',
            'GEELY TALISAY' => 'CEBU',
            'MG BOHOL' => 'CEBU',
            'MG BUTUAN' => 'CAGAYAN DE ORO',
        ] as $branch => $area) {
            $this->assertSame($area, VehicleBranches::find($branch)['region'], $branch);
        }

        $this->assertSame('MG LAS PIÑAS', VehicleBranches::find(' mg  las pinas ')['branch']);
        $this->assertNull(VehicleBranches::find('FUSO BATANGAS'));
        $this->assertNull(VehicleBranches::find('iCAR Makati'));
        $this->assertNull(VehicleBranches::find('HONDA UNKNOWN LOCALITY'));
    }

    public function test_create_form_has_exact_brand_options_and_complete_area_aware_branch_catalog(): void
    {
        $this->staff();
        $document = $this->document($this->get(route('lto.create'))->assertOk()->getContent());
        $brands = [];
        foreach ($document->query('//select[@name="brand"]/option[@value!=""]') as $option) {
            $brands[] = $option->getAttribute('value');
        }

        $this->assertSame(self::BRANDS, $brands);
        $this->assertSame(0, $document->query('//select[@name="brand"]/option[@value="ICAR"]')->length);
        $this->assertSame(1, $document->query('//select[@name="branch" and @data-branch-select and @required]')->length);
        $this->assertSame(1, $document->query('//select[@name="region" and @data-region-select and @required]')->length);

        $picker = $document->query('//*[@data-branch-catalog]')->item(0);
        $catalog = json_decode($picker->getAttribute('data-branch-catalog'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(VehicleBranches::entries(), $catalog);
    }

    public function test_researched_brands_have_models_and_unpublished_fuso_colors_allow_manual_entry(): void
    {
        $this->staff('NCR', 'BAIC', 'BAIC BGC');
        $catalog = VehicleBrands::modelsByBrand(VehicleBranches::brands());
        foreach (self::BRANDS as $brand) {
            $this->assertNotEmpty($catalog[$brand]);
        }
        foreach (['FUSO', 'VINFAST', 'LYNK & CO', 'ICAR', 'XPENG', 'MERCEDES-BENZ', 'BRP', 'NISSAN'] as $removedBrand) {
            $this->assertArrayNotHasKey($removedBrand, $catalog);
        }

        $response = $this->withSession(['_old_input' => ['model' => 'BAIC X55 Verve Sport']])->get(route('lto.create'))->assertOk();
        $document = $this->document($response->getContent());
        $this->assertSame(1, $document->query('//input[@name="model" and @data-model-manual and @disabled]')->length);
        $this->assertSame(1, $document->query('//select[@name="model" and @required and not(@disabled)]')->length);
        $this->assertSame(1, $document->query('//input[@name="color" and @data-color-manual and @disabled and @hidden]')->length);
        $this->assertSame(1, $document->query('//select[@name="color" and not(@disabled) and not(@hidden)]')->length);
        $response->assertDontSee('BAIC Standard Model');
    }

    public function test_staff_can_create_a_vehicle_for_a_new_brand_and_its_matching_branch_and_area(): void
    {
        $this->staff('SOUTH LUZON', 'CHANGAN', 'CHANGAN BATANGAS');

        $this->post(route('lto.store'), [
            ...$this->payload(), 'brand' => 'changan', 'branch' => ' changan  batangas ',
            'region' => ' south  luzon ', 'model' => 'ALSVIN', 'color' => 'Polar White',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::sole();
        $this->assertSame('CHANGAN', $record->brand);
        $this->assertSame('CHANGAN BATANGAS', $record->branch);
        $this->assertSame('SOUTH LUZON', $record->region);
        $this->assertSame('ALSVIN', $record->model);
        $this->assertSame('Polar White', $record->color);
        $this->assertSame('For Request', $record->yana_status);
        $this->assertStringContainsString(' SL ', $record->request_series_code);
    }

    #[DataProvider('invalidLocations')]
    public function test_new_vehicles_reject_unknown_or_mismatched_brand_branch_and_area(array $changes, string $field): void
    {
        $this->staff();

        $this->post(route('lto.store'), [...$this->payload(), ...$changes])->assertSessionHasErrors($field);

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public static function invalidLocations(): array
    {
        return [
            'wrong brand' => [['brand' => 'CHANGAN'], 'branch'],
            'wrong area' => [['region' => 'SOUTH LUZON'], 'region'],
            'unlisted locality' => [['branch' => 'HONDA UNKNOWN LOCALITY'], 'branch'],
            'unlisted former brand' => [['brand' => 'BRP', 'branch' => 'BRP GATEWAY NCR'], 'brand'],
            'removed brand not in excel' => [['brand' => 'FUSO', 'branch' => 'FUSO BATANGAS'], 'brand'],
        ];
    }

    public function test_unchanged_legacy_location_can_be_edited_without_rewriting_payment_values(): void
    {
        $this->staff();
        $values = [
            ...$this->payload(), 'brand' => 'BRP', 'branch' => 'BRP GATEWAY NCR',
            'model' => 'Legacy Can-Am model', 'customer' => 'Legacy Customer',
            'lto_fee' => 1000, 'pnp_fee' => 100, 'misc_fee' => 50, 'convenience_fee' => 20, 'service_fee' => 30,
            'short_payment_amount' => 321, 'request_series_code' => 'Legacy NCR 10 001 26',
            'status' => 'Encoded', 'processor_name' => 'Existing Processor',
        ];
        $record = LtoRecord::create($values);
        $paymentValues = $record->only([
            'lto_fee', 'pnp_fee', 'misc_fee', 'convenience_fee', 'service_fee', 'total_fee',
            'short_payment_amount', 'request_series_code', 'status', 'processor_name',
        ]);

        $this->get(route('lto.edit', $record))->assertOk()->assertSee('BRP GATEWAY NCR (legacy)');
        $this->put(route('lto.update', $record), [
            ...$this->payload(), 'brand' => $record->brand, 'branch' => $record->branch,
            'model' => $record->model, 'customer' => 'Updated Legacy Customer',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.show', $record));

        $record->refresh();
        $this->assertSame('Updated Legacy Customer', $record->customer);
        $this->assertSame('BRP', $record->brand);
        $this->assertSame('BRP GATEWAY NCR', $record->branch);
        $this->assertSame('NCR', $record->region);
        $this->assertSame($paymentValues, $record->only(array_keys($paymentValues)));
    }

    public function test_every_roster_branch_imports_with_its_assigned_area_and_infers_its_brand(): void
    {
        $rows = [self::HEADERS];
        foreach (VehicleBranches::entries() as $index => $entry) {
            $rows[] = $this->importRow('ROSTER-'.$index, $entry['branch'], $entry['region']);
        }

        $preview = app(VehicleSpreadsheet::class)->preview($this->file($rows));

        $this->assertSame([], $preview['rejected']);
        $this->assertSame([], $preview['errors']);
        $this->assertSame(75, $preview['row_count']);
        $this->assertCount(75, $preview['rows']);
        foreach ($preview['rows'] as $index => $row) {
            $entry = VehicleBranches::entries()[$index];
            $this->assertSame($entry['brand'], $row['values']['brand'], $entry['branch']);
            $this->assertSame($entry['region'], $row['values']['region']);
        }
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_import_rejects_unknown_branches_and_incorrect_areas_with_visible_row_reasons(): void
    {
        $preview = app(VehicleSpreadsheet::class)->preview($this->file([
            self::HEADERS,
            $this->importRow('VALID-CHANGAN', 'CHANGAN BATANGAS', 'SOUTH LUZON', 'ALSVIN'),
            $this->importRow('WRONG-AREA', 'HONDA MARCOS HIGHWAY', 'SOUTH LUZON'),
            $this->importRow('UNKNOWN-BRANCH', 'HONDA UNKNOWN LOCALITY', 'NCR'),
            $this->importRow('INVALID-AREA', 'HONDA MAKATI', 'METRO MANILA'),
        ]));

        $this->assertCount(1, $preview['rows']);
        $this->assertSame('CHANGAN', $preview['rows'][0]['values']['brand']);
        $this->assertSame([3, 4, 5], array_column($preview['rejected'], 'row'));
        $this->assertStringContainsString('NCR area', implode(' ', $preview['rejected'][0]['reasons']));
        $this->assertStringContainsString('available dealership list', implode(' ', $preview['rejected'][1]['reasons']));
        $this->assertStringContainsString('REGION must be one of', implode(' ', $preview['rejected'][2]['reasons']));
        $this->assertContains('Did you mean "NCR"?', $preview['rejected'][0]['hints']);
        $this->assertContains('Did you mean "NCR"?', $preview['rejected'][2]['hints']);
        $this->assertNotEmpty($preview['errors']);
        $this->assertStringContainsString('Minimum 5 importing requests', $preview['errors'][0]);
        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_lto_table_shares_one_cell_for_branch_and_brand_and_a_separate_area_cell(): void
    {
        $this->staff();
        LtoRecord::create($this->payload());
        $document = $this->document($this->get(route('lto.index'))->assertOk()->getContent());

        $this->assertSame(1, $document->query('//th[@data-sort-field="branch"]//span[text()="BRANCH / BRAND"]')->length);
        $this->assertSame(1, $document->query('//th[@data-sort-field="region"]//span[text()="AREA"]')->length);
        $branchCell = $document->query('//tr[@data-row-kind="unit"]/td[strong[text()="HONDA MAKATI"]]');
        $this->assertSame(1, $branchCell->length);
        $this->assertSame(1, $document->query('.//div[normalize-space()="HONDA"]', $branchCell->item(0))->length);
        $this->assertSame(1, $document->query('//tr[@data-row-kind="unit"]/td[normalize-space()="NCR"]')->length);
    }

    private function staff(string $region = 'NCR', string $brand = 'HONDA', string $branch = 'HONDA MAKATI'): User
    {
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $user = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'region' => $region, 'brand' => $brand, 'branch' => $branch,
        ]);
        $this->actingAs($user);

        return $user;
    }

    private function payload(): array
    {
        return [
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'CITY 1.5 RS CVT', 'color' => 'White', 'customer' => 'Catalog Customer',
            'cs_no' => 'CATALOG-001', 'yana_status' => 'For Request',
        ];
    }

    private function importRow(string $csNo, string $branch, string $area, string $model = 'Example vehicle'): array
    {
        return [$branch, $area, $model, 'White', '2026-10-01', $csNo, '000123', '000VIN', 'Import Customer', 'For Request'];
    }

    private function file(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Proposed template')->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'vehicle-catalog-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent('vehicles.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
