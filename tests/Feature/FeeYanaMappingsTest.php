<?php

namespace Tests\Feature;

use App\Models\FeeModelAlias;
use App\Models\ModelFeeReference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeeYanaMappingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_fees_index_removes_approved_vehicle_dialogs_and_description_mapping_controls(): void
    {
        $this->fee(['region' => 'CEBU']);

        $this->actingAs($this->admin())
            ->get(route('fees.index', ['brand' => 'HONDA', 'region' => 'CEBU']))
            ->assertOk()
            ->assertDontSee('Accepted YANA product descriptions')
            ->assertDontSee('Approved model name and matching variants')
            ->assertDontSee('Edit descriptions')
            ->assertDontSee('Add approved model')
            ->assertDontSee('Add approved vehicle model')
            ->assertDontSee('data-approved-model-dialog', false)
            ->assertDontSee('data-yana-mapping-dialog', false)
            ->assertDontSee('fee-yana-models.js', false)
            ->assertDontSee('fee-yana-models.css', false)
            ->assertSee('name="lto_fee" id="editHiddenLtoFee"', false);
    }

    public function test_manual_approved_model_store_and_model_mapping_endpoints_are_forbidden_for_all_roles(): void
    {
        $fee = $this->fee();
        $staff = User::factory()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active', 'region' => 'NCR']);

        foreach ([$this->admin(), $staff] as $user) {
            $this->actingAs($user)
                ->post(route('fees.store'), $this->newModel())
                ->assertForbidden();

            $this->actingAs($user)
                ->put(route('fees.update', $fee), [
                    'channel' => 'model_mapping',
                    'yana_descriptions' => 'HONDA LIMITED EDITION',
                ])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('model_fee_references', 1);
        $this->assertDatabaseEmpty('fee_model_aliases');
    }

    public function test_fee_lookup_rejects_unknown_and_wrong_brand_models_and_resolves_imported_models(): void
    {
        $fee = $this->fee();
        FeeModelAlias::create([
            'brand' => 'HONDA',
            'model' => $fee->model,
            'description' => 'HONDA LIMITED EDITION',
        ]);

        $this->actingAs($this->admin());
        $this->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'UNAPPROVED VEHICLE', 'region' => 'NCR']))
            ->assertOk()->assertJsonPath('success', false);
        $this->getJson(route('fees.lookup', ['brand' => 'MITSUBISHI', 'model' => 'HONDA LIMITED EDITION', 'region' => 'NCR']))
            ->assertOk()->assertJsonPath('success', false);
        $this->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => $fee->model, 'region' => 'NCR']))
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('lto_fee', 4321.25);
        $this->getJson(route('fees.lookup', ['brand' => 'HONDA', 'model' => 'HONDA LIMITED EDITION', 'region' => 'NCR']))
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('lto_fee', 4321.25);
    }

    private function fee(array $values = []): ModelFeeReference
    {
        return ModelFeeReference::create([...$this->newModel(), 'model' => 'APPROVED UNIT',
            'is_custom_imported' => true, 'use_model_fees' => true, 'has_row_pnp_misc_override' => true,
            'use_sop_model_fees' => true, 'use_third_party_model_fees' => true, ...$values]);
    }

    private function newModel(): array
    {
        return ['brand' => 'HONDA', 'model' => 'SPECIAL UNIT', 'region' => 'NCR', 'lto_fee' => '4321.25',
            'pnp_fee' => '200.00', 'misc_fee' => '150.00', 'pnp_sop' => '0.00', 'lto_sop' => '0.00',
            'lto_convenience_fee' => '60.00', 'third_party_lto_fee' => '4321.25', 'third_party_pnp_fee' => '0.00',
            'third_party_convenience_fee' => '60.00', 'service_fee' => '0.00'];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
    }
}
