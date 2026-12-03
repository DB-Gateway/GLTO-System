<?php

namespace Tests\Feature;

use App\Models\ExcludedFeeModel;
use App\Models\FeeModelAlias;
use App\Models\ModelFeeReference;
use App\Services\RfpRates;
use App\Services\VehicleFeeCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleFeeCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ModelFeeReference::query()->delete();
        FeeModelAlias::query()->delete();
        ExcludedFeeModel::query()->delete();
    }

    public function test_transmission_variants_require_an_approved_description_mapping(): void
    {
        $fee = $this->fee('HONDA', 'BR-V S', 'NCR', 8000);
        $catalog = app(VehicleFeeCatalog::class);
        foreach (['BR-V S MT', 'BR-V S CVT', 'Honda BR-V S AT 2026', 'br v s'] as $source) {
            if (VehicleFeeCatalog::canonicalKey($source) !== VehicleFeeCatalog::canonicalKey($fee->model)) {
                $this->assertNull($catalog->resolve('HONDA', $source, 'NCR'));
                FeeModelAlias::create(['brand' => 'HONDA', 'model' => $fee->model, 'description' => $source]);
            }
            $this->assertSame($fee->id, $catalog->resolve('HONDA', $source, 'NCR')?->id, $source);
            $this->assertSame(8000.0, RfpRates::ltoFeeForVehicle('HONDA', $source, 'NCR'));
        }
        $this->assertNull($catalog->resolve('HONDA', 'BR-V VX CVT', 'NCR'));
        $this->assertStringContainsString('not an accepted HONDA model', $catalog->validationMessage('HONDA', 'BR-V VX CVT', 'NCR'));
    }

    public function test_current_custom_fee_model_can_be_matched_without_static_costing_support(): void
    {
        $fee = $this->fee('GEELY', 'MONJARO EM-I LUXURY', 'NCR', 9123.45);
        FeeModelAlias::create(['brand' => 'GEELY', 'model' => $fee->model, 'description' => 'Geely Monjaro EM-I Luxury AT 2026']);
        $this->assertSame($fee->id, app(VehicleFeeCatalog::class)->resolve('GEELY', 'Geely Monjaro EM-I Luxury AT 2026', 'NCR')?->id);
        $this->assertSame(9123.45, RfpRates::ltoFeeForVehicle('GEELY', 'Geely Monjaro EM-I Luxury AT 2026', 'NCR'));
    }

    public function test_unknown_or_wrong_brand_models_cannot_use_generic_default_prices_as_approval(): void
    {
        $catalog = app(VehicleFeeCatalog::class);
        $this->fee('HONDA', 'CITY');
        $this->fee('MITSUBISHI', 'MIRAGE');
        $this->assertNull($catalog->resolve('GEELY', 'Geely Monjaro EM-I Luxury', 'NCR'));
        $this->assertNull($catalog->resolve('MITSUBISHI', 'Honda CITY CVT', 'NCR'));
        $this->assertStringContainsString('belongs to HONDA', $catalog->validationMessage('MITSUBISHI', 'Honda CITY CVT', 'NCR'));
        $this->assertNull($catalog->resolve('MITSUBISHI', 'CITY', 'NCR'));
        $this->assertStringContainsString('approved HONDA model', $catalog->validationMessage('MITSUBISHI', 'CITY', 'NCR'));
        $this->assertDatabaseCount('model_fee_references', 2);
    }

    public function test_known_costing_family_requires_a_current_fee_model_and_a_model_boundary(): void
    {
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertNull($catalog->resolve('MITSUBISHI', 'L300 C/C 2.2D MT 2026 (L65NYT-000)', 'NCR'));
        $fee = $this->fee('MITSUBISHI', 'L300', 'NCR', 7777.12);
        $this->assertNull($catalog->resolve('MITSUBISHI', 'L300 C/C 2.2D MT 2026 (L65NYT-000)', 'NCR'));
        $this->assertSame('L300', $catalog->suggestCorrection('MITSUBISHI', 'L300 C/C 2.2D MT 2026 (L65NYT-000)', 'NCR'));
        FeeModelAlias::create(['brand' => 'MITSUBISHI', 'model' => $fee->model, 'description' => 'L300 C/C 2.2D MT 2026 (L65NYT-000)']);
        $this->assertSame($fee->id, $catalog->resolve('MITSUBISHI', 'L300 C/C 2.2D MT 2026 (L65NYT-000)', 'NCR')?->id);
        $this->fee('HONDA', 'CITY');
        $this->assertNull($catalog->resolve('HONDA', 'CITYFAKE', 'NCR'));
    }

    public function test_exclusive_powertrains_are_not_collapsed_into_an_unrelated_gas_model(): void
    {
        $catalog = app(VehicleFeeCatalog::class);
        $this->fee('MITSUBISHI', 'MIRAGE');
        $this->assertNull($catalog->resolve('MITSUBISHI', 'MIRAGE EV 2026', 'NCR'));
        $this->fee('MG', 'MG ZS GAS', 'NCR', 7900);
        $hybrid = $this->fee('MG', 'MG ZS HYBRID', 'NCR', 6300);
        FeeModelAlias::create(['brand' => 'MG', 'model' => $hybrid->model, 'description' => 'MG ZS 1.5L HYBRID+']);
        $this->assertSame($hybrid->id, $catalog->resolve('MG', 'MG ZS 1.5L HYBRID+', 'NCR')?->id);
    }

    public function test_approved_yana_alias_uses_target_model_and_immediately_observes_updated_fees(): void
    {
        $fee = $this->fee('HONDA', 'CITY', 'NCR', 8100);
        $alias = FeeModelAlias::create(['brand' => ' honda ', 'model' => 'CITY', 'description' => 'Yana Special Sedan 2027', 'normalized_description' => 'forged']);
        $this->assertSame(VehicleFeeCatalog::canonicalKey('Yana Special Sedan 2027'), $alias->normalized_description);
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertSame($fee->id, $catalog->resolve('HONDA', 'YANA SPECIAL SEDAN 2027', 'NCR')?->id);
        $this->assertSame(['Yana Special Sedan 2027'], $catalog->aliasesFor('HONDA', 'city'));
        $fee->update(['lto_fee' => 9222]);
        $this->assertSame('9222.00', $catalog->resolve('HONDA', 'Yana Special Sedan 2027', 'NCR')?->lto_fee);
        $fee->delete();
        $this->assertNull($catalog->resolve('HONDA', 'Yana Special Sedan 2027', 'NCR'));
    }

    public function test_competing_aliases_are_reported_as_ambiguous_instead_of_picking_a_model(): void
    {
        $this->fee('HONDA', 'CITY');
        $this->fee('HONDA', 'CIVIC RS');
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'CITY', 'description' => 'SPECIAL SEDAN']);
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'CIVIC RS', 'description' => 'HONDA SPECIAL SEDAN']);
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertNull($catalog->resolve('HONDA', 'SPECIAL SEDAN', 'NCR'));
        $message = $catalog->validationMessage('HONDA', 'SPECIAL SEDAN', 'NCR');
        $this->assertStringContainsString('more than one', $message);
        $this->assertStringContainsString('CITY', $message);
        $this->assertStringContainsString('CIVIC RS', $message);
    }

    public function test_similar_trim_models_are_suggestions_and_never_implicitly_approved(): void
    {
        $this->fee('HONDA', 'CITY', 'NCR', 5817);
        $this->fee('HONDA', 'CITY RS', 'NCR', 6200);
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertNull($catalog->resolve('HONDA', 'CITY 1.5 RS CVT', 'NCR'));
        $this->assertStringContainsString('not an accepted HONDA model', $catalog->validationMessage('HONDA', 'CITY 1.5 RS CVT', 'NCR'));
        $this->assertContains($catalog->suggestCorrection('HONDA', 'CITY 1.5 RS CVT', 'NCR'), ['CITY', 'CITY RS']);
    }

    public function test_literal_names_and_explicit_alias_targets_disambiguate_compact_name_collisions(): void
    {
        $plain = $this->fee('HONDA', 'CRV', 'NCR', 9100);
        $hyphen = $this->fee('HONDA', 'CR-V', 'NCR', 8200);
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertSame($plain->id, $catalog->resolve('HONDA', 'CRV', 'NCR')?->id);
        $this->assertSame($hyphen->id, $catalog->resolve('HONDA', 'CR-V', 'NCR')?->id);
        $this->assertNull($catalog->resolve('HONDA', 'HONDA CR V', 'NCR'));
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'CR-V', 'description' => 'YANA CRV SPECIAL DESCRIPTION']);
        $this->assertSame($hyphen->id, $catalog->resolve('HONDA', 'YANA CRV SPECIAL DESCRIPTION', 'NCR')?->id);
    }

    public function test_regional_fee_precedence_and_explicit_area_exclusion_are_respected(): void
    {
        $ncr = $this->fee('HONDA', 'BR-V S', 'NCR', 8000);
        $cebu = $this->fee('HONDA', 'BR-V S', 'CEBU', 8500);
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'BR-V S', 'description' => 'BR-V S CVT']);
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertSame($cebu->id, $catalog->resolve('HONDA', 'BR-V S CVT', 'CEBU')?->id);
        $this->assertSame($ncr->id, $catalog->resolve('HONDA', 'BR-V S CVT', 'DAVAO')?->id);
        ExcludedFeeModel::create(['brand' => 'HONDA', 'model' => 'BR-V S', 'region' => 'DAVAO']);
        $this->assertNull($catalog->resolve('HONDA', 'BR-V S CVT', 'DAVAO'));
        $this->assertStringContainsString('removed from Fees', $catalog->validationMessage('HONDA', 'BR-V S CVT', 'DAVAO'));
    }

    public function test_current_area_fee_wins_over_an_equivalent_literal_label_in_another_area(): void
    {
        $this->fee('HONDA', 'CRV', 'NCR', 8000);
        $cebu = $this->fee('HONDA', 'CR-V', 'CEBU', 8500);
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'CRV', 'description' => 'HONDA APPROVED SUV']);
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertSame($cebu->id, $catalog->resolve('HONDA', 'CRV', 'CEBU')?->id);
        $this->assertSame($cebu->id, $catalog->resolve('HONDA', 'HONDA APPROVED SUV', 'CEBU')?->id);
        $this->assertSame(8500.0, RfpRates::ltoFeeForVehicle('HONDA', 'HONDA APPROVED SUV', 'CEBU'));
    }

    public function test_model_specific_payees_match_yana_descriptions_but_ncr_payee_does_not_leak_to_another_area(): void
    {
        $ncr = $this->fee('HONDA', 'BR-V S', 'NCR', 8000);
        $ncr->update(['lto_payee' => 'NCR MODEL PAYEE', 'third_party_payee' => 'NCR MODEL PROVIDER']);
        FeeModelAlias::create(['brand' => 'HONDA', 'model' => 'BR-V S', 'description' => 'BR-V S CVT']);
        $this->assertSame('NCR MODEL PAYEE', RfpRates::ltoPayeeFor('NCR', 'HONDA', 'BR-V S CVT'));
        $this->assertSame('NCR MODEL PROVIDER', RfpRates::thirdPartyPayeeFor('NCR', 'HONDA', 'BR-V S CVT'));
        $this->assertNotSame('NCR MODEL PAYEE', RfpRates::ltoPayeeFor('CEBU', 'HONDA', 'BR-V S CVT'));
        $this->assertNotSame('NCR MODEL PROVIDER', RfpRates::thirdPartyPayeeFor('CEBU', 'HONDA', 'BR-V S CVT'));
    }

    public function test_accepted_models_are_only_the_current_brand_catalog_and_reads_never_seed_defaults(): void
    {
        $this->fee('HONDA', 'CITY');
        $this->fee('HONDA', 'CITY', 'CEBU');
        $this->fee('MG', 'MG 5');
        $catalog = app(VehicleFeeCatalog::class);
        $this->assertSame(['CITY'], $catalog->acceptedModels('HONDA'));
        $this->assertSame([], $catalog->acceptedModels('GEELY'));
        $this->assertNull($catalog->resolve('HONDA', 'BRIO', 'NCR'));
        $this->assertDatabaseCount('model_fee_references', 3);
    }

    private function fee(string $brand, string $model, string $area = 'NCR', float $amount = 8000): ModelFeeReference
    {
        return ModelFeeReference::create(['brand' => $brand, 'model' => $model, 'region' => $area,
            'lto_fee' => $amount, 'pnp_fee' => 200, 'misc_fee' => 0, 'use_model_fees' => true]);
    }
}
