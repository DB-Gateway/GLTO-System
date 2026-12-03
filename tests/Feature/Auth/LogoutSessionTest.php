<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LogoutSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Exercise CSRF validation, which Laravel otherwise skips in tests.
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    #[DataProvider('expiredTokens')]
    public function test_logout_after_session_expiry_returns_to_login(array $payload): void
    {
        $this->withSession(['_token' => 'current-token'])->post('/logout', $payload)
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->get('/login')->assertOk();
    }

    public static function expiredTokens(): array
    {
        return [
            'missing token' => [[]],
            'stale token' => [['_token' => 'expired-token']],
        ];
    }

    public function test_a_stale_token_cannot_log_out_an_active_session_and_a_refreshed_retry_succeeds(): void
    {
        $user = User::factory()->create();
        $rememberToken = $user->remember_token;

        $this->actingAs($user)->withSession(['_token' => 'current-token', 'private_data' => 'keep-until-logout'])
            ->post('/logout', ['_token' => 'expired-token'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error')
            ->assertSessionHas('private_data', 'keep-until-logout');

        $this->assertAuthenticatedAs($user);
        $this->assertSame($rememberToken, $user->fresh()->remember_token);

        $response = $this->getJson('/logout/csrf-token')->assertOk()->assertExactJson(['token' => 'current-token']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->post('/logout', ['_token' => $response->json('token')])->assertRedirect('/')
            ->assertSessionMissing('private_data');

        $this->assertGuest();
        $this->assertNotSame('current-token', session()->token());
        $this->assertNotSame($rememberToken, $user->fresh()->remember_token);
    }

    public function test_an_already_expired_session_can_refresh_and_submit_logout(): void
    {
        $this->get('/login')->assertOk();
        $staleToken = session()->token();
        $this->app['session']->invalidate();

        $token = $this->getJson('/logout/csrf-token')->assertOk()->json('token');
        $this->assertNotEmpty($token);
        $this->assertNotSame($staleToken, $token);

        $this->post('/logout', ['_token' => $token])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_temporary_password_users_can_refresh_the_logout_token_and_sign_out(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);

        $this->actingAs($user)->get(route('password.change'))->assertOk()
            ->assertSee('data-logout-form', false)
            ->assertSee('/logout/csrf-token', false)
            ->assertSee('/js/logout.js', false);

        $token = $this->getJson('/logout/csrf-token')->assertOk()->json('token');
        $this->post('/logout', ['_token' => $token])->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_dashboard_and_verification_logout_forms_load_the_session_refresh_handler(): void
    {
        $user = User::factory()->unverified()->create(['role' => User::ROLE_LTO_STAFF, 'status' => 'active']);
        $this->actingAs($user);

        foreach (['dashboard', 'verification.notice'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('data-logout-form', false)
                ->assertSee('/logout/csrf-token', false)
                ->assertSee('/js/logout.js', false);
        }
    }

    public function test_json_logout_without_a_token_remains_rejected_and_get_logout_is_not_allowed(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/logout')->assertStatus(419);
        $this->get('/logout')->assertStatus(405);

        $this->assertAuthenticatedAs($user);
    }
}
