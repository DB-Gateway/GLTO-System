<?php

namespace Tests\Feature;

use App\Models\AreaFeeRate;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\ScopedFeeRate;
use App\Models\User;
use App\Services\RfpRates;
use App\Support\VehicleBranches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DealerFeeAccessTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('dealerAreas')]
    public function test_dealers_cannot_view_fee_pages_but_can_look_up_fees_for_their_assigned_area(string $assignedArea, string $area): void
    {
        $foreignArea = $area === 'NCR' ? 'CEBU' : 'NCR';
        $foreignBranch = $foreignArea === 'NCR' ? 'HONDA MAKATI' : 'HONDA CEBU CITY';
        $local = $this->fee($area, 'CITY');
        $this->fee($foreignArea, 'CITY');
        foreach ([$area => 13, $foreignArea => 99] as $target => $amount) {
            ScopedFeeRate::create(['area' => $target, 'brand' => 'HONDA', 'branch' => '', 'pnp_fee' => $amount, 'misc_fee' => $amount]);
        }
        $dealer = $this->dealer($assignedArea);
        $this->actingAs($dealer);
        $this->assertFalse($dealer->can('view-fee-amounts'));
        $this->assertFalse($dealer->can('edit-fee-amounts'));
        $this->assertFalse($dealer->canEditFees());

        foreach ([[], [
            'region' => $foreignArea, 'rate_area' => $foreignArea,
            'rate_scope' => 'brand', 'rate_brand' => 'HONDA', 'rate_branch' => $foreignBranch,
            'brand' => 'HONDA', 'search' => 'CITY',
        ]] as $filters) {
            $this->get(route('fees.index', $filters))->assertForbidden();
        }

        foreach ([[], ['region' => $foreignArea], ['region' => $assignedArea]] as $filters) {
            $this->getJson(route('fees.lookup', [...$filters, 'brand' => 'HONDA', 'model' => $local->model]))
                ->assertOk()->assertJson(['success' => true, 'pnp_fee' => 13, 'misc_fee' => 13]);
        }
    }

    public static function dealerAreas(): array
    {
        $areas = array_map(fn ($area) => [$area, $area], User::getDealerRegions());

        return [...$areas, ['SL', 'SOUTH LUZON'], ['CDO', 'CAGAYAN DE ORO'], ['CEB', 'CEBU']];
    }

    public function test_dealers_cannot_save_area_brand_branch_or_model_fees_through_direct_requests(): void
    {
        $local = $this->fee('NCR', 'DEALER FEE LOCAL');
        $foreign = $this->fee('CEBU', 'DEALER FEE FOREIGN');
        ScopedFeeRate::create(['area' => 'NCR', 'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'pnp_fee' => 12, 'misc_fee' => 34]);
        LtoRecord::create([
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR', 'model' => $local->model,
            'customer' => 'Dealer fee test', 'cs_no' => 'DEALER-FEE-LOCK', 'status' => 'Encoded', 'lto_fee' => 1000,
        ]);
        $before = $this->feeState();
        $this->actingAs($this->dealer('NCR'));

        foreach (['NCR', 'CEBU'] as $area) {
            foreach (['area', 'brand', 'area_brand'] as $scope) {
                $this->patch(route('fees.area.update', $area), [
                    'scope' => $scope, 'brand' => 'HONDA', 'pnp_fee' => 1, 'misc_fee' => 2,
                ])->assertForbidden();
            }
            $this->post(route('fees.area.update', $area), [
                '_method' => 'PATCH', 'scope' => 'area_brand', 'brand' => 'HONDA',
                'branch' => $area === 'NCR' ? 'HONDA MAKATI' : 'HONDA CEBU CITY', 'pnp_fee' => 1, 'misc_fee' => 2,
            ])->assertForbidden();
        }
        foreach ([$local, $foreign] as $fee) {
            foreach (['PATCH', 'PUT'] as $method) {
                $this->call($method, route('fees.update', $fee), ['lto_fee' => 1, 'convenience_fee' => 2])->assertForbidden();
            }
            $this->post(route('fees.update', $fee), ['_method' => 'PUT', 'lto_fee' => 1])->assertForbidden();
            $this->delete(route('fees.destroy', $fee))->assertForbidden();
        }
        $this->post(route('fees.store'), ['brand' => 'HONDA', 'model' => 'FORGED', 'region' => 'NCR', 'lto_fee' => 1])->assertForbidden();
        $this->assertSame($before, $this->feeState());
    }

    #[DataProvider('invalidAreas')]
    public function test_dealers_without_a_valid_assigned_area_cannot_view_or_look_up_any_fees(?string $area): void
    {
        $this->actingAs($this->dealer($area));
        $this->get(route('fees.index', ['region' => 'NCR']))->assertForbidden();
        $this->getJson(route('fees.lookup', ['region' => 'NCR']))->assertForbidden();
    }

    public static function invalidAreas(): array
    {
        return [[null], [''], ['ALL'], ['UNKNOWN']];
    }

    private function dealer(?string $area): User
    {
        return User::factory()->create([
            'role' => User::ROLE_DEALERS, 'status' => 'active', 'region' => $area,
            'branch' => array_search(RfpRates::canonicalArea($area ?? ''), VehicleBranches::AREAS, true) ?: null,
        ]);
    }

    private function fee(string $area, string $model): ModelFeeReference
    {
        return ModelFeeReference::create([
            'brand' => 'HONDA', 'region' => $area, 'model' => $model, 'lto_fee' => 1000, 'use_model_fees' => true,
        ]);
    }

    private function feeState(): array
    {
        return array_map(fn ($model) => $model::orderBy('id')->get()->toArray(), [
            AreaFeeRate::class, ScopedFeeRate::class, ModelFeeReference::class, LtoRecord::class,
        ]);
    }
}
