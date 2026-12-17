<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LtoFilterAndMultiBranchRfpTest extends TestCase
{
    use RefreshDatabase;

    private function makeVehicle(array $overrides = []): LtoRecord
    {
        static $seq = 1;
        $n = $seq++;

        return LtoRecord::create([
            'cs_no' => 'CSMULTI'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'customer' => 'Customer '.$n,
            'brand' => 'MITSUBISHI',
            'model' => 'XPANDER',
            'color' => 'White',
            'branch' => 'Mitsubishi CamSur',
            'region' => 'CAMARINES SUR',
            'status' => 'Encoded',
            'yana_status' => 'For Request',
            'lto_fee' => 2600.00,
            'pnp_fee' => 500.00,
            'misc_fee' => 300.00,
            ...$overrides,
        ]);
    }

    public function test_lto_brand_filter_adjusts_branch_options_within_user_area_scope(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'CAMARINES SUR',
            'must_change_password' => false,
        ]);

        // No brand filter: all CamSur branches remain available without relying on Brand first.
        $this->actingAs($supervisor)
            ->get(route('lto.index'))
            ->assertOk()
            ->assertViewHas('brands', fn ($brands) => $brands->all() === ['GEELY', 'MITSUBISHI'])
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Geely Naga', 'Mitsubishi CamSur', 'Mitsubishi Legazpi'])
            ->assertDontSee('There are multiple branches shown on this page.');

        // Filtered by brand=MITSUBISHI: Branch options adjust to MITSUBISHI branches in CAMARINES SUR only.
        $this->actingAs($supervisor)
            ->get(route('lto.index', ['brand' => 'MITSUBISHI']))
            ->assertOk()
            ->assertViewHas('selectedBrand', 'MITSUBISHI')
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Mitsubishi CamSur', 'Mitsubishi Legazpi'])
            ->assertViewHas('branchFilterCatalog', fn ($catalog) => count($catalog) === 3);

        // Filtered by branch without brand: Brand auto-adjusts to MITSUBISHI and branches adjust accordingly.
        $this->actingAs($supervisor)
            ->get(route('lto.index', ['branch' => 'Mitsubishi Legazpi']))
            ->assertOk()
            ->assertViewHas('selectedBrand', 'MITSUBISHI')
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Mitsubishi CamSur', 'Mitsubishi Legazpi']);
    }

    public function test_lto_region_and_brand_filters_stay_synchronized_for_multi_area_admin(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN,
            'status' => 'active',
            'must_change_password' => false,
        ]);

        // Filtering by area=CAMARINES SUR narrows both brands and branches to CAMARINES SUR.
        $this->actingAs($admin)
            ->get(route('lto.index', ['area' => 'CAMARINES SUR']))
            ->assertOk()
            ->assertViewHas('brands', fn ($brands) => $brands->all() === ['GEELY', 'MITSUBISHI'])
            ->assertViewHas('branches', fn ($branches) => $branches->all() === ['Geely Naga', 'Mitsubishi CamSur', 'Mitsubishi Legazpi']);

        // Filtering by brand=MITSUBISHI narrows branches to MITSUBISHI branches across allowed areas.
        $this->actingAs($admin)
            ->get(route('lto.index', ['brand' => 'MITSUBISHI']))
            ->assertOk()
            ->assertViewHas('branches', fn ($branches) => $branches->contains('Mitsubishi CamSur')
                && $branches->contains('Mitsubishi Legazpi')
                && ! $branches->contains('Geely Naga')
                && ! $branches->contains('Honda Makati'));
    }

    public function test_registration_rfp_allows_multiple_branches_of_same_brand_and_area(): void
    {
        $staff = User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'region' => 'CAMARINES SUR',
            'must_change_password' => false,
        ]);

        ModelFeeReference::create([
            'brand' => 'MITSUBISHI',
            'model' => 'XPANDER',
            'lto_fee' => 2600.00,
            'convenience_fee' => 60.00,
        ]);

        $camsur = $this->makeVehicle(['branch' => 'Mitsubishi CamSur', 'region' => 'CAMARINES SUR', 'created_by' => $staff->id]);
        $legazpi = $this->makeVehicle(['branch' => 'Mitsubishi Legazpi', 'region' => 'CAMARINES SUR', 'created_by' => $staff->id]);

        // Inline composer accepts both branches in the same brand and area.
        $this->actingAs($staff)
            ->get(route('lto.index', [
                'compose_type' => 'registration',
                'record_ids' => [$camsur->id, $legazpi->id],
            ]))
            ->assertOk()
            ->assertSessionHasNoErrors()
            ->assertViewHas('requestComposer', fn ($composer) => $composer !== null
                && $composer['records']->modelKeys() === [$camsur->id, $legazpi->id]
                && $composer['brand'] === 'MITSUBISHI'
                && $composer['region'] === 'CAMARINES SUR'
                && $composer['branch'] === 'Mitsubishi CamSur, Mitsubishi Legazpi');

        // Full RFP creation also accepts both branches and stores them on one PaymentRequest.
        $payees = RfpRates::composerPayeesForArea('CAMARINES SUR', 'MITSUBISHI');
        $payee = collect($payees)->first(fn ($p) => strcasecmp($p, 'Others') !== 0) ?: RfpRates::payees('CAMARINES SUR')[0];

        $this->actingAs($staff)
            ->post(route('rfp.store'), [
                'request_type' => LtoRequestWorkflow::REGISTRATION,
                'from_region' => 'CAMARINES SUR',
                'from_department' => 'LTO CAMARINES SUR Department',
                'to_department' => 'Finance Department',
                'brand' => 'MITSUBISHI',
                'payment_mode' => 'Check',
                'check_pay_to' => $payee,
                'convenience_fee' => '60.00',
                'record_ids' => [$camsur->id, $legazpi->id],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $rfp = PaymentRequest::sole();
        $this->assertSame('MITSUBISHI', $rfp->brand);
        $this->assertSame('CAMARINES SUR', $rfp->from_region);
        $this->assertSame('Mitsubishi CamSur, Mitsubishi Legazpi', $rfp->rate_snapshot['branch'] ?? null);
        $this->assertEqualsCanonicalizing([$camsur->id, $legazpi->id], $rfp->items()->pluck('lto_record_id')->all());
    }

    public function test_rfp_still_enforces_area_and_brand_restrictions(): void
    {
        $supervisor = User::factory()->create([
            'role' => User::ROLE_LTO_SUPERVISOR,
            'status' => 'active',
            'region' => 'CAMARINES SUR',
            'must_change_password' => false,
        ]);

        $mitsuCamsur = $this->makeVehicle(['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi CamSur', 'region' => 'CAMARINES SUR']);
        $mitsuLegazpi = $this->makeVehicle(['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Legazpi', 'region' => 'CAMARINES SUR']);
        $mitsuNcr = $this->makeVehicle(['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Greenhills', 'region' => 'NCR']);
        $geelyCamsur = $this->makeVehicle(['brand' => 'GEELY', 'branch' => 'Geely Naga', 'region' => 'CAMARINES SUR']);

        $workflow = app(LtoRequestWorkflow::class);

        // Same brand & area across multiple branches passes group check.
        $workflow->ensureSameRequestGroup(collect([$mitsuCamsur, $mitsuLegazpi]));
        $this->assertSame($workflow->requestGroupKey($mitsuCamsur), $workflow->requestGroupKey($mitsuLegazpi));

        // Same brand across DIFFERENT areas is rejected by Area Restrictions.
        $this->assertNotSame($workflow->requestGroupKey($mitsuCamsur), $workflow->requestGroupKey($mitsuNcr));
        try {
            $workflow->ensureSameRequestGroup(collect([$mitsuCamsur, $mitsuNcr]));
            $this->fail('Expected ValidationException for mixed areas.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('record_ids', $e->errors());
        }

        // Different brands in the same area must still be rejected.
        $this->actingAs($supervisor)
            ->get(route('lto.index', [
                'compose_type' => 'registration',
                'record_ids' => [$mitsuCamsur->id, $geelyCamsur->id],
            ]))
            ->assertSessionHasErrors('record_ids');

        // Area-locked supervisor cannot access or include a vehicle from another area.
        $this->actingAs($supervisor)
            ->get(route('lto.index', [
                'compose_type' => 'registration',
                'record_ids' => [$mitsuCamsur->id, $mitsuNcr->id],
            ]))
            ->assertNotFound();
    }
}
