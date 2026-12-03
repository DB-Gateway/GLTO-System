<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Laravel normally skips CSRF validation in tests. Exercise the real check.
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_login_page_and_token_responses_are_not_cached(): void
    {
        $page = $this->get('/login')->assertOk()
            ->assertSee('data-login-form', false)
            ->assertSee(route('login.csrf-token', absolute: false), false);

        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));

        $token = session()->token();
        $response = $this->getJson('/login/csrf-token')->assertOk()->assertExactJson(['token' => $token]);

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($token, session()->token());
    }

    public function test_an_expired_login_page_can_refresh_its_token_and_authenticate(): void
    {
        $user = User::factory()->create();
        $this->get('/login')->assertOk();
        $staleToken = session()->token();

        // Simulate a session disappearing while the sign-in page remains open.
        $this->app['session']->invalidate();
        $token = $this->getJson('/login/csrf-token')->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $this->assertNotSame($staleToken, $token);

        $this->post('/login', [
            '_token' => $token,
            'login' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_stale_login_tokens_return_to_the_form_without_authenticating_or_flashing_passwords(): void
    {
        $user = User::factory()->create();

        $this->withSession(['_token' => 'current-token'])->post('/login', [
            '_token' => 'expired-token',
            'login' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
            'remember' => 'on',
            'unrelated' => 'not-login-input',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors('login')
            ->assertSessionHasInput('login', $user->email)
            ->assertSessionHasInput('remember', 'on')
            ->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation')
            ->assertSessionMissing('_old_input._token')
            ->assertSessionMissing('_old_input.unrelated');

        $this->assertGuest();
        $this->get('/login')->assertOk()->assertSee('Your sign-in session was refreshed.');
    }

    public function test_missing_login_tokens_are_rejected_with_a_return_to_the_form(): void
    {
        $this->post('/login', [
            'login' => 'someone@example.test',
            'password' => 'password',
        ])->assertRedirect(route('login'))->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function test_invalid_credentials_with_a_fresh_token_still_show_validation_errors(): void
    {
        $user = User::factory()->create();
        $token = $this->getJson('/login/csrf-token')->assertOk()->json('token');

        $this->from('/login')->post('/login', [
            '_token' => $token,
            'login' => $user->email,
            'password' => 'wrong-password',
        ])->assertRedirect('/login')->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function test_csrf_errors_for_other_forms_and_json_clients_remain_rejected(): void
    {
        $this->post('/forgot-password', ['email' => 'someone@example.test'])->assertStatus(419);
        $this->postJson('/login', ['login' => 'someone@example.test', 'password' => 'password'])
            ->assertStatus(419);

        $this->assertGuest();
    }
}
