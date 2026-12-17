<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('targetRoles')]
    public function test_it_admin_can_reset_any_role_to_role_default_without_forcing_password_change(string $role): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $target = User::factory()->create(['role' => $role, 'must_change_password' => true]);
        $originalToken = $target->remember_token;
        $default = User::defaultPasswordForRole($role);
        Password::createToken($target);

        // Even if someone posts custom password fields, IT Admin reset always applies the preset role default.
        $this->actingAs($admin)->put(route('users.password.reset', $target), [
            'reset_to_default' => '1',
            'password' => 'ignored-custom-password',
            'password_confirmation' => 'ignored-custom-password',
            'role' => 'Forged Role',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertTrue(Hash::check($default, $target->fresh()->password));
        $this->assertFalse(Hash::check('ignored-custom-password', $target->fresh()->password));
        $this->assertFalse(Hash::check('password', $target->fresh()->password));
        $this->assertFalse($target->fresh()->must_change_password);
        $this->assertSame($role, $target->fresh()->role);
        $this->assertNotSame($originalToken, $target->fresh()->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $target->email]);
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));

        $this->post(route('logout'));
        $this->post('/login', ['email' => $target->email, 'password' => 'password'])->assertSessionHasErrors('login');
        $this->post('/login', ['email' => $target->email, 'password' => $default])
            ->assertRedirect(route('dashboard'));
    }

    public static function targetRoles(): array
    {
        return array_map(fn ($role) => [$role], User::getRoles());
    }

    public function test_user_accounts_show_default_reset_only_without_custom_reset_for_retired_and_current_roles(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        foreach ([User::ROLE_DEALER_GM, User::ROLE_LTO_STAFF, User::ROLE_DEALERS, User::ROLE_CNC_STAFF] as $role) {
            $target = User::factory()->create(['role' => $role]);
            $expectedDefault = User::defaultPasswordForRole($role);
            $this->actingAs($admin)->get(route('users.index', ['search' => $target->email]))
                ->assertOk()
                ->assertSee('data-reset-user-id="'.$target->id.'"', false)
                ->assertSee('data-default-password="'.$expectedDefault.'"', false)
                ->assertSee('Reset to Default')
                ->assertDontSee('Reset to Custom')
                ->assertDontSee('Custom Temporary Password');
        }
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_other_roles_and_inactive_admins_cannot_reset_passwords(string $role, string $status): void
    {
        $operator = User::factory()->create(['role' => $role, 'status' => $status]);
        $target = User::factory()->create();
        $original = $target->fresh()->getAttributes();

        $this->actingAs($operator)->putJson(route('users.password.reset', $target), [
            'reset_to_default' => '1',
        ])->assertStatus($status === 'active' ? 403 : 401);

        $this->assertSame($original, $target->fresh()->getAttributes());
    }

    public static function unauthorizedRoles(): array
    {
        return [
            [User::ROLE_LTO_SUPERVISOR, 'active'],
            [User::ROLE_LTO_STAFF, 'active'],
            [User::ROLE_DEALERS, 'active'],
            [User::ROLE_CNC, 'active'],
            [User::ROLE_CNC_STAFF, 'active'],
            [User::ROLE_GM, 'active'],
            [User::ROLE_IT_ADMIN, 'inactive'],
        ];
    }

    public function test_editing_an_account_preserves_existing_password_and_ignores_custom_password_input(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $target = User::factory()->create([
            'role' => User::ROLE_GM, 'branch' => 'HONDA CARS CAINTA', 'region' => 'SOUTH LUZON',
            'must_change_password' => false,
        ]);
        $originalHash = $target->getRawOriginal('password');
        $assignment = $target->only(['role', 'branch', 'region']);

        $this->actingAs($admin)->put(route('users.update', $target), [
            ...$assignment, 'name' => 'Edited Name', 'username' => 'edited.gm',
            'password' => 'attempted-custom-password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $target->fresh();
        $this->assertSame('Edited Name', $fresh->name);
        $this->assertSame($originalHash, $fresh->getRawOriginal('password'));
        $this->assertFalse($fresh->must_change_password);
    }

    public function test_reset_revokes_the_targets_database_sessions_and_preserves_others(): void
    {
        config(['session.driver' => 'database']);
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $target = User::factory()->create();
        foreach ([['target-session', $target->id], ['another-session', $admin->id]] as [$id, $userId]) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $userId, 'payload' => '', 'last_activity' => time(),
            ]);
        }

        $this->actingAs($admin)->put(route('users.password.reset', $target), [
            'reset_to_default' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'target-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'another-session']);
    }
}
