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
    public function test_it_admin_can_reset_any_role_without_the_old_password(string $role): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $target = User::factory()->create(['role' => $role]);
        $originalToken = $target->remember_token;
        Password::createToken($target);

        $this->actingAs($admin)->put(route('users.password.reset', $target), [
            'password' => 'temporary-password', 'password_confirmation' => 'temporary-password',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertTrue(Hash::check('temporary-password', $target->fresh()->password));
        $this->assertFalse(Hash::check('password', $target->fresh()->password));
        $this->assertTrue($target->fresh()->must_change_password);
        $this->assertSame($role, $target->fresh()->role);
        $this->assertNotSame($originalToken, $target->fresh()->remember_token);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $target->email]);
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));

        $this->post(route('logout'));
        $this->post('/login', ['email' => $target->email, 'password' => 'password'])->assertSessionHasErrors('login');
        $this->post('/login', ['email' => $target->email, 'password' => 'temporary-password'])
            ->assertRedirect(route('password.change'));
    }

    public static function targetRoles(): array
    {
        return array_map(fn ($role) => [$role], User::getRoles());
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_other_roles_and_inactive_admins_cannot_reset_passwords(string $role, string $status): void
    {
        $operator = User::factory()->create(['role' => $role, 'status' => $status]);
        $target = User::factory()->create();
        $original = $target->fresh()->getAttributes();

        $this->actingAs($operator)->put(route('users.password.reset', $target), [
            'password' => 'temporary-password', 'password_confirmation' => 'temporary-password',
        ])->assertForbidden();
        $this->assertSame($original, $target->fresh()->getAttributes());
    }

    public static function unauthorizedRoles(): array
    {
        return [
            [User::ROLE_LTO_SUPERVISOR, 'active'],
            [User::ROLE_LTO_STAFF, 'active'],
            [User::ROLE_DEALERS, 'active'], [User::ROLE_GM, 'active'], [User::ROLE_IT_ADMIN, 'inactive'],
        ];
    }

    public function test_reset_validation_preserves_the_password_and_does_not_flash_secrets(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $target = User::factory()->create();
        $original = $target->password;

        foreach ([
            [], ['password' => 'short', 'password_confirmation' => 'short'],
            ['password' => 'temporary-password', 'password_confirmation' => 'mismatch'],
        ] as $payload) {
            $this->actingAs($admin)->from(route('users.index'))->put(route('users.password.reset', $target), $payload)
                ->assertRedirect(route('users.index'))->assertSessionHasErrorsIn('resetPassword', 'password')
                ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
            $this->assertSame($original, $target->fresh()->password);
            $this->assertFalse($target->fresh()->must_change_password);
        }
    }

    public function test_editing_an_account_with_a_password_also_requires_a_change(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $target = User::factory()->create(['role' => User::ROLE_GM]);

        $this->actingAs($admin)->put(route('users.update', $target), [
            'name' => $target->name, 'email' => $target->email, 'role' => $target->role,
            'password' => 'temporary-password', 'must_change_password' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($target->fresh()->must_change_password);
        $this->assertTrue(Hash::check('temporary-password', $target->fresh()->password));

        $this->put(route('users.update', $target), [
            'name' => 'Edited Name', 'email' => $target->email, 'role' => $target->role,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($target->fresh()->must_change_password);
        $this->assertTrue(Hash::check('temporary-password', $target->fresh()->password));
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
            'password' => 'temporary-password', 'password_confirmation' => 'temporary-password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'target-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'another-session']);
    }

    public function test_it_admin_can_reset_their_own_password_and_must_change_it(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);
        $this->actingAs($admin)->put(route('users.password.reset', $admin), [
            'password' => 'temporary-password', 'password_confirmation' => 'temporary-password',
        ])->assertRedirect();
        $this->actingAs($admin->fresh())->get(route('dashboard'))->assertRedirect(route('password.change'));
    }
}
