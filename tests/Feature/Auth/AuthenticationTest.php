<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_login_always_redirects_to_dashboard_even_when_intended_url_is_present(): void
    {
        $user = User::factory()->create();

        $response = $this->withSession(['url.intended' => route('transfers.index')])
            ->post('/login', [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertNull(session('url.intended'));
    }

    public function test_login_screen_clears_stale_intended_url(): void
    {
        $this->withSession(['url.intended' => route('transfers.index')])
            ->get('/login');

        $this->assertNull(session('url.intended'));
    }

    public function test_logout_and_logging_back_in_always_lands_on_dashboard_not_previous_page(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_IT_ADMIN]);

        // User is viewing another tab/page, e.g. transfers
        $this->actingAs($user)->get(route('transfers.index'))->assertOk();

        // User logs out
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();

        // User or another tab triggers an unauthenticated request to the previous page
        $this->get(route('transfers.index'))->assertRedirect(route('login'));

        // User logs back in
        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertNull(session('url.intended'));
    }
}
