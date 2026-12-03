<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_lto_supervisor_cannot_access_user_management_or_see_its_navigation(): void
    {
        $supervisor = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();

        $response = $this->actingAs($supervisor)->get(route('users.index'));

        $response->assertForbidden();
        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee(route('users.index'))->assertDontSee('Staff Management');
    }

    public function test_lto_supervisor_cannot_create_lto_staff_even_by_direct_request(): void
    {
        $supervisor = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();

        $response = $this->actingAs($supervisor)->post(route('users.store'), [
            'name' => 'New Palawan Staff',
            'username' => 'staff.palawan2',
            'email' => 'new.palawan@glps.gateway.com',
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'PALAWAN',
            'branch' => 'LTO Palawan Field Office',
            'password' => 'secret123',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('users', [
            'username' => 'staff.palawan2',
            'role' => User::ROLE_LTO_STAFF,
            'region' => 'PALAWAN',
        ]);
    }

    public function test_lto_supervisor_cannot_create_admin_account(): void
    {
        $supervisor = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();

        $response = $this->actingAs($supervisor)->post(route('users.store'), [
            'name' => 'Attempted Admin',
            'username' => 'fake.admin',
            'email' => 'fake.admin@glps.gateway.com',
            'role' => User::ROLE_IT_ADMIN,
            'region' => 'NCR',
            'password' => 'secret123',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'fake.admin']);
    }

    public function test_it_admin_can_create_staff_with_a_temporary_password(): void
    {
        $admin = User::where('role', User::ROLE_IT_ADMIN)->first();

        $this->actingAs($admin)->get(route('users.index'))->assertOk()
            ->assertSee('New User Account')->assertSee('Reset Password');
        $this->post(route('users.store'), [
            'name' => 'New Palawan Staff', 'username' => 'new.palawan',
            'email' => 'new.palawan@example.test', 'role' => User::ROLE_LTO_STAFF,
            'region' => 'PALAWAN', 'password' => 'temporary-password',
            'must_change_password' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $staff = User::where('username', 'new.palawan')->sole();
        $this->assertTrue($staff->must_change_password);
        $this->assertTrue(Hash::check('temporary-password', $staff->password));
    }

    public function test_lto_supervisor_cannot_edit_or_delete_staff(): void
    {
        $supervisor = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();
        $staff = User::where('role', User::ROLE_LTO_STAFF)->first();
        $original = $staff->getAttributes();

        $this->actingAs($supervisor)->put(route('users.update', $staff), [
            'name' => 'Changed', 'email' => $staff->email, 'role' => User::ROLE_LTO_STAFF,
            'region' => $staff->region, 'password' => 'changed-password',
        ])->assertForbidden();
        $this->delete(route('users.destroy', $staff))->assertForbidden();
        $this->assertSame($original, $staff->fresh()->getAttributes());
    }

    public function test_lto_supervisor_cannot_edit_it_admin(): void
    {
        $supervisor = User::where('role', User::ROLE_LTO_SUPERVISOR)->first();
        $admin = User::where('role', User::ROLE_IT_ADMIN)->first();

        $response = $this->actingAs($supervisor)->put(route('users.update', $admin), [
            'name' => 'Hacked Admin',
            'email' => 'hacked@glps.gateway.com',
            'role' => User::ROLE_IT_ADMIN,
        ]);

        $response->assertStatus(403);
    }

    public function test_dealer_cannot_access_user_management(): void
    {
        $dealer = User::factory()->create(['role' => User::ROLE_DEALERS, 'region' => 'NCR']);

        $response = $this->actingAs($dealer)->get(route('users.index'));

        $response->assertStatus(403);
    }

    public function test_all_10_specified_regions_have_seeded_staff(): void
    {
        $requiredRegions = [
            'NCR',
            'SOUTH LUZON',
            'NORTH LUZON',
            'PALAWAN',
            'NEGROS',
            'ISABELA',
            'CAGAYAN DE ORO',
            'DAVAO',
            'CEBU',
            'CAMARINES SUR',
        ];

        foreach ($requiredRegions as $region) {
            $this->assertDatabaseHas('users', [
                'role' => User::ROLE_LTO_STAFF,
                'region' => $region,
            ]);
        }
    }
}
