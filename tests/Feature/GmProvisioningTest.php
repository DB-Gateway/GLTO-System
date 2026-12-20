<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\VehicleBranches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GmProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_one_active_gm_per_branch_and_preserves_credentials_on_repeat(): void
    {
        $this->assertSame(0, Artisan::call('users:ensure-gm'));
        $output = Artisan::output();
        $roster = VehicleBranches::dealerEntries();
        $this->assertSame(count($roster), User::where('role', User::ROLE_GM)->count());
        $branch = $roster[0];
        $username = 'gm.'.Str::slug($branch['branch'], '');
        $gm = User::where('username', $username)->sole();

        $this->assertSame(User::ROLE_GM, $gm->role);
        $this->assertSame('active', $gm->status);
        $this->assertTrue($gm->must_change_password);
        $this->assertSame($username, $gm->username);
        $this->assertSame($username.'@glps.gateway.com', $gm->email);
        $this->assertStringContainsString('Branch GM accounts are synchronized', $output);
        $this->assertStringNotContainsString('Password:', $output);
        $this->assertTrue(Hash::check('password', $gm->getRawOriginal('password')));

        $originalHash = $gm->getRawOriginal('password');
        $this->assertSame(0, Artisan::call('users:ensure-gm'));
        $this->assertStringContainsString('Existing branch GM credentials were preserved', Artisan::output());
        $this->assertStringNotContainsString('Password:', Artisan::output());
        $this->assertDatabaseCount('users', count($roster));
        $this->assertSame($originalHash, $gm->fresh()->getRawOriginal('password'));
    }

    public function test_command_retires_an_existing_non_roster_gm_without_changing_credentials(): void
    {
        $gm = User::factory()->create([
            'name' => 'Existing General Supervisor', 'username' => 'existing.gm',
            'email' => 'existing.gm@example.test', 'role' => User::ROLE_GM, 'status' => 'inactive',
        ]);
        $original = $gm->fresh()->getAttributes();

        $this->assertSame(0, Artisan::call('users:ensure-gm'));

        $this->assertStringNotContainsString('Password:', Artisan::output());
        $refreshed = $gm->fresh();
        $this->assertSame($original['username'], $refreshed->username);
        $this->assertSame($original['email'], $refreshed->email);
        $this->assertSame($original['password'], $refreshed->getRawOriginal('password'));
        $this->assertSame($original['role'], $refreshed->role);
        $this->assertSame($original['status'], $refreshed->status);
        $this->assertDatabaseCount('users', count(VehicleBranches::dealerEntries()) + 1);
    }

    #[DataProvider('loginCollisions')]
    public function test_command_avoids_username_and_email_collisions_without_modifying_other_accounts(string $collisionType, string $expectedUsername): void
    {
        $branch = VehicleBranches::dealerEntries()[0];
        $baseUsername = 'gm.'.Str::slug($branch['branch'], '');
        $accounts = match ($collisionType) {
            'username' => [['username' => $baseUsername, 'email' => 'staff.one@example.test']],
            'email' => [['username' => 'staff.one', 'email' => $baseUsername.'@glps.gateway.com']],
            default => [
                ['username' => $baseUsername, 'email' => 'staff.one@example.test'],
                ['username' => 'staff.two', 'email' => $baseUsername.'2@glps.gateway.com'],
            ],
        };
        $existing = [];
        foreach ($accounts as $account) {
            $user = User::factory()->create([...$account, 'role' => User::ROLE_LTO_STAFF, 'status' => 'active']);
            $existing[$user->id] = $user->fresh()->getAttributes();
        }

        $this->assertSame(0, Artisan::call('users:ensure-gm'));

        $gm = User::where('role', User::ROLE_GM)->where('branch', $branch['branch'])->sole();
        $this->assertSame($expectedUsername, $gm->username);
        $this->assertSame($expectedUsername.'@glps.gateway.com', $gm->email);
        $this->assertSame('active', $gm->status);
        $this->assertDatabaseCount('users', count($existing) + count(VehicleBranches::dealerEntries()));
        foreach ($existing as $id => $attributes) {
            $this->assertSame($attributes, User::findOrFail($id)->getAttributes());
        }
    }

    public static function loginCollisions(): array
    {
        return [
            'username collision' => ['username', 'gm.mitsubishisucat2'],
            'email collision' => ['email', 'gm.mitsubishisucat2'],
            'successive collisions' => ['successive', 'gm.mitsubishisucat3'],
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
        $this->assertTrue(Hash::check(User::defaultPasswordForRole(User::ROLE_GM), $gm->getRawOriginal('password')));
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
        $branch = VehicleBranches::dealerEntries()[0];

        return [
            'name' => 'Created General Supervisor', 'username' => 'created.gm', 'email' => 'created.gm@example.test',
            'role' => User::ROLE_GM, 'password' => 'synthetic-test-password',
            'brand' => $branch['brand'], 'branch' => $branch['branch'], 'region' => $branch['region'],
        ];
    }
}
