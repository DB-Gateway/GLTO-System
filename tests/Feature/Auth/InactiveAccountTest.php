<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InactiveAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_account_cannot_sign_in_with_username_email_or_remember_me(): void
    {
        $user = User::factory()->create(['status' => 'inactive', 'password' => 'password']);
        foreach ([$user->username, $user->email] as $login) {
            $this->from('/login')->post('/login', [
                'login' => $login, 'password' => 'password', 'remember' => 'on',
            ])->assertSessionHasErrors('login');
            $this->assertGuest();
        }
    }

    public function test_deactivated_user_is_logged_out_on_the_next_request(): void
    {
        $user = User::factory()->create(['status' => 'inactive', 'remember_token' => 'old-token']);
        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotSame('old-token', $user->fresh()->remember_token);
    }

    public function test_followup_migration_revokes_regional_usernames_even_with_changed_email(): void
    {
        $old = User::factory()->create(['role' => User::ROLE_DEALERS, 'username' => 'dealer-admin.ncr',
            'email' => 'changed@example.test', 'branch' => 'Dealers NCR', 'status' => 'active', 'remember_token' => 'old-token']);
        $branch = User::factory()->create(['role' => User::ROLE_DEALERS, 'username' => 'dealer-admin.cebu',
            'email' => 'other@example.test', 'branch' => 'KIA OTIS', 'status' => 'active']);
        DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => $old->id, 'payload' => '', 'last_activity' => time()]);

        $migration = require database_path('migrations/2026_11_03_000003_revoke_regional_dealer_usernames.php');
        $migration->up();

        $this->assertDatabaseHas('users', ['id' => $old->id, 'status' => 'inactive', 'remember_token' => null]);
        $this->assertDatabaseMissing('sessions', ['id' => 'old-session']);
        $this->assertDatabaseHas('users', ['id' => $branch->id, 'status' => 'active']);
    }
}
