<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CncAccountManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_a_regional_cnc_account_with_a_temporary_password(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);

        $this->actingAs($admin)->post(route('users.store'), [
            'name' => 'Credit and Collection', 'username' => 'new.cnc',
            'role' => User::ROLE_CNC,
            'accessible_areas_submitted' => '1',
            'accessible_areas' => ['NCR', 'SOUTH LUZON'],
            'brand' => 'KIA', 'branch' => 'KIA OTIS',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $cnc = User::where('username', 'new.cnc')->sole();
        $this->assertSame(User::ROLE_CNC, $cnc->role);
        $this->assertSame(['NCR', 'SOUTH LUZON'], $cnc->accessibleAreas());
        $this->assertSame(['NCR', 'SOUTH LUZON'], $cnc->cncAreas());
        $this->assertNull($cnc->email);
        $this->assertNull($cnc->brand);
        $this->assertNull($cnc->branch);
        $this->assertFalse($cnc->must_change_password);
        $this->assertTrue(Hash::check('GatewayCNC2026', $cnc->password));

        $this->get(route('users.index', ['role' => User::ROLE_CNC, 'region' => 'NCR']))->assertOk()
            ->assertSee('CNC (Credit and Collection)')
            ->assertSee($cnc->username)
            ->assertSee('NCR')
            ->assertSee('SOUTH LUZON')
            ->assertSee('title="Credit and Collection">CNC</span>', false);

        $this->get(route('users.index', ['role' => User::ROLE_CNC, 'region' => 'CEBU']))->assertOk()
            ->assertDontSee($cnc->username);
    }

    public function test_admin_can_convert_a_branch_account_to_cnc_without_retaining_its_assignment(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);
        $dealer = User::factory()->create([
            'role' => User::ROLE_DEALERS, 'region' => 'NCR', 'brand' => 'KIA', 'branch' => 'KIA OTIS',
        ]);
        $password = $dealer->password;

        $this->actingAs($admin)->put(route('users.update', $dealer), [
            'name' => $dealer->name, 'username' => 'converted.cnc', 'role' => User::ROLE_CNC,
            'accessible_areas_submitted' => '1', 'accessible_areas' => ['CEBU', 'DAVAO'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $dealer->refresh();
        $this->assertSame(User::ROLE_CNC, $dealer->role);
        $this->assertSame(['DAVAO', 'CEBU'], $dealer->accessibleAreas());
        $this->assertNull($dealer->brand);
        $this->assertNull($dealer->branch);
        $this->assertSame($password, $dealer->password);
    }

    public function test_admin_must_select_valid_per_region_areas_when_creating_cnc_accounts(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_IT_ADMIN]));

        foreach ([[], ['INVALID_REGION'], ['LUZON']] as $badAreas) {
            $this->post(route('users.store'), [
                'name' => 'Credit and Collection', 'username' => 'bad.cnc', 'role' => User::ROLE_CNC,
                'accessible_areas_submitted' => '1', 'accessible_areas' => $badAreas,
                'password' => 'temporary-cnc-password',
            ])->assertSessionHasErrors();
        }

        $this->assertDatabaseMissing('users', ['username' => 'bad.cnc']);
    }

    public function test_cnc_navigation_offers_review_pages_without_administrative_or_creation_controls(): void
    {
        $cnc = User::factory()->create([
            'role' => User::ROLE_CNC,
            'accessible_areas' => ['PALAWAN', 'CEBU'],
        ]);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertSee(route('lto.index'))
            ->assertSee(route('customer-transmittals.index'))
            ->assertDontSee('id="addVehiclesButton"', false)
            ->assertDontSee('href="'.route('fees.index').'"', false)
            ->assertDontSee('href="'.route('users.index').'"', false)
            ->assertDontSee('href="'.route('admin.lto-data-reset.index').'"', false);

        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('fees.index'))->assertForbidden();
        $this->get(route('profile.edit'))->assertOk()->assertSee('Assigned Region')->assertSee('PALAWAN, CEBU');
        $this->post(route('users.store'), [
            'name' => 'Unauthorized', 'username' => 'unauthorized.admin',
            'role' => User::ROLE_IT_ADMIN, 'password' => 'temporary-password',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'unauthorized.admin']);
    }
}
