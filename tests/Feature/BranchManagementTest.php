<?php

namespace Tests\Feature;

use App\Models\DealershipBranch;
use App\Models\User;
use App\Support\VehicleBranches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BranchManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        VehicleBranches::clearCache();
    }

    public function test_non_admin_cannot_add_a_branch(): void
    {
        $staff = User::where('role', User::ROLE_LTO_STAFF)->first();
        $dealer = User::where('role', User::ROLE_DEALERS)->first();
        $dealer->update(['must_change_password' => false]);
        $supervisor = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();

        $payload = [
            'branch' => 'Test Branch Staff',
            'region' => 'NCR',
            'brand' => 'HONDA',
        ];

        $this->actingAs($staff)->post(route('branches.store'), $payload)->assertForbidden();
        $this->actingAs($dealer)->post(route('branches.store'), $payload)->assertForbidden();
        $this->actingAs($supervisor)->post(route('branches.store'), $payload)->assertForbidden();

        $this->assertDatabaseMissing('dealership_branches', ['branch' => 'Test Branch Staff']);
    }

    public function test_admin_can_add_a_new_branch_and_it_is_included_in_roster(): void
    {
        $admin = User::where('role', User::ROLE_IT_ADMIN)->first();

        $response = $this->actingAs($admin)->postJson(route('branches.store'), [
            'branch' => 'Honda Taguig BGC',
            'region' => 'NCR',
            'brand' => 'HONDA',
            'label' => 'Honda Taguig BGC',
        ]);

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'branch' => [
                    'branch' => 'Honda Taguig BGC',
                    'region' => 'NCR',
                    'brand' => 'HONDA',
                ],
            ]);

        $this->assertDatabaseHas('dealership_branches', [
            'branch' => 'Honda Taguig BGC',
            'region' => 'NCR',
            'brand' => 'HONDA',
        ]);
        $this->assertDatabaseHas('users', [
            'role' => User::ROLE_GM,
            'branch' => 'Honda Taguig BGC',
            'region' => 'NCR',
            'brand' => 'HONDA',
        ]);
        $this->assertDatabaseMissing('users', [
            'username' => 'CentralAdmin.hondataguigbgc',
        ]);
        $this->assertSame(1, User::where('role', User::ROLE_CENTRAL_ADMIN)->count());

        $found = VehicleBranches::find('Honda Taguig BGC');
        $this->assertNotNull($found);
        $this->assertSame('NCR', $found['region']);
        $this->assertSame('HONDA', $found['brand']);

        $dealerEntries = VehicleBranches::dealerEntries();
        $this->assertTrue(collect($dealerEntries)->contains('branch', 'Honda Taguig BGC'));
    }

    public function test_duplicate_branch_cannot_be_added(): void
    {
        $admin = User::where('role', User::ROLE_IT_ADMIN)->first();

        // Already exists in DEALER_ROSTER
        $response = $this->actingAs($admin)->postJson(route('branches.store'), [
            'branch' => 'Mitsubishi Sucat',
            'region' => 'NCR',
            'brand' => 'MITSUBISHI',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['branch']);
    }

    public function test_admin_can_create_dealer_account_with_newly_added_branch(): void
    {
        $admin = User::where('role', User::ROLE_IT_ADMIN)->first();

        // 1. Add branch
        $this->actingAs($admin)->postJson(route('branches.store'), [
            'branch' => 'Hyundai Taguig Global',
            'region' => 'NCR',
            'brand' => 'HYUNDAI',
        ])->assertOk();

        // 2. Create user with this branch
        $createResponse = $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Dealer Taguig User',
            'username' => 'dealer-admin.taguig',
            'email' => 'taguig@example.test',
            'role' => User::ROLE_DEALERS,
            'region' => 'NCR',
            'brand' => 'HYUNDAI',
            'branch' => 'Hyundai Taguig Global',
            'password' => 'secret12345',
        ]);

        $createResponse->assertRedirect()->assertSessionHasNoErrors();

        $dealer = User::where('username', 'dealer-admin.taguig')->first();
        $this->assertNotNull($dealer);
        $this->assertSame('Hyundai Taguig Global', $dealer->branch);
        $this->assertSame('NCR', $dealer->region);
        $this->assertSame('HYUNDAI', $dealer->brand);
    }
}
