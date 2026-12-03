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
            'email' => 'new.cnc@example.test', 'role' => User::ROLE_CNC,
            'region' => User::CNC_LUZON, 'brand' => 'KIA', 'branch' => 'KIA OTIS',
            'password' => 'temporary-cnc-password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $cnc = User::where('username', 'new.cnc')->sole();
        $this->assertSame(User::ROLE_CNC, $cnc->role);
        $this->assertSame(User::CNC_LUZON, $cnc->region);
        $this->assertNull($cnc->brand);
        $this->assertNull($cnc->branch);
        $this->assertTrue($cnc->must_change_password);
        $this->assertTrue(Hash::check('temporary-cnc-password', $cnc->password));

        $this->get(route('users.index', ['role' => User::ROLE_CNC, 'region' => User::CNC_LUZON]))->assertOk()
            ->assertSee('CNC (Credit and Collection)')
            ->assertSee($cnc->username)
            ->assertSee('Luzon')
            ->assertSee('title="Credit and Collection">CNC</span>', false);

        $this->get(route('users.index', ['role' => User::ROLE_CNC, 'region' => User::CNC_VISMIN]))->assertOk()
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
            'name' => $dealer->name, 'email' => $dealer->email, 'role' => User::ROLE_CNC, 'region' => User::CNC_VISMIN,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $dealer->refresh();
        $this->assertSame(User::ROLE_CNC, $dealer->role);
        $this->assertSame(User::CNC_VISMIN, $dealer->region);
        $this->assertNull($dealer->brand);
        $this->assertNull($dealer->branch);
        $this->assertSame($password, $dealer->password);
    }

    public function test_admin_must_select_one_valid_cnc_region_when_creating_or_editing_accounts(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_IT_ADMIN]));
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'region' => User::CNC_LUZON]);

        foreach ([null, 'NCR', [User::CNC_LUZON, User::CNC_VISMIN]] as $region) {
            $this->post(route('users.store'), [
                'name' => 'Credit and Collection', 'email' => 'new.cnc@example.test', 'role' => User::ROLE_CNC,
                'region' => $region, 'password' => 'temporary-cnc-password',
            ])->assertSessionHasErrors('region');

            $this->put(route('users.update', $cnc), [
                'name' => $cnc->name, 'email' => $cnc->email, 'role' => User::ROLE_CNC, 'region' => $region,
            ])->assertSessionHasErrors('region');
        }

        $this->assertDatabaseMissing('users', ['email' => 'new.cnc@example.test']);
        $this->assertSame(User::CNC_LUZON, $cnc->refresh()->region);
    }

    public function test_cnc_navigation_offers_review_pages_without_administrative_or_creation_controls(): void
    {
        $cnc = User::factory()->create(['role' => User::ROLE_CNC, 'region' => User::CNC_VISMIN]);

        $this->actingAs($cnc)->get(route('dashboard'))->assertOk()
            ->assertSee(route('lto.index'))
            ->assertSee(route('customer-transmittals.index'))
            ->assertDontSee('id="addVehiclesButton"', false)
            ->assertDontSee('href="'.route('fees.index').'"', false)
            ->assertDontSee('href="'.route('users.index').'"', false)
            ->assertDontSee('href="'.route('admin.lto-data-reset.index').'"', false);

        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('fees.index'))->assertForbidden();
        $this->get(route('profile.edit'))->assertOk()->assertSee('Assigned Region')->assertSee('VisMin');
        $this->post(route('users.store'), [
            'name' => 'Unauthorized', 'email' => 'unauthorized@example.test',
            'role' => User::ROLE_IT_ADMIN, 'password' => 'temporary-password',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'unauthorized@example.test']);
    }
}
