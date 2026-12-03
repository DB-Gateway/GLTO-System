<?php

namespace Tests\Feature;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\User;
use App\Services\VehicleRecordDefaults;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleBranchFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 10, 21, 12, 0, 0, 'Asia/Manila'));
        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_LTO_STAFF,
            'status' => 'active',
            'brand' => 'HONDA',
            'branch' => 'HONDA MAKATI',
            'region' => 'NCR',
        ]));
    }

    public function test_create_and_edit_forms_offer_linked_brand_branch_and_area_dropdowns(): void
    {
        $record = LtoRecord::create($this->payload());

        foreach ([route('lto.create'), route('lto.edit', $record)] as $url) {
            $response = $this->get($url)->assertOk();
            $response->assertSee('data-branch-catalog=', false)
                ->assertSee('data-brand-select', false)
                ->assertSee('data-branch-select', false)
                ->assertSee('data-region-select', false);
            $this->assertMatchesRegularExpression('/<select\b(?=[^>]*\bname="brand")(?=[^>]*\brequired)[^>]*>/s', $response->getContent());
            $this->assertMatchesRegularExpression('/<select\b(?=[^>]*\bname="branch")(?=[^>]*\brequired)[^>]*>/s', $response->getContent());
            $this->assertMatchesRegularExpression('/<select\b(?=[^>]*\bname="region")(?=[^>]*\brequired)[^>]*>/s', $response->getContent());
            $this->assertDoesNotMatchRegularExpression('/<input\b[^>]*\bname="branch"[^>]*>/s', $response->getContent());
            $this->assertDoesNotMatchRegularExpression('/<option\b[^>]*\bvalue="SOUTH LUZON"[^>]*>/s', $response->getContent());
            $this->assertDoesNotMatchRegularExpression('/<option\b[^>]*\bvalue="NORTH LUZON"[^>]*>/s', $response->getContent());
            $this->assertMatchesRegularExpression('/<option\b(?=[^>]*\bvalue="HONDA MAKATI")(?=[^>]*\bselected)[^>]*>/s', $response->getContent());
            $this->assertDoesNotMatchRegularExpression('/<option\b[^>]*\bvalue="HONDA CAINTA"[^>]*>/s', $response->getContent());
        }
    }

    public function test_create_normalizes_branch_and_region_without_conflating_them(): void
    {
        $this->post(route('lto.store'), [
            ...$this->payload(),
            'brand' => 'honda',
            'branch' => '  honda   makati  ',
            'region' => '  ncr  ',
        ])->assertSessionHasNoErrors()->assertRedirect(route('lto.index'));

        $record = LtoRecord::sole();
        $this->assertSame('HONDA', $record->brand);
        $this->assertSame('HONDA MAKATI', $record->branch);
        $this->assertSame('NCR', $record->region);
        $this->assertSame('Hon NCR 10 001 26', $record->request_series_code);
        $this->get(route('lto.show', $record))->assertOk();
    }

    public function test_explicit_region_drives_new_record_fees_and_series_for_an_unrestricted_user(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_IT_ADMIN, 'status' => 'active', 'brand' => 'HONDA', 'region' => 'NCR',
        ]);
        foreach (['NCR' => 1111, 'SOUTH LUZON' => 2222] as $region => $fee) {
            ModelFeeReference::create([
                'brand' => 'HONDA', 'model' => 'CITY 1.5 RS CVT', 'region' => $region,
                'lto_fee' => $fee, 'pnp_fee' => 321, 'misc_fee' => 456,
                'convenience_fee' => 10, 'service_fee' => 20, 'use_model_fees' => true,
            ]);
        }

        $values = [...$this->payload(), 'branch' => 'HONDA CAINTA', 'region' => 'SOUTH LUZON'];
        $record = LtoRecord::create([...VehicleRecordDefaults::forNew($values, $user), ...$values]);
        $this->assertSame('SOUTH LUZON', $record->region);
        $this->assertSame('Hon SL 10 001 26', $record->request_series_code);
        $this->assertSame('2222.00', $record->lto_fee);
        $this->assertSame('321.00', $record->pnp_fee);
        $this->assertSame('456.00', $record->misc_fee);
        $this->assertSame('3029.00', $record->total_fee);
    }

    public function test_branch_brand_must_match_the_selected_vehicle_brand(): void
    {
        $this->post(route('lto.store'), [...$this->payload(), 'branch' => 'HYUNDAI MAKATI'])
            ->assertSessionHasErrors('branch');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_a_region_name_cannot_be_used_as_the_branch(): void
    {
        $this->post(route('lto.store'), [...$this->payload(), 'branch' => 'NCR'])
            ->assertSessionHasErrors('branch');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_regional_staff_cannot_create_a_record_in_another_region(): void
    {
        $this->post(route('lto.store'), [
            ...$this->payload(), 'branch' => 'HONDA CAINTA', 'region' => 'SOUTH LUZON',
        ])->assertSessionHasErrors('region');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_regional_staff_cannot_move_an_existing_record_to_another_region(): void
    {
        $record = LtoRecord::create($this->payload());

        $this->put(route('lto.update', $record), [
            ...$this->payload(), 'branch' => 'HONDA CAINTA', 'region' => 'SOUTH LUZON',
        ])->assertSessionHasErrors('region');

        $this->assertSame('NCR', $record->fresh()->region);
        $this->assertSame('HONDA MAKATI', $record->fresh()->branch);
    }

    public function test_assigned_branch_cannot_be_created_with_an_incorrect_area(): void
    {
        $this->post(route('lto.store'), [
            ...$this->payload(), 'branch' => ' honda  makati ', 'region' => 'SOUTH LUZON',
        ])->assertSessionHasErrors('region');

        $this->assertDatabaseEmpty('lto_records');
    }

    public function test_staff_cannot_edit_an_owned_legacy_record_outside_their_assigned_area(): void
    {
        $record = LtoRecord::create([
            ...$this->payload(), 'region' => 'SOUTH LUZON',
        ]);

        $this->get(route('lto.edit', $record))->assertNotFound();

        $this->put(route('lto.update', $record), [
            ...$this->payload(), 'region' => 'SOUTH LUZON', 'customer' => 'Updated Branch Customer',
        ])->assertNotFound();

        $this->assertSame('SOUTH LUZON', $record->fresh()->region);
        $this->assertSame('Branch Form Customer', $record->fresh()->customer);
        $this->get(route('lto.show', $record))->assertNotFound();
    }

    private function payload(): array
    {
        return [
            'brand' => 'HONDA', 'branch' => 'HONDA MAKATI', 'region' => 'NCR',
            'model' => 'CITY 1.5 RS CVT', 'color' => 'White', 'customer' => 'Branch Form Customer',
            'cs_no' => 'BRANCH-FORM-001', 'yana_status' => 'For Request',
            'created_by' => auth()->id(),
        ];
    }
}
