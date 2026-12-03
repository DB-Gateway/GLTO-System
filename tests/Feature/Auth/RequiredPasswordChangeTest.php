<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RequiredPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('roles')]
    public function test_temporary_password_login_requires_the_modal_for_every_role(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'must_change_password' => true]);

        $this->withSession(['url.intended' => route('lto.index')])->post('/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertRedirect(route('password.change'));
        $this->get(route('password.change'))->assertOk()->assertViewIs('auth.change-password')
            ->assertSee('requiredPasswordModal')->assertSee('Change your password')
            ->assertSee(route('password.update'))->assertSee(route('logout'));

        foreach (['dashboard', 'lto.index', 'profile.edit', 'users.index', 'password.confirm'] as $route) {
            $this->get(route($route))->assertRedirect(route('password.change'));
        }
        $this->post(route('users.store'), [])->assertRedirect(route('password.change'));
        $this->patch(route('profile.update'), ['name' => 'Bypass'])->assertRedirect(route('password.change'));

        $this->from(route('password.change'))->put(route('password.update'), [
            'current_password' => 'password', 'password' => 'chosen-password',
            'password_confirmation' => 'chosen-password',
        ])->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('chosen-password', $user->fresh()->password));
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('password.change'))->assertRedirect(route('dashboard'));
        $this->post(route('logout'));
        $this->post('/login', ['email' => $user->email, 'password' => 'chosen-password'])
            ->assertRedirect(route('dashboard', absolute: false));
    }

    public static function roles(): array
    {
        return array_map(fn ($role) => [$role], [
            User::ROLE_IT_ADMIN, User::ROLE_LTO_SUPERVISOR,
            User::ROLE_LTO_STAFF, User::ROLE_DEALERS, User::ROLE_GM,
        ]);
    }

    #[DataProvider('invalidPasswords')]
    public function test_invalid_change_keeps_the_requirement_and_does_not_flash_passwords(array $payload, string $error): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        $original = $user->password;

        $this->actingAs($user)->from(route('password.change'))->put(route('password.update'), $payload)
            ->assertRedirect(route('password.change'))->assertSessionHasErrorsIn('updatePassword', $error)
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.current_password')
            ->assertSessionMissing('_old_input.password_confirmation');

        $this->assertSame($original, $user->fresh()->password);
        $this->assertTrue($user->fresh()->must_change_password);
        $this->get(route('dashboard'))->assertRedirect(route('password.change'));
    }

    public static function invalidPasswords(): array
    {
        return [
            'wrong temporary password' => [[
                'current_password' => 'incorrect', 'password' => 'chosen-password', 'password_confirmation' => 'chosen-password',
            ], 'current_password'],
            'reuse temporary password' => [[
                'current_password' => 'password', 'password' => 'password', 'password_confirmation' => 'password',
            ], 'password'],
            'too short' => [[
                'current_password' => 'password', 'password' => 'short', 'password_confirmation' => 'short',
            ], 'password'],
            'confirmation mismatch' => [[
                'current_password' => 'password', 'password' => 'chosen-password', 'password_confirmation' => 'different-password',
            ], 'password'],
        ];
    }

    public function test_json_requests_are_blocked_and_logout_remains_available(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);

        $this->actingAs($user)->getJson(route('fees.lookup'))->assertForbidden()
            ->assertJsonPath('password_change_url', route('password.change'));
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('password.change'));
    }

    public function test_normal_accounts_keep_the_existing_login_flow_and_cannot_skip_current_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->put(route('password.update'), [
            'password' => 'chosen-password', 'password_confirmation' => 'chosen-password',
        ])->assertSessionHasErrorsIn('updatePassword', 'current_password');
        $this->assertFalse($user->fresh()->must_change_password);
    }
}
