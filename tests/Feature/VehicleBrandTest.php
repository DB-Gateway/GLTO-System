<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\LtoReferenceOption;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\RfpRates;
use App\Support\VehicleBranches;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VehicleBrandTest extends TestCase
{
    use RefreshDatabase;

    private const BRANDS = [
        'MITSUBISHI', 'HONDA', 'KIA', 'SUZUKI', 'HYUNDAI',
        'GEELY', 'OMODA & JAECOO', 'MG', 'CHANGAN', 'JETOUR', 'BAIC',
    ];

    private const REGIONS = [
        'NCR', 'SOUTH LUZON', 'NORTH LUZON', 'PALAWAN', 'NEGROS',
        'ISABELA', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMARINES SUR',
    ];

    public function test_brand_catalog_is_available_without_imported_vehicles(): void
    {
        $brands = LtoReferenceOption::optionsFor('brand')->all();
        $this->assertSame(self::BRANDS, VehicleBranches::brands());
        $this->assertEqualsCanonicalizing(self::BRANDS, $brands);
        $this->assertNotContains('MARKANE MANUFACTURING', $brands);
        $this->assertNotContains('BRP', $brands);
        $this->assertNotContains('FUSO', $brands);
        foreach ($brands as $brand) {
            $this->assertStringNotContainsString('/', $brand);
        }
    }

    public function test_brand_options_deduplicate_case_whitespace_and_combo_aliases_across_data_sources(): void
    {
        User::factory()->create(['brand' => ' Honda ']);
        LtoRecord::create([...$this->payload(), 'brand' => 'hOnDa']);
        ModelFeeReference::create(['brand' => ' Jaeco & Omoda ', 'model' => 'Example', 'region' => 'NCR']);
        LtoReferenceOption::query()->insert([
            ['field' => 'brand', 'value' => 'MG / GEELY'],
            ['field' => 'brand', 'value' => 'kia/geely'],
            ['field' => 'brand', 'value' => 'MARKANE MANUFACTURING'],
            ['field' => 'brand', 'value' => ' ARCHIVED BRAND '],
        ]);

        $options = LtoReferenceOption::optionsFor('brand')->all();
        $this->assertEqualsCanonicalizing(
            [...self::BRANDS, 'ARCHIVED BRAND'],
            $options,
        );
        $this->assertNotContains('MARKANE MANUFACTURING', $options);
        $this->assertNotContains('MG/GEELY', $options);
        $this->assertNotContains('KIA / GEELY', $options);
    }

    #[DataProvider('invalidBrands')]
    public function test_manual_creation_requires_an_available_brand(mixed $brand): void
    {
        $this->staff();

        $this->post(route('lto.store'), [...$this->payload(), 'brand' => $brand])
            ->assertSessionHasErrors('brand');

        $this->assertDatabaseEmpty('lto_records');
        $this->assertDatabaseEmpty('payment_request_sequences');
    }

    public static function invalidBrands(): array
    {
        return [
            'missing' => [null],
            'blank' => [''],
            'unavailable' => ['FORGED BRAND'],
            'removed markane' => ['MARKANE MANUFACTURING'],
            'legacy brand outside dealership roster' => ['BRP'],
            'slash combo' => ['MG/GEELY'],
            'array' => [['HONDA']],
        ];
    }

    public function test_selected_brand_is_normalized_and_takes_precedence_over_branch_and_account_defaults(): void
    {
        $this->staff();
        LtoRecord::create([...$this->payload(), 'brand' => 'MG', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'cs_no' => 'EXISTING']);

        $this->post(route('lto.store'), [...$this->payload(), 'brand' => ' hOnDa ', 'branch' => 'HONDA MAKATI'])
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::where('cs_no', 'NEW-001')->firstOrFail();
        $this->assertSame('HONDA', $record->brand);
        $this->assertSame('Hon NCR 10 001 26', $record->request_series_code);
    }

    #[DataProvider('submittedCreateStatuses')]
    public function test_manual_creation_always_starts_for_request(mixed $status): void
    {
        $this->staff();

        $this->post(route('lto.store'), [...$this->payload(), 'yana_status' => $status])
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $this->assertSame('For Request', LtoRecord::sole()->yana_status);
    }

    public static function submittedCreateStatuses(): array
    {
        return ['closed' => ['Closed'], 'forged' => ['FORGED'], 'blank' => [null], 'array' => [['Closed']]];
    }

    public function test_edit_requires_a_brand_and_still_allows_the_closed_status(): void
    {
        $this->staff();
        $record = LtoRecord::create([...$this->payload(), 'yana_status' => 'For Request']);

        $this->put(route('lto.update', $record), [...$this->payload(), 'brand' => ''])
            ->assertSessionHasErrors('brand');
        $this->assertSame('MG', $record->fresh()->brand);

        $this->put(route('lto.update', $record), [...$this->payload(), 'brand' => 'honda', 'branch' => 'HONDA MAKATI', 'yana_status' => 'Closed'])
            ->assertSessionHasNoErrors()->assertRedirect(route('lto.show', $record));

        $this->assertSame('HONDA', $record->fresh()->brand);
        $this->assertSame('Closed', $record->fresh()->yana_status);
    }

    public function test_forms_offer_required_brand_and_model_dropdowns_without_images_and_only_creation_has_a_fixed_status(): void
    {
        $this->staff();
        $record = LtoRecord::create([...$this->payload(), 'yana_status' => 'Closed']);

        foreach ([route('lto.create'), route('lto.edit', $record)] as $url) {
            $document = $this->document($this->followingRedirects()->get($url)->assertOk()->getContent());
            $this->assertSame(1, $document->query('//select[@id="vehicle_brand" and @name="brand" and @required and @data-brand-select]')->length);
            $this->assertSame(1, $document->query('//select[@id="vehicle_model" and @name="model" and @required and @data-model-select]')->length);
            $this->assertSame(1, $document->query('//select[@id="vehicle_color" and @name="color" and @data-color-select]')->length);
            $this->assertSame(0, $document->query('//input[@name="color" and not(@disabled)]')->length);
            $this->assertSame(1, $document->query('//input[@name="color" and @data-color-manual and @disabled and @hidden]')->length);
            $this->assertSame(1, $document->query('//select[@id="vehicle_branch" and @name="branch" and @required and @data-branch-select]')->length);
            $this->assertSame(1, $document->query('//select[@id="vehicle_region" and @name="region" and @required and @data-region-select]')->length);
            $this->assertSame(0, $document->query('//input[@name="branch"]')->length);
            $this->assertSame(1, $document->query('//input[@name="model" and @data-model-manual and @disabled and @hidden]')->length);
            $this->assertSame(0, $document->query('//*[@data-brand-picker]//img')->length);
            $this->assertSame(0, $document->query('//*[@data-brand-picker]//*[@data-brand-preview or @data-model-preview]')->length);

            $pickerNode = $document->query('//*[@data-brand-picker]')->item(0);
            $modelsByBrand = json_decode($pickerNode->getAttribute('data-brand-models'), true);
            $this->assertIsArray($modelsByBrand);
            $mitsubishiMontero = collect($modelsByBrand['MITSUBISHI'] ?? [])->firstWhere('name', 'MONTERO');
            $this->assertNotNull($mitsubishiMontero);
            $this->assertSame(
                ['Graphite Gray Metallic', 'Jet Black Mica', 'Sterling Silver Metallic', 'White Diamond'],
                array_column($mitsubishiMontero['colors'], 'name'),
            );
            $this->assertArrayNotHasKey('image', $mitsubishiMontero);
            $this->assertArrayNotHasKey('image', $mitsubishiMontero['colors'][0]);

            $branchCatalog = json_decode($pickerNode->getAttribute('data-branch-catalog'), true);
            $this->assertSame(VehicleBranches::entries(), $branchCatalog);
            $this->assertSame('NCR', collect($branchCatalog)->firstWhere('branch', 'HONDA ALABANG')['region']);
            $this->assertSame('SOUTH LUZON', collect($branchCatalog)->firstWhere('branch', 'HONDA CAINTA')['region']);
            $this->assertSame(0, $document->query('//select[@name="brand"]/option[@value="ICAR"]')->length);

            $brands = [];
            foreach ($document->query('//select[@name="brand"]/option[@value!=""]') as $option) {
                $brands[] = $option->getAttribute('value');
            }
            $this->assertEqualsCanonicalizing(self::BRANDS, $brands);

            $regions = [];
            foreach ($document->query('//select[@name="region"]/option[@value!=""]') as $option) {
                $regions[] = $option->getAttribute('value');
            }
            $this->assertSame(self::REGIONS, $regions);
        }

        $create = $this->document($this->get(route('lto.create'))->assertOk()->getContent());
        $this->assertSame(1, $create->query('//input[@name="yana_status" and @value="For Request" and @readonly]')->length);
        $this->assertSame(0, $create->query('//select[@name="yana_status"]')->length);

        $edit = $this->document($this->get(route('lto.edit', $record))->assertOk()->getContent());
        $this->assertSame(1, $edit->query('//select[@name="yana_status"]/option[@value="Closed" and @selected]')->length);
        $this->assertSame(1, $edit->query('//select[@name="brand"]/option[@value="MG" and @selected]')->length);
        $this->assertSame(1, $edit->query('//select[@name="model"]/option[@value="Vehicle Model" and @selected]')->length);
    }

    public function test_a_researched_fuso_model_is_available_with_manual_color_when_no_palette_is_published(): void
    {
        $this->staff();
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'BAIC', 'branch' => 'BAIC BGC', 'region' => 'NCR',
        ]));

        $document = $this->document($this->withSession(['_old_input' => ['model' => 'BAIC X55 Verve Sport']])->get(route('lto.create'))->assertOk()->getContent());
        $this->assertSame(1, $document->query('//input[@id="vehicle_model_manual" and @name="model" and @data-model-manual and @disabled and @hidden]')->length);
        $this->assertSame(1, $document->query('//select[@name="model" and @data-model-select and @required and not(@disabled)]')->length);
        $this->assertSame(1, $document->query('//select[@name="model"]/option[@value="BAIC X55 Verve Sport" and @selected]')->length);
        $this->assertSame(1, $document->query('//input[@id="vehicle_color_manual" and @name="color" and @type="text" and @data-color-manual and @disabled and @hidden]')->length);
        $this->assertSame(1, $document->query('//select[@name="color" and @data-color-select and not(@disabled) and not(@hidden)]')->length);
        $this->assertSame(0, $document->query('//select[@name="model"]/option[@value="BAIC Standard Model"]')->length);

        $this->post(route('lto.store'), [
            ...$this->payload(), 'brand' => 'BAIC', 'branch' => 'BAIC BGC',
            'region' => 'NCR', 'model' => 'X55 Verve Sport', 'color' => 'Arctic White',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::sole();
        $this->assertSame('BAIC', $record->brand);
        $this->assertSame('BAIC BGC', $record->branch);
        $this->assertSame('NCR', $record->region);
        $this->assertSame('X55 Verve Sport', $record->model);
        $this->assertSame('Arctic White', $record->color);
    }

    public function test_vehicle_text_is_rendered_without_vehicle_images_in_dashboard_lto_and_rfp_views(): void
    {
        $staff = $this->staff();
        $record = LtoRecord::create([
            'brand' => 'MITSUBISHI',
            'region' => 'NCR',
            'branch' => 'MITSUBISHI GREENHILLS',
            'model' => 'Xpander GLS 1.5G 2WD AT 2026 (NC1RHT-000)',
            'color' => 'Red Metallic',
            'customer' => 'Vehicle Customer',
            'cs_no' => 'VEH-001',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
        ]);
        foreach ([
            route('dashboard'),
            route('lto.index'),
            route('lto.show', $record),
            route('rfp.index'),
            route('rfp.create', ['brand' => 'MITSUBISHI', 'region' => 'NCR']),
        ] as $url) {
            $response = $this->followingRedirects()->get($url)->assertOk()->assertSee('VEH-001');
            $response->assertDontSee('images/vehicle-inspection/', false)
                ->assertDontSee('images/car-icon.svg', false)
                ->assertDontSee('images/vehicle-brands/', false)
                ->assertDontSee('gls-vehicle-thumb', false);
        }

        $rfp = PaymentRequest::create([
            'rfp_number' => 'RFP-2026-10-0099',
            'request_series_code' => 'Mit NCR 10 001 26',
            'request_type' => 'LTO Registration Fees',
            'brand' => 'MITSUBISHI',
            'from_region' => 'NCR',
            'payment_mode' => 'Check',
            'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'requested_date' => '2026-10-16',
            'total_amount' => 800,
            'amount_in_words' => 'EIGHT HUNDRED AND 00/100 PESOS ONLY',
            'status' => 'Pending',
            'requested_by' => $staff->id,
        ]);
        $rfp->items()->create([
            'lto_record_id' => $record->id,
            'item_description' => 'Registration: Xpander GLS / CS VEH-001',
            'amount' => 800,
            'unit_snapshot' => $record->only(['brand', 'branch', 'customer', 'cs_no', 'engine_no', 'chassis_no', 'model']),
        ]);

        $this->get(route('rfp.show', $rfp))->assertOk()
            ->assertSee('VEH-001')
            ->assertSee('MITSUBISHI')
            ->assertDontSee('images/vehicle-inspection/', false)
            ->assertDontSee('gls-vehicle-thumb', false);
    }

    public function test_unlisted_model_and_color_render_as_text_without_images(): void
    {
        $this->staff();
        $record = LtoRecord::create([
            'brand' => 'MG',
            'region' => 'NCR',
            'branch' => 'MG OTIS',
            'model' => 'Unlisted Custom Model 2026',
            'color' => 'Custom Matte Blue',
            'customer' => 'Imported Custom Customer',
            'cs_no' => 'MG-CUSTOM-001',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
        ]);

        foreach ([
            route('dashboard'),
            route('lto.index'),
            route('lto.show', $record),
        ] as $url) {
            $this->followingRedirects()->get($url)->assertOk()
                ->assertSee('MG-CUSTOM-001')
                ->assertSee('Unlisted Custom Model 2026')
                ->assertDontSee('images/car-icon.svg', false)
                ->assertDontSee('images/vehicle-inspection/', false);
        }
    }

    public function test_topbar_preserves_gateway_branding_without_vehicle_brand_images(): void
    {
        $this->staff();
        $document = $this->document($this->get(route('lto.create'))->assertOk()->getContent());

        $this->assertSame(0, $document->query('//img[contains(@src, "/images/vehicle-brands/")]')->length);
        $this->assertSame(0, $document->query('//*[contains(@class, "gateway-topbar-brand-carousel")]')->length);
        $this->assertGreaterThan(0, $document->query('//img[contains(@src, "gateway-logo")]')->length);
    }

    private function staff(): User
    {
        $this->travelTo(Carbon::create(2026, 10, 16, 12, 0, 0, 'Asia/Manila'));
        $user = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF, 'status' => 'active',
            'brand' => 'MG', 'region' => 'NCR', 'branch' => 'MG OTIS',
        ]);
        $this->actingAs($user);

        return $user;
    }

    private function payload(): array
    {
        return ['brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'model' => 'Vehicle Model',
            'customer' => 'Vehicle Customer', 'cs_no' => 'NEW-001'];
    }

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
