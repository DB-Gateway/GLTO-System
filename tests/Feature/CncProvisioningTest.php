<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CncProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_provisions_both_groups_with_random_temporary_passwords_and_preserves_them_on_repeat(): void
    {
        $this->assertSame(0, Artisan::call('users:ensure-cnc'));
        $output = Artisan::output();
        $this->assertDatabaseCount('users', 2);
        $this->assertSame(2, preg_match_all('/^Password: ([a-zA-Z0-9]{24})\r?$/m', $output, $matches));
        $this->assertNotSame($matches[1][0], $matches[1][1]);

        $original = [];
        foreach ([
            ['cnc', 'CNC - Luzon', User::CNC_LUZON],
            ['cnc.vismin', 'CNC - VisMin', User::CNC_VISMIN],
        ] as $index => [$username, $name, $group]) {
            $cnc = User::where('username', $username)->sole();
            $this->assertSame(User::ROLE_CNC, $cnc->role);
            $this->assertSame($name, $cnc->name);
            $this->assertSame('active', $cnc->status);
            $this->assertTrue($cnc->must_change_password);
            $this->assertSame($username.'@glps.gateway.com', $cnc->email);
            $this->assertSame($group, $cnc->region);
            $this->assertNull($cnc->branch);
            $this->assertTrue(Hash::check($matches[1][$index], $cnc->getRawOriginal('password')));
            $this->assertArrayNotHasKey('password', $cnc->toArray());
            $original[$cnc->id] = $cnc->getAttributes();
        }

        $this->assertSame(0, Artisan::call('users:ensure-cnc'));
        $output = Artisan::output();
        $this->assertStringContainsString('Credentials were preserved', $output);
        $this->assertStringNotContainsString('Password:', $output);
        $this->assertDatabaseCount('users', 2);
        foreach ($original as $id => $attributes) {
            $this->assertSame($attributes, User::findOrFail($id)->getAttributes());
        }
    }

    public function test_command_converts_the_existing_cnc_account_to_luzon_and_preserves_its_credentials_and_status(): void
    {
        $cnc = User::factory()->create([
            'name' => 'Existing Credit and Collection',
            'username' => 'existing.cnc',
            'email' => 'existing.cnc@example.test',
            'role' => User::ROLE_CNC,
            'region' => 'NCR',
            'status' => 'inactive',
            'must_change_password' => false,
        ]);
        $original = $cnc->fresh()->getAttributes();

        $this->assertSame(0, Artisan::call('users:ensure-cnc'));
        $output = Artisan::output();

        $this->assertStringContainsString('existing.cnc', $output);
        $this->assertSame(1, preg_match_all('/^Password: /m', $output));
        $updated = $cnc->fresh()->getAttributes();
        $this->assertSame('CNC - Luzon', $updated['name']);
        $this->assertSame(User::CNC_LUZON, $updated['region']);
        foreach (['id', 'username', 'email', 'password', 'status', 'must_change_password'] as $field) {
            $this->assertSame($original[$field], $updated[$field]);
        }
        $this->assertDatabaseHas('users', ['username' => 'cnc.vismin', 'region' => User::CNC_VISMIN]);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_command_does_not_guess_which_of_several_legacy_accounts_to_assign(): void
    {
        User::factory()->count(2)->create(['role' => User::ROLE_CNC]);

        $this->assertSame(1, Artisan::call('users:ensure-cnc'));
        $this->assertStringContainsString('Multiple CNC accounts lack a valid group', Artisan::output());
        $this->assertSame(2, User::whereNull('region')->count());
        $this->assertDatabaseCount('users', 2);
    }

    #[DataProvider('loginCollisions')]
    public function test_command_avoids_login_collisions_without_changing_existing_accounts(array $accounts, string $region, string $expectedUsername): void
    {
        $existing = [];
        foreach ($accounts as $account) {
            $user = User::factory()->create([...$account, 'role' => User::ROLE_LTO_STAFF]);
            $existing[$user->id] = $user->fresh()->getAttributes();
        }

        $this->assertSame(0, Artisan::call('users:ensure-cnc'));

        $cnc = User::where('role', User::ROLE_CNC)->where('region', $region)->sole();
        $this->assertSame($expectedUsername, $cnc->username);
        $this->assertSame($expectedUsername.'@glps.gateway.com', $cnc->email);
        $this->assertDatabaseCount('users', count($existing) + 2);
        foreach ($existing as $id => $attributes) {
            $this->assertSame($attributes, User::findOrFail($id)->getAttributes());
        }
    }

    public static function loginCollisions(): array
    {
        return [
            'username collision' => [[['username' => 'cnc', 'email' => 'staff.one@example.test']], User::CNC_LUZON, 'cnc2'],
            'email collision' => [[['username' => 'staff.one', 'email' => 'cnc@glps.gateway.com']], User::CNC_LUZON, 'cnc2'],
            'successive collisions' => [[
                ['username' => 'cnc', 'email' => 'staff.one@example.test'],
                ['username' => 'staff.two', 'email' => 'cnc2@glps.gateway.com'],
            ], User::CNC_LUZON, 'cnc3'],
            'VisMin collision' => [[['username' => 'cnc.vismin', 'email' => 'staff.one@example.test']], User::CNC_VISMIN, 'cnc.vismin2'],
        ];
    }
}
