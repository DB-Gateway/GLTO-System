<?php

namespace Tests\Unit;

use App\Support\VehicleImportHints;
use PHPUnit\Framework\TestCase;

class VehicleImportHintsTest extends TestCase
{
    public function test_it_suggests_close_branch_brand_area_and_status_spellings(): void
    {
        $this->assertContains('Did you mean "HONDA MAKATI"?', VehicleImportHints::suggest('branch', 'HONDA MAKTAI'));
        $this->assertContains('Did you mean "MITSUBISHI"?', VehicleImportHints::suggest('brand', 'MITSUBISH'));
        $this->assertContains('Did you mean "NCR"?', VehicleImportHints::suggest('region', 'NRC'));
        $this->assertSame(['Did you mean "For Request"?'], VehicleImportHints::suggest('yana_status', 'For Requset'));
        $this->assertSame(['Did you mean "Closed"?'], VehicleImportHints::suggest('yana_status', 'Clsoed'));
    }

    public function test_it_suggests_canonical_spacing_casing_accents_and_historical_branch_names(): void
    {
        $this->assertSame(['Did you mean "For Request"?'], VehicleImportHints::suggest('yana_status', '  FOR   REQUEST  '));
        $this->assertSame(['Did you mean "MG LAS PIÑAS"?'], VehicleImportHints::suggest('branch', 'MG LAS PINAS'));
        $this->assertContains('Did you mean "MG LAS PIÑAS"?', VehicleImportHints::suggest('branch', 'MG LAS PIÑSA'));
        $this->assertSame(['Did you mean "HONDA FAIRVIEW QC"?'], VehicleImportHints::suggest('branch', 'HONDA FAIRVIEW'));
        $this->assertSame(['Did you mean "iCAR"?'], VehicleImportHints::suggest('brand', 'icar'));
    }

    public function test_a_known_branch_gives_the_required_brand_and_area_even_when_the_supplied_value_is_unrelated(): void
    {
        $this->assertSame(['Did you mean "SOUTH LUZON"?'], VehicleImportHints::suggest('region', 'DAVAO', 'HONDA CAINTA'));
        $this->assertSame(['Did you mean "HONDA"?'], VehicleImportHints::suggest('brand', 'MG', 'HONDA CAINTA'));
        $this->assertSame(['Did you mean "CEBU"?'], VehicleImportHints::suggest('region', 'NEGROS', 'GEELY TALISAY'));
        $this->assertSame([], VehicleImportHints::suggest('region', 'CEBU', 'GEELY TALISAY'));
        $this->assertSame([], VehicleImportHints::suggest('brand', 'HONDA', 'HONDA CAINTA'));
    }

    public function test_one_missing_word_can_suggest_a_specific_preset(): void
    {
        $this->assertContains('Did you mean "HONDA MARCOS HIGHWAY"?', VehicleImportHints::suggest('branch', 'HONDA MARCOS'));
        $this->assertContains('Did you mean "MITSUBISHI QUEZON AVENUE"?', VehicleImportHints::suggest('branch', 'MITSUBISHI QUEZON'));
        $this->assertContains('Did you mean "SOUTH LUZON"?', VehicleImportHints::suggest('region', 'SOUTH'));
        $this->assertSame([], VehicleImportHints::suggest('branch', 'HONDA'));
    }

    public function test_it_does_not_make_up_distant_suggestions_and_caps_the_number_of_hints(): void
    {
        $this->assertSame([], VehicleImportHints::suggest('branch', 'SOME UNLISTED DEALERSHIP'));
        $this->assertSame([], VehicleImportHints::suggest('brand', 'UNKNOWN'));
        $this->assertSame([], VehicleImportHints::suggest('region', 'MARS'));
        $this->assertSame([], VehicleImportHints::suggest('yana_status', 'Open'));
        $this->assertLessThanOrEqual(3, count(VehicleImportHints::suggest('branch', 'MG SAN PABLOO')));
        $this->assertSame([], VehicleImportHints::suggest('branch', str_repeat('A', 256)));
    }

    public function test_valid_presets_and_non_scalar_values_have_no_typo_hints(): void
    {
        foreach (['branch' => 'HONDA MAKATI', 'brand' => 'HONDA', 'region' => 'NCR', 'yana_status' => 'Closed'] as $field => $value) {
            $this->assertSame([], VehicleImportHints::suggest($field, $value));
        }
        $this->assertSame([], VehicleImportHints::suggest('branch', ['HONDA MAKATI']));
        $this->assertSame([], VehicleImportHints::suggest('unknown_field', 'HONDA MAKTAI'));
        $this->assertSame(['Use "For Request" or "Closed".'], VehicleImportHints::suggest('yana_status', null));
    }
}
