<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\ScopedFeeRate;
use App\Models\User;
use Database\Seeders\RegionalLtoAccountsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegionalFeePresetUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrade_updates_current_fees_and_name_while_preserving_credentials_and_saved_requests(): void
    {
        $admin = User::factory()->create([
            'name' => 'Gateway LTO Admin', 'role' => User::ROLE_LTO_ADMIN,
            'username' => 'ltoadmin', 'email' => 'ltoadmin@glps.gateway.com',
        ]);
        $credentials = $admin->fresh()->only(['username', 'email', 'password', 'role', 'status']);
        $otherAdmin = User::factory()->create(['name' => 'Another Admin', 'role' => User::ROLE_LTO_ADMIN]);
        AreaFeeRate::where('area', 'NCR')->update(['pnp_fee' => 500, 'misc_fee' => 450, 'convenience_fee' => 75, 'service_fee' => 1500]);
        AreaFeeRate::where('area', 'NORTH LUZON')->update(['pnp_fee' => 200, 'misc_fee' => 200]);
        ScopedFeeRate::create(['area' => 'NCR', 'brand' => 'HONDA', 'branch' => '', 'pnp_fee' => 1, 'misc_fee' => 2]);
        $fees = ['lto_fee' => 1000.25, 'pnp_fee' => 200, 'misc_fee' => 200, 'convenience_fee' => 60, 'service_fee' => 123.45];
        $model = ModelFeeReference::create(['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NL', ...$fees]);
        $vehicle = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NL',
            'cs_no' => 'PRESET-UPGRADE-001', 'customer' => 'EXISTING CUSTOMER', ...$fees,
        ]);
        $saved = PaymentRequest::create([
            'rfp_number' => 'PRESET-UPGRADE-RFP', 'from_region' => 'NORTH LUZON',
            'total_amount' => 1583.70, 'rate_snapshot' => $fees,
        ]);
        $item = $saved->items()->create(['lto_record_id' => $vehicle->id, 'amount' => 1583.70, 'unit_snapshot' => $fees]);
        $savedBefore = $saved->fresh()->getAttributes();
        $itemBefore = $item->fresh()->getAttributes();

        $migration = require database_path('migrations/2026_10_31_000001_update_lto_admin_and_regional_fee_presets.php');
        $migration->up();

        $this->assertSame('Ms. Cora', $admin->fresh()->name);
        $this->assertSame($credentials, $admin->fresh()->only(array_keys($credentials)));
        $this->assertSame('Another Admin', $otherAdmin->fresh()->name);
        $this->assertDatabaseHas('area_fee_rates', ['area' => 'NORTH LUZON', 'pnp_fee' => 900, 'misc_fee' => 0]);
        $this->assertDatabaseHas('area_fee_rates', ['area' => 'NCR', 'pnp_fee' => 800, 'misc_fee' => 450, 'convenience_fee' => 75, 'service_fee' => 1500, 'updated_by' => $admin->id]);
        $this->assertDatabaseEmpty('scoped_fee_rates');
        foreach ([$model->fresh(), $vehicle->fresh()] as $row) {
            $this->assertSame('900.00', $row->pnp_fee);
            $this->assertSame('0.00', $row->misc_fee);
            $this->assertSame('1000.25', $row->lto_fee);
            $this->assertSame('60.00', $row->convenience_fee);
            $this->assertSame('123.45', $row->service_fee);
            $this->assertSame('2083.70', $row->total_fee);
        }
        $this->assertSame($savedBefore, $saved->fresh()->getAttributes());
        $this->assertSame($itemBefore, $item->fresh()->getAttributes());
    }

    public function test_seeded_cora_account_sees_fee_filters_and_all_areas_without_the_preset_card(): void
    {
        $this->seed(RegionalLtoAccountsSeeder::class);
        $admin = User::where('username', 'ltoadmin')->sole();
        $this->assertSame('Ms. Cora', $admin->name);
        $html = $this->actingAs($admin)->get(route('fees.index'))->assertOk()
            ->assertSee('Search model')->assertSee('Payee')->getContent();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//div[contains(@class,"area-fee-card") and contains(@class,"area-fee-card-horizontal")]')->length);
        $expectedAreas = [
            'NCR', 'SOUTH LUZON', 'NORTH LUZON', 'PALAWAN', 'NEGROS',
            'ISABELA', 'CAGAYAN DE ORO', 'DAVAO', 'CEBU', 'CAMARINES SUR',
        ];
        $actualAreas = [];
        foreach ($xpath->query('//select[@id="feeRegion"]/option[string(@value)!=""]/@value') as $option) {
            $actualAreas[] = $option->nodeValue;
        }
        $this->assertSame($expectedAreas, $actualAreas);
    }
}
