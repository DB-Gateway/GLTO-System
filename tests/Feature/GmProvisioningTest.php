<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GmProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_one_active_gm_and_discloses_a_random_password_only_in_console_output(): void
    {
        $this->assertSame(0, Artisan::call('users:ensure-gm'));
        $output = Artisan::output();
        $gm = User::sole();

        $this->assertSame(User::ROLE_GM, $gm->role);
        $this->assertSame('active', $gm->status);
        $this->assertTrue($gm->must_change_password);
        $this->assertSame('gm', $gm->username);
        $this->assertSame('gm@glps.gateway.com', $gm->email);
        $this->assertStringContainsString('Username: '.$gm->username, $output);
        $this->assertStringContainsString('Email: '.$gm->email, $output);
        $this->assertSame(1, preg_match('/^Password: ([a-zA-Z0-9]{24})\r?$/m', $output, $matches));
        $password = $matches[1];
        $this->assertTrue(Hash::check($password, $gm->getRawOriginal('password')));
        $this->assertNotSame($password, $gm->getRawOriginal('password'));
        $this->assertArrayNotHasKey('password', $gm->toArray());
        $this->assertStringNotContainsString($password, $gm->toJson());

        $originalHash = $gm->getRawOriginal('password');
        $this->assertSame(0, Artisan::call('users:ensure-gm'));
        $this->assertStringContainsString('Credentials were preserved', Artisan::output());
        $this->assertStringNotContainsString('Password:', Artisan::output());
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($originalHash, $gm->fresh()->getRawOriginal('password'));
    }

    public function test_command_preserves_an_existing_gm_account_and_credentials_even_with_a_custom_login(): void
    {
        $gm = User::factory()->create([
            'name' => 'Existing General Supervisor', 'username' => 'existing.gm',
            'email' => 'existing.gm@example.test', 'role' => User::ROLE_GM, 'status' => 'inactive',
        ]);
        $original = $gm->fresh()->getAttributes();

        $this->assertSame(0, Artisan::call('users:ensure-gm'));

        $this->assertStringContainsString('existing.gm', Artisan::output());
        $this->assertStringNotContainsString('Password:', Artisan::output());
        $this->assertSame($original, $gm->fresh()->getAttributes());
        $this->assertDatabaseCount('users', 1);
    }

    #[DataProvider('loginCollisions')]
    public function test_command_avoids_username_and_email_collisions_without_modifying_other_accounts(array $existingAccounts, string $expectedUsername): void
    {
        $existing = [];
        foreach ($existingAccounts as $account) {
            $user = User::factory()->create([...$account, 'role' => User::ROLE_LTO_STAFF, 'status' => 'active']);
            $existing[$user->id] = $user->fresh()->getAttributes();
        }

        $this->assertSame(0, Artisan::call('users:ensure-gm'));

        $gm = User::where('role', User::ROLE_GM)->sole();
        $this->assertSame($expectedUsername, $gm->username);
        $this->assertSame($expectedUsername.'@glps.gateway.com', $gm->email);
        $this->assertSame('active', $gm->status);
        $this->assertDatabaseCount('users', count($existing) + 1);
        foreach ($existing as $id => $attributes) {
            $this->assertSame($attributes, User::findOrFail($id)->getAttributes());
        }
    }

    public static function loginCollisions(): array
    {
        return [
            'username collision' => [[['username' => 'gm', 'email' => 'staff.one@example.test']], 'gm2'],
            'email collision' => [[['username' => 'staff.one', 'email' => 'gm@glps.gateway.com']], 'gm2'],
            'successive collisions' => [[
                ['username' => 'gm', 'email' => 'staff.one@example.test'],
                ['username' => 'staff.two', 'email' => 'gm2@glps.gateway.com'],
            ], 'gm3'],
        ];
    }

    public function test_it_administrator_can_create_a_gm_account_through_user_management(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_IT_ADMIN, 'status' => 'active']);

        $this->actingAs($admin)->post(route('users.store'), $this->gmPayload())
            ->assertRedirect()->assertSessionHasNoErrors();

        $gm = User::where('username', 'created.gm')->sole();
        $this->assertSame(User::ROLE_GM, $gm->role);
        $this->assertSame('active', $gm->status);
        $this->assertTrue(Hash::check($this->gmPayload()['password'], $gm->getRawOriginal('password')));
    }

    public function test_lto_supervisor_cannot_create_a_gm_account(): void
    {
        $supervisor = User::factory()->create(['role' => User::ROLE_LTO_SUPERVISOR, 'status' => 'active']);

        $this->actingAs($supervisor)->post(route('users.store'), $this->gmPayload())
            ->assertForbidden();

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseMissing('users', ['username' => 'created.gm']);
        $this->assertDatabaseMissing('users', ['role' => User::ROLE_GM]);
    }

    private function gmPayload(): array
    {
        return [
            'name' => 'Created General Supervisor', 'username' => 'created.gm', 'email' => 'created.gm@example.test',
            'role' => User::ROLE_GM, 'password' => 'synthetic-test-password',
        ];
    }
}
