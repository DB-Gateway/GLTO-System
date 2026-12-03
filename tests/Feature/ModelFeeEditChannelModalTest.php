<?php

namespace Tests\Feature;

use App\Models\FeePayee;
use App\Models\ModelFeeReference;
use App\Models\User;
use App\Services\RfpRates;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelFeeEditChannelModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_lto_admin_fee_index_exposes_editable_base_fees_with_separate_channels_and_no_approved_vehicle_controls(): void
    {
        RfpRates::ensureModelFeeReferences();

        $admin = User::factory()->create([
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        // Add multiple 3rd parties
        FeePayee::create([
            'area' => 'NCR',
            'channel' => FeePayee::CHANNEL_THIRD_PARTY,
            'payee_name' => 'FASTLANE INC',
            'sort_order' => 1,
            'updated_by' => $admin->id,
        ]);
        FeePayee::create([
            'area' => 'NCR',
            'channel' => FeePayee::CHANNEL_THIRD_PARTY,
            'payee_name' => 'ABC PH',
            'sort_order' => 2,
            'updated_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('fees.index', ['rate_channel' => 'lto']));
        $response->assertOk();

        $response->assertDontSee('aria-label="Processing channel"', false);
        $response->assertDontSee('id="feeChannelTpSelect"', false);
        $response->assertDontSee('data-add-approved-model', false);
        $response->assertDontSee('data-approved-model-dialog', false);
        $response->assertDontSee('Add approved vehicle model');
        $response->assertDontSee('Accepted YANA product descriptions');
        $response->assertDontSee('data-edit-yana-model', false);
        $response->assertDontSee('data-yana-mapping-dialog', false);
        $response->assertDontSee('fee-yana-models.js', false);
        $response->assertDontSee('fee-yana-models.css', false);
        $response->assertSee('onclick="openEditFeeModalFromRow(this)"', false);
        $response->assertSee('id="feeBuDatalist"', false);
        $response->assertDontSee('<th>Actions</th>', false);
        $response->assertSee('name="channel" value="lto" data-preset-channel', false);

        // Check that modal has table view matching system table design
        $response->assertSee('class="modal-card fee-edit-modal-card"', false);
        $response->assertSee('table class="gls-table lto-style-table fee-edit-table" id="editFeeTableLto"', false);
        $response->assertSee('table class="gls-table lto-style-table fee-edit-table" id="editFeeTableThirdParty"', false);
        $response->assertSee('th-fee-editable', false);

        // LTO table columns: CONVENIENCE, MISC, PNP(SOP), LTO(SOP), Total
        $response->assertSee('name="lto_convenience_fee"', false);
        $response->assertSee('name="misc_fee"', false);
        $response->assertSee('name="pnp_sop"', false);
        $response->assertSee('name="lto_sop"', false);
        $response->assertSee('id="editLtoTotalDisplay"', false);

        // 3rd-Party table columns: CONVENIENCE, SERVICE FEE, Total
        $response->assertSee('name="third_party_convenience_fee"', false);
        $response->assertSee('name="service_fee"', false);
        $response->assertSee('id="editTpTotalDisplay"', false);

        // Base LTO and PNP amounts are editable only for the currently selected channel.
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//table[@data-table-key="model-fee-references"]//tbody//button')->length);
        $this->assertGreaterThan(0, $xpath->query('//table[@data-table-key="model-fee-references"]//tbody//tr[@data-preset-row and @onclick="openEditFeeModalFromRow(this)"]')->length);
        foreach (['editHiddenLtoFee', 'editHiddenPnpFee'] as $id) {
            $this->assertSame(1, $xpath->query('//input[@id="'.$id.'" and @type="number" and @required and not(@disabled)]')->length);
        }
        foreach (['editHiddenTpLtoFee'] as $id) {
            $this->assertSame(1, $xpath->query('//input[@id="'.$id.'" and @type="number" and @required and @disabled]')->length);
        }
        $this->assertSame(0, $xpath->query('//input[@id="editHiddenTpPnpFee"]')->length);
        $response->assertSee('id="editTpPayee"', false);
    }

    public function test_lto_admin_can_update_supplemental_lto_fees_without_changing_omitted_base_amounts(): void
    {
        RfpRates::ensureModelFeeReferences();

        $admin = User::factory()->create([
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $fee = ModelFeeReference::firstOrFail();
        $originalLto = (float) $fee->lto_fee;

        // Older submissions that omit the base amounts still preserve those values.
        $response = $this->actingAs($admin)->put(route('fees.update', $fee->id), [
            'channel' => 'lto',
            'lto_convenience_fee' => 75.00,
            'misc_fee' => 120.00,
            'pnp_sop' => 150.00,
            'lto_sop' => 80.00,
        ]);

        $response->assertRedirect();
        $fee->refresh();

        $this->assertEquals($originalLto, (float) $fee->lto_fee);
        $this->assertEquals(75.00, (float) $fee->lto_convenience_fee);
        $this->assertEquals(120.00, (float) $fee->misc_fee);
        $this->assertEquals(150.00, (float) $fee->pnp_sop);
        $this->assertEquals(80.00, (float) $fee->lto_sop);
        $this->assertTrue((bool) $fee->use_model_fees);
        $this->assertTrue((bool) $fee->use_sop_model_fees);
    }

    public function test_lto_admin_can_update_third_party_fee_breakdown_with_only_editable_fields(): void
    {
        RfpRates::ensureModelFeeReferences();

        $admin = User::factory()->create([
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $fee = ModelFeeReference::firstOrFail();
        $originalLto = (float) $fee->lto_fee;

        // Submitting only the modal's editable fields for 3rd-Party with chosen payee
        $response = $this->actingAs($admin)->put(route('fees.update', $fee->id), [
            'channel' => 'third_party',
            'third_party_payee' => 'NEW PROVIDER PH',
            'service_fee' => 1650.00,
            'third_party_convenience_fee' => 85.00,
        ]);

        $response->assertRedirect();
        $fee->refresh();

        $schedule = \App\Services\ThirdPartyFeeSchedule::forReference($fee, 'NEW PROVIDER PH');
        $this->assertEquals($originalLto, $schedule['lto_fee']);
        $this->assertEquals(1650.00, $schedule['service_fee']);
        $this->assertEquals(85.00, $schedule['convenience_fee']);
        $this->assertNull($fee->third_party_payee);

    }

    public function test_lto_admin_can_update_third_party_fee_breakdown_with_selected_payee(): void
    {
        RfpRates::ensureModelFeeReferences();

        $admin = User::factory()->create([
            'role' => User::ROLE_LTO_ADMIN,
            'status' => 'active',
            'region' => 'NCR',
        ]);

        $fee = ModelFeeReference::firstOrFail();

        $response = $this->actingAs($admin)->put(route('fees.update', $fee->id), [
            'channel' => 'third_party',
            'third_party_payee' => 'PARTNER LOGISTICS',
            'third_party_lto_fee' => 7500.00,
            'third_party_pnp_fee' => 250.00,
            'service_fee' => 1500.00,
            'third_party_convenience_fee' => 75.00,
        ]);

        $response->assertRedirect();
        $fee->refresh();

        $schedule = \App\Services\ThirdPartyFeeSchedule::forReference($fee, 'PARTNER LOGISTICS');
        $this->assertEquals(7500.00, $schedule['lto_fee']);
        $this->assertEquals(1500.00, $schedule['service_fee']);
        $this->assertEquals(75.00, $schedule['convenience_fee']);
        $this->assertNull($fee->third_party_payee);

        // Check that PARTNER LOGISTICS is registered in FeePayee
        $this->assertDatabaseHas('fee_payees', [
            'channel' => FeePayee::CHANNEL_THIRD_PARTY,
            'payee_name' => 'PARTNER LOGISTICS',
        ]);
    }

    public function test_editable_lto_base_amounts_do_not_change_an_explicit_third_party_schedule(): void
    {
        RfpRates::ensureModelFeeReferences();
        $admin = User::factory()->create(['role' => User::ROLE_LTO_ADMIN, 'status' => 'active', 'region' => 'NCR']);
        $fee = ModelFeeReference::firstOrFail();
        $fee->update(['third_party_lto_fee' => 8000, 'third_party_pnp_fee' => 250, 'use_third_party_model_fees' => true]);

        $this->actingAs($admin)->put(route('fees.update', $fee), [
            'channel' => 'lto', 'lto_fee' => '4567.25', 'pnp_fee' => '225.50',
            'misc_fee' => '150.00', 'pnp_sop' => '0.00', 'lto_sop' => '0.00', 'lto_convenience_fee' => '60.00',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fee->refresh();
        $this->assertSame('4567.25', $fee->lto_fee);
        $this->assertSame('225.50', $fee->pnp_fee);
        $this->assertSame('8000.00', $fee->third_party_lto_fee);
        $this->assertSame('250.00', $fee->third_party_pnp_fee);
    }
}
